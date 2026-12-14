<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenanceRequestConversionSqliteSchemaTest extends TestCase
{
    use MaintenanceWorkOrderSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    public function test_conversion_link_constraints_and_rollback_guard(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        $valid = [
            'request_id' => $f[0]->id, 'sequence_no' => 3,
            'from_status' => 'approved', 'to_status' => 'converted_to_work_order',
            'work_order_id' => $wo->id, 'actor_id' => $f[3]->id,
            'reason' => 'Synthetic conversion', 'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', 'Synthetic conversion'),
        ];
        foreach ([
            ['maint_rt_wo_link_chk', ['work_order_id' => null]],
            ['maint_rt_wo_link_chk', ['to_status' => 'cancelled']],
            ['maint_rt_path_chk', ['sequence_no' => 2]],
            ['FOREIGN KEY constraint failed', ['work_order_id' => 999999999]],
        ] as [$message, $changes]) {
            try {
                DB::table('maintenance_request_transitions')->insert(array_replace($valid, $changes));
                $this->fail('Expected SQLite conversion constraint violation.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
        $id = DB::table('maintenance_request_transitions')->insertGetId($valid);
        $migration = require database_path('migrations/2026_12_14_090012_link_maintenance_request_conversion_to_work_order.php');
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_request_transitions', ['id' => $id, 'work_order_id' => $wo->id]);
    }
}
