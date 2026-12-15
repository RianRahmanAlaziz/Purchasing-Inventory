<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceRequestTransitionSqliteSchemaTest extends TestCase
{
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

    private function attributes(array $changes = []): array
    {
        $actor = User::factory()->create(['is_active' => true]);

        return array_replace([
            'request_no' => 'TEST-'.Str::uuid(),
            'source_system' => 'smart_salary',
            'external_namespace' => 'synthetic-source-a',
            'external_ref' => 'SS-001',
            'reported_requester' => 'Synthetic external requester',
            'reported_asset_text' => 'Synthetic unidentified asset.',
            'description' => 'Synthetic repair report.',
            'recorded_by' => $actor->id,
            'created_at' => '2026-12-14 03:00:00',
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', 'Synthetic fixture '.Str::uuid()),
        ], $changes);
    }

    public function test_sqlite_transition_checks_and_sequence_uniqueness(): void
    {
        $request = DB::table('maintenance_requests')->insertGetId($this->attributes());
        $actor = User::factory()->create(['is_active' => true]);
        $company = DB::table('companies')->insertGetId(['name' => 'PT SQLite '.Str::random(12), 'created_at' => now(), 'updated_at' => now()]);
        $asset = DB::table('maintenance_assets')->insertGetId([
            'company_id' => $company, 'sequence_number' => 1,
            'asset_code' => 'REQ-SQLITE-'.Str::upper(Str::random(12)),
            'asset_name' => 'Synthetic asset', 'asset_type' => 'vehicle',
            'registration_source' => 'legacy_manual', 'registered_by' => $actor->id,
            'registered_at' => now(), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $valid = [
            'request_id' => $request, 'sequence_no' => 1,
            'from_status' => 'requested', 'to_status' => 'reviewed',
            'reviewed_asset_id' => $asset, 'reviewed_company_id' => $company,
            'actor_id' => $actor->id, 'reason' => 'Synthetic review.',
            'created_at' => '2026-12-14 03:01:00',
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', 'Synthetic review'),
        ];
        foreach ([
            ['maint_rt_path_chk', ['from_status' => 'REQUESTED']],
            ['maint_rt_path_chk', ['to_status' => 'approved']],
            ['maint_rt_scope_chk', ['reviewed_asset_id' => null]],
            ['maint_rt_content_chk', ['reason' => '   ']],
            ['maint_rt_content_chk', ['fingerprint' => 'short']],
        ] as [$constraint, $changes]) {
            try {
                DB::table('maintenance_request_transitions')->insert(array_replace($valid, $changes));
                $this->fail('Expected CHECK constraint rejection.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
                $this->assertStringContainsString($constraint, $exception->getMessage());
            }
        }
        DB::table('maintenance_request_transitions')->insert($valid);
        try {
            DB::table('maintenance_request_transitions')->insert(array_replace($valid, ['idempotency_key' => (string) Str::uuid()]));
            $this->fail('Expected duplicate sequence rejection.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }
        $this->assertDatabaseCount('maintenance_request_transitions', 1);
    }

    public function test_cancellation_path_migration_preserves_history_and_refuses_lossy_rollback(): void
    {
        $request = DB::table('maintenance_requests')->insertGetId($this->attributes());
        $actor = User::factory()->create(['is_active' => true]);
        $row = [
            'request_id' => $request, 'sequence_no' => 1,
            'from_status' => 'requested', 'to_status' => 'cancelled',
            'actor_id' => $actor->id, 'reason' => 'Synthetic cancellation.',
            'created_at' => '2026-12-14 03:01:00',
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', 'Synthetic cancellation'),
        ];
        $replacement = require database_path('migrations/2026_12_14_090020_extend_maintenance_request_work_order_replacement.php');
        $replacement->down();
        $closure = require database_path('migrations/2026_12_14_090018_extend_maintenance_request_linked_closure.php');
        $closure->down();
        $conversion = require database_path('migrations/2026_12_14_090012_link_maintenance_request_conversion_to_work_order.php');
        $conversion->down();
        $migration = require database_path('migrations/2026_12_14_090008_extend_maintenance_request_transition_cancellation.php');
        $migration->down();
        try {
            DB::table('maintenance_request_transitions')->insert($row);
            $this->fail('Expected old path check.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('maint_rt_path_chk', $exception->getMessage());
        }
        $migration->up();
        $id = DB::table('maintenance_request_transitions')->insertGetId($row);
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_request_transitions', ['id' => $id, 'to_status' => 'cancelled']);
        $conversion->up();
        $closure->up();
        $replacement->up();
        $this->assertDatabaseHas('maintenance_request_transitions', ['id' => $id, 'to_status' => 'cancelled']);
    }
}
