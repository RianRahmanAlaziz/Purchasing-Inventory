<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class MaintenanceRequestIntakeSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function asset(): MaintenanceAsset
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Request '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'REQ-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic office asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $actor->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();

        return $asset->refresh();
    }

    private function attributes(array $changes = []): array
    {
        $user = User::factory()->create(['is_active' => true]);

        return array_replace([
            'request_no' => 'TEST-'.Str::uuid(),
            'source_system' => 'local',
            'requester_id' => $user->id,
            'reported_asset_text' => 'Unidentified synthetic asset.',
            'description' => 'Synthetic repair report.',
            'recorded_by' => $user->id,
            'created_at' => '2026-12-14 03:00:00',
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', 'synthetic fixture '.Str::uuid()),
        ], $changes);
    }

    private function external(array $changes = []): array
    {
        return $this->attributes(array_replace([
            'source_system' => 'smart_salary', 'requester_id' => null,
            'reported_requester' => 'Synthetic external requester',
            'external_namespace' => 'synthetic-source-a', 'external_ref' => 'SS-001',
        ], $changes));
    }

    private function row(array $attributes): MaintenanceRequest
    {
        $request = new MaintenanceRequest();
        $request->forceFill($attributes)->save();

        return $request->refresh();
    }

    private function rejects(array $codes, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $codes);
        }
    }

    public function test_schema_keeps_intake_immutable_and_work_order_separate(): void
    {
        $this->assertTrue(Schema::hasColumns('maintenance_requests', [
            'request_no', 'source_system', 'external_namespace', 'external_ref', 'requester_id',
            'reported_requester', 'reported_asset_id', 'reported_company_id', 'reported_asset_text',
            'description', 'reported_at', 'recorded_by', 'created_at', 'idempotency_key', 'fingerprint',
        ]));
        $this->assertFalse(Schema::hasColumn('maintenance_requests', 'status'));
        $this->assertFalse(Schema::hasColumn('maintenance_requests', 'approved_by'));
        // R2-010A adds a separate WO table; the original intake still
        // must not carry mutable workflow state or a mutable WO pointer.
        $this->assertFalse(Schema::hasColumn('maintenance_requests', 'work_order_id'));
        $this->assertTrue(Schema::hasColumn('maintenance_work_orders', 'request_id'));

        $request = $this->row($this->attributes());
        $this->assertFalse($request->workOrders()->exists());
        $this->assertFalse($request->transitions()->exists());
    }

    public function test_local_report_preserves_requester_recorder_and_reported_asset_snapshot(): void
    {
        $asset = $this->asset();
        $requester = User::factory()->create(['is_active' => true]);
        $recorder = User::factory()->create(['is_active' => true]);
        $request = $this->row($this->attributes([
            'requester_id' => $requester->id, 'recorded_by' => $recorder->id,
            'reported_asset_id' => $asset->id, 'reported_company_id' => $asset->company_id,
            'reported_asset_text' => null,
        ]));
        $this->assertSame($requester->id, $request->requester->id);
        $this->assertSame($recorder->id, $request->recorder->id);
        $this->assertSame($asset->id, $request->reportedAsset->id);
        $this->assertSame($asset->company_id, $request->reportedCompany->id);
        $this->assertSame('2026-12-14', $request->created_at->toDateString());
        $this->assertNull($request->reported_at);
    }

    public function test_unidentified_asset_is_preserved_without_creating_master_asset(): void
    {
        $before = MaintenanceAsset::query()->count();
        $request = $this->row($this->attributes());
        $this->assertNull($request->reportedAsset);
        $this->assertNull($request->reportedCompany);
        $this->assertSame('Unidentified synthetic asset.', $request->reported_asset_text);
        $this->assertSame($before, MaintenanceAsset::query()->count());
    }

    public function test_external_requester_can_be_unresolved_without_fabricating_user_id(): void
    {
        $request = $this->row($this->external(['reported_at' => '2026-12-13 02:00:00']));
        $this->assertNull($request->requester_id);
        $this->assertNull($request->requester);
        $this->assertSame('Synthetic external requester', $request->reported_requester);
        $this->assertNotNull($request->recorder);
        $this->assertSame('2026-12-13 02:00:00', $request->reported_at->toDateTimeString());
        foreach (['fingerprint', 'idempotency_key', 'external_ref', 'reported_requester', 'description'] as $key) {
            $this->assertArrayNotHasKey($key, $request->toArray());
        }
    }

    public function test_same_external_reference_in_same_namespace_cannot_create_second_ticket(): void
    {
        $first = $this->row($this->external());
        $this->rejects([1062], fn () => $this->row($this->external(['description' => 'Different report.'])));
        $this->assertSame(1, MaintenanceRequest::query()->where('external_namespace', $first->external_namespace)
            ->where('external_ref', $first->external_ref)->count());
    }

    public function test_different_namespace_case_sensitive_reference_and_missing_reference_are_distinct(): void
    {
        $first = $this->row($this->external());
        $second = $this->row($this->external(['external_namespace' => 'synthetic-source-b']));
        $case = $this->row($this->external(['external_ref' => 'ss-001']));
        $noRef = $this->external(['external_namespace' => null, 'external_ref' => null]);
        $third = $this->row($noRef);
        $fourth = $this->row(array_replace($noRef, [
            'request_no' => 'TEST-'.Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
        ]));
        $this->assertCount(5, array_unique([$first->id, $second->id, $case->id, $third->id, $fourth->id]));
    }

    public function test_request_number_and_idempotency_key_have_independent_unique_constraints(): void
    {
        $first = $this->row($this->attributes());
        $this->rejects([1062], fn () => $this->row($this->attributes(['request_no' => $first->request_no])));
        $this->rejects([1062], fn () => $this->row($this->attributes(['idempotency_key' => $first->idempotency_key])));
    }

    public function test_invalid_source_and_missing_requester_identity_are_rejected(): void
    {
        foreach ([
            $this->attributes(['source_system' => 'unknown']),
            $this->attributes(['source_system' => 'LOCAL']),
            $this->attributes(['requester_id' => null]),
            $this->attributes(['external_namespace' => 'local-namespace', 'external_ref' => 'local-ref']),
            $this->external(['reported_requester' => null]),
            $this->external(['reported_requester' => '   ']),
        ] as $attributes) {
            $this->rejects([3819, 4025], fn () => $this->row($attributes));
        }
    }

    public function test_external_reference_pair_and_nonblank_original_report_are_enforced(): void
    {
        foreach ([
            $this->external(['external_namespace' => null]),
            $this->external(['external_ref' => null]),
            $this->external(['external_ref' => '   ']),
            $this->external(['external_namespace' => ' synthetic-source-a']),
            $this->attributes(['description' => '   ']),
            $this->attributes(['request_no' => '   ']),
            $this->attributes(['fingerprint' => 'too-short']),
            $this->attributes(['reported_asset_text' => null]),
        ] as $attributes) {
            $this->rejects([3819, 4025], fn () => $this->row($attributes));
        }
    }

    public function test_reported_asset_requires_company_and_references_existing_rows(): void
    {
        $asset = $this->asset();
        $this->rejects([3819, 4025], fn () => $this->row($this->attributes([
            'reported_asset_id' => $asset->id, 'reported_company_id' => null,
        ])));
        $this->rejects([1452], fn () => $this->row($this->attributes([
            'reported_asset_id' => 999999999, 'reported_company_id' => $asset->company_id,
        ])));
        $this->rejects([1452], fn () => $this->row($this->attributes(['recorded_by' => 999999999])));
        $request = $this->row($this->attributes([
            'reported_asset_id' => $asset->id, 'reported_company_id' => $asset->company_id,
        ]));
        $this->rejects([1451], fn () => DB::table('maintenance_assets')->where('id', $asset->id)->delete());
        $this->assertDatabaseHas('maintenance_requests', ['id' => $request->id]);
    }

    public function test_original_report_is_immutable_in_model_and_rollback_refuses_history(): void
    {
        $request = $this->row($this->attributes());
        try {
            $request->forceFill(['description' => 'Changed'])->save();
            $this->fail('Expected immutable update rejection.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tidak dapat diubah', $exception->getMessage());
        }
        try {
            $request->delete();
            $this->fail('Expected immutable delete rejection.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tidak dapat dihapus', $exception->getMessage());
        }
        $migration = require database_path('migrations/2026_12_14_090001_create_maintenance_requests_table.php');
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_requests', ['id' => $request->id, 'description' => 'Synthetic repair report.']);
    }
}
