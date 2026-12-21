<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceRequestIntakeSqliteSchemaTest extends TestCase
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

    public function test_sqlite_preserves_case_sensitive_external_reference_and_unique_constraints(): void
    {
        DB::table('maintenance_requests')->insert($this->attributes());
        DB::table('maintenance_requests')->insert($this->attributes(['external_ref' => 'ss-001']));
        DB::table('maintenance_requests')->insert($this->attributes(['external_namespace' => 'synthetic-source-b']));
        for ($i = 0; $i < 2; $i++) {
            DB::table('maintenance_requests')->insert($this->attributes(['external_namespace' => null, 'external_ref' => null]));
        }

        try {
            DB::table('maintenance_requests')->insert($this->attributes());
            $this->fail('Expected duplicate external reference rejection.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
            $this->assertStringContainsString('maintenance_requests.external_ref', $exception->getMessage());
        }

        $this->assertDatabaseCount('maintenance_requests', 5);
    }

    public function test_sqlite_preserves_all_four_intake_checks(): void
    {
        foreach ([
            ['maint_req_source_chk', ['source_system' => 'SMART_SALARY']],
            ['maint_req_source_chk', ['reported_requester' => '   ']],
            ['maint_req_external_chk', ['external_namespace' => null]],
            ['maint_req_external_chk', ['external_ref' => ' SS-001']],
            ['maint_req_reported_asset_chk', ['reported_asset_text' => null]],
            ['maint_req_content_chk', ['description' => '   ']],
            ['maint_req_content_chk', ['fingerprint' => 'too-short']],
        ] as [$constraint, $changes]) {
            try {
                DB::table('maintenance_requests')->insert($this->attributes($changes));
                $this->fail('Expected SQLite check constraint rejection: '.$constraint);
            } catch (QueryException $exception) {
                $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
                $this->assertStringContainsString($constraint, $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('maintenance_requests', 0);
        DB::table('maintenance_requests')->insert($this->attributes());
        $this->assertDatabaseCount('maintenance_requests', 1);
    }
}
