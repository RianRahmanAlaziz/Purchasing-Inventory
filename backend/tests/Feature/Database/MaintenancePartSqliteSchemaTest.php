<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\MaintenancePartSchemaFixtures;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenancePartSqliteSchemaTest extends TestCase
{
    use MaintenanceWorkOrderSchemaFixtures, MaintenancePartSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:']);
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    public function test_additive_migration_preserves_existing_stock_rows_and_protects_used_link(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        $item = $this->sku();
        $legacy = DB::table('stock_movements')->insertGetId([
            'item_id' => $item->id, 'company_id' => $f[2]->id, 'created_by' => $f[3]->id,
            'movement_type' => 'adjustment', 'quantity_change' => '2.000',
            'balance_before' => '0.000', 'balance_after' => '2.000', 'created_at' => now(),
        ]);
        $before = (array) DB::table('stock_movements')->where('id', $legacy)->first();
        $migration = require database_path('migrations/2026_12_15_090028_link_maintenance_part_issues_to_stock_movements.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('stock_movements', 'maintenance_part_issue_id'));
        $migration->up();
        $this->assertSame($before, (array) DB::table('stock_movements')->where('id', $legacy)->first());
        $part = $this->part($wo, $item);
        $other = $this->part($wo, $this->sku());
        $issue = $this->transactionRecord($part);
        foreach ([
            fn () => $this->transactionRecord($part, ['quantity' => 0]),
            fn () => $this->transactionRecord($other, ['transaction_type' => 'return', 'original_issue_id' => $issue->id]),
            fn () => $this->transactionRecord($part, ['transaction_type' => 'return']),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected SQLite constraint violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('constraint', strtolower($e->getMessage()));
            }
        }
        $id = DB::table('stock_movements')->insertGetId($this->movementRow($part, $issue));
        try {
            DB::table('stock_movements')->insert($this->movementRow($part, $issue));
            $this->fail('Expected unique movement source.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('unique', strtolower($e->getMessage()));
        }
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }
        $this->assertDatabaseHas('stock_movements', ['id' => $id, 'maintenance_part_issue_id' => $issue->id]);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
