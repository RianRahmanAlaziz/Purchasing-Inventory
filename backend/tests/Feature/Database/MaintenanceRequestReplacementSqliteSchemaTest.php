<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class MaintenanceRequestReplacementSqliteSchemaTest extends TestCase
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

    public function test_replacement_migration_preserves_conversion_and_guards_link_and_rollback(): void
    {
        $f = $this->fixture();
        $wo = $this->workOrder($f);
        $conversion = [
            'request_id' => $f[0]->id, 'sequence_no' => 3,
            'from_status' => 'approved', 'to_status' => 'converted_to_work_order',
            'work_order_id' => $wo->id, 'actor_id' => $f[3]->id,
            'reason' => 'Synthetic conversion', 'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', 'Synthetic conversion'),
        ];
        $id = DB::table('maintenance_request_transitions')->insertGetId($conversion);
        $before = (array) DB::table('maintenance_request_transitions')->where('id', $id)->first();
        $migration = require database_path('migrations/2026_12_14_090020_extend_maintenance_request_work_order_replacement.php');
        $migration->down();
        $migration->up();
        $this->assertSame($before, (array) DB::table('maintenance_request_transitions')->where('id', $id)->first());
        $closed = array_replace($conversion, [
            'sequence_no' => 4, 'from_status' => 'converted_to_work_order', 'to_status' => 'approved',
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', 'Synthetic cancellation'),
        ]);
        foreach ([
            ['maint_rt_wo_link_chk', ['work_order_id' => null]],
            ['maint_rt_path_chk', ['sequence_no' => 5]],
        ] as [$message, $changes]) {
            try {
                DB::table('maintenance_request_transitions')->insert(array_replace($closed, $changes));
                $this->fail('Expected SQLite closure constraint violation.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
        $closedId = DB::table('maintenance_request_transitions')->insertGetId($closed);
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'cancelled']);
        $next = $this->workOrder($f);
        DB::table('maintenance_request_transitions')->insert(array_replace($conversion, [
            'sequence_no' => 5, 'work_order_id' => $next->id,
            'idempotency_key' => (string) Str::uuid(),
        ]));
        $this->assertDatabaseCount('maintenance_request_transitions', 3);
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_request_transitions', ['id' => $closedId, 'work_order_id' => $wo->id]);
    }
}
