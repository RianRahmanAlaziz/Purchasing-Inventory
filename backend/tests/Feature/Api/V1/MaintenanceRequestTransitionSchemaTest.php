<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use Carbon\CarbonImmutable;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class MaintenanceRequestTransitionSchemaTest extends TestCase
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

    private function event(MaintenanceRequest $request, array $changes = []): MaintenanceRequestTransition
    {
        $actor = User::factory()->create(['is_active' => true]);
        $asset = $this->asset();
        $row = new MaintenanceRequestTransition();
        $row->forceFill(array_replace([
            'request_id' => $request->id, 'sequence_no' => 1,
            'from_status' => 'requested', 'to_status' => 'reviewed',
            'reviewed_asset_id' => $asset->id, 'reviewed_company_id' => $asset->company_id,
            'actor_id' => $actor->id, 'reason' => 'Synthetic review.',
            'created_at' => '2026-12-14 03:01:00', 'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', 'Synthetic transition '.Str::uuid()),
        ], $changes))->save();

        return $row->refresh();
    }

    private function decision(MaintenanceRequest $request, array $changes = []): MaintenanceRequestTransition
    {
        return $this->event($request, array_replace([
            'sequence_no' => 2, 'from_status' => 'reviewed', 'to_status' => 'approved',
            'reviewed_asset_id' => null, 'reviewed_company_id' => null,
            'created_at' => '2026-12-14 03:02:00',
        ], $changes));
    }

    private function close(MaintenanceRequest $request, array $changes = []): MaintenanceRequestTransition
    {
        return $this->event($request, array_replace([
            'sequence_no' => 3, 'from_status' => 'approved', 'to_status' => 'closed_without_wo',
            'reviewed_asset_id' => null, 'reviewed_company_id' => null,
            'created_at' => '2026-12-14 03:03:00', 'resolution_note' => 'Synthetic resolution evidence.',
        ], $changes));
    }

    private function state(MaintenanceRequest $request): array
    {
        return app(ResolveMaintenanceRequestState::class)->resolve($request, CarbonImmutable::parse('2026-12-14 04:00:00', 'UTC'));
    }

    public function test_original_intake_is_requested_without_inventing_review_scope(): void
    {
        $request = $this->row($this->attributes());
        $this->assertSame([
            'status' => 'requested', 'reason_code' => 'recorded_history', 'sequence_no' => 0,
            'reviewed_asset_id' => null, 'reviewed_company_id' => null, 'reviewed_by' => null,
        ], $this->state($request));
        $this->assertCount(0, $request->transitions);
        $this->assertFalse(Schema::hasColumn('maintenance_requests', 'status'));
    }

    public function test_review_approval_and_no_wo_resolution_preserve_original_report(): void
    {
        $request = $this->row($this->attributes());
        $original = $request->getAttributes();
        $review = $this->event($request);
        $this->assertSame('reviewed', $this->state($request)['status']);
        $this->assertSame($review->reviewedAsset->id, $this->state($request)['reviewed_asset_id']);
        $this->assertSame($review->reviewedCompany->id, $this->state($request)['reviewed_company_id']);
        $this->assertSame($review->actor->id, $this->state($request)['reviewed_by']);
        $this->decision($request);
        $this->assertSame('approved', $this->state($request)['status']);
        $closed = $this->close($request);
        $this->assertSame('closed_without_wo', $this->state($request)['status']);
        $this->assertSame(3, $this->state($request)['sequence_no']);
        $this->assertSame($original, $request->fresh()->getAttributes());
        $this->assertSame($request->id, $closed->request->id);
        $this->assertSame([1, 2, 3], $request->transitions()->pluck('sequence_no')->all());
    }

    public function test_rejected_is_terminal_and_extra_history_is_not_projected_as_closed(): void
    {
        $request = $this->row($this->attributes());
        $this->event($request);
        $this->decision($request, ['to_status' => 'rejected']);
        $this->assertSame('rejected', $this->state($request)['status']);
        // SQL can constrain a row but cannot enforce the previous row's state.
        $this->close($request);
        $this->assertSame('unknown', $this->state($request)['status']);
        $this->assertNull($this->state($request)['reviewed_asset_id']);
    }

    public function test_missing_review_or_approval_fails_closed_and_never_falls_back(): void
    {
        $request = $this->row($this->attributes());
        $this->decision($request);
        $this->assertSame('unknown', $this->state($request)['status']);
        $this->assertSame('request_history_inconsistent', $this->state($request)['reason_code']);
        $other = $this->row($this->attributes());
        $this->event($other);
        $this->close($other);
        $this->assertSame('unknown', $this->state($other)['status']);
    }

    public function test_decider_must_differ_from_reviewer_recorder_and_known_requester(): void
    {
        foreach (['reviewer', 'recorder', 'requester'] as $maker) {
            $requester = User::factory()->create(['is_active' => true]);
            $request = $this->row($this->attributes(['requester_id' => $requester->id]));
            $review = $this->event($request);
            $actor = match ($maker) {
                'reviewer' => $review->actor_id,
                'recorder' => $request->recorded_by,
                'requester' => $request->requester_id,
            };
            $this->decision($request, ['actor_id' => $actor]);
            $this->assertSame('unknown', $this->state($request)['status']);
            $this->assertNull($this->state($request)['reviewed_by']);
        }
    }

    public function test_chronology_and_future_events_fail_closed(): void
    {
        foreach (['2026-12-14 02:59:59', '2026-12-14 04:00:01'] as $time) {
            $request = $this->row($this->attributes());
            $this->event($request, ['created_at' => $time]);
            $this->assertSame('unknown', $this->state($request)['status']);
        }
        $request = $this->row($this->attributes());
        $this->event($request);
        $this->decision($request, ['created_at' => '2026-12-14 03:00:59']);
        $this->assertSame('unknown', $this->state($request)['status']);
    }

    public function test_unique_sequence_and_transition_idempotency_key_prevent_duplicate_rows(): void
    {
        $request = $this->row($this->attributes());
        $review = $this->event($request);
        $this->rejects([1062], fn () => $this->event($request));
        $other = $this->row($this->attributes());
        $this->rejects([1062], fn () => $this->event($other, ['idempotency_key' => $review->idempotency_key]));
        $this->assertCount(1, $request->transitions()->get());
        $this->assertCount(0, $other->transitions()->get());
    }

    public function test_invalid_path_scope_content_and_fk_are_rejected(): void
    {
        $request = $this->row($this->attributes());
        foreach ([
            ['sequence_no' => 2], ['from_status' => 'REQUESTED'], ['to_status' => 'approved'],
            ['reviewed_asset_id' => null], ['reviewed_company_id' => null],
            ['reason' => '   '], ['fingerprint' => 'short'], ['resolution_note' => 'Premature resolution'],
        ] as $changes) {
            $this->rejects([3819, 4025], fn () => $this->event($request, $changes));
        }
        $this->rejects([3819, 4025], fn () => $this->close($request, ['resolution_note' => '   ']));
        $this->rejects([1452], fn () => $this->event($request, ['actor_id' => 999999999]));
        $this->assertCount(0, $request->transitions()->get());
    }

    public function test_transition_is_immutable_and_migration_rollback_refuses_history(): void
    {
        $request = $this->row($this->attributes());
        $event = $this->event($request);
        foreach (['reason', 'resolution_note', 'idempotency_key', 'fingerprint'] as $key) {
            $this->assertArrayNotHasKey($key, $event->toArray());
        }
        try {
            $event->forceFill(['reason' => 'Changed'])->save();
            $this->fail('Expected immutable update rejection.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tidak dapat diubah', $exception->getMessage());
        }
        try {
            $event->delete();
            $this->fail('Expected immutable deletion rejection.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tidak dapat dihapus', $exception->getMessage());
        }
        $migration = require database_path('migrations/2026_12_14_090002_create_maintenance_request_transitions_table.php');
        try {
            $migration->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_request_transitions', ['id' => $event->id, 'reason' => 'Synthetic review.']);
    }
}
