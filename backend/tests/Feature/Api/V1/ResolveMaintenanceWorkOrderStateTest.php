<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\MaintenanceWorkOrderSchemaFixtures;
use Tests\TestCase;

final class ResolveMaintenanceWorkOrderStateTest extends TestCase
{
    use DatabaseTransactions, MaintenanceWorkOrderSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function draft(): MaintenanceWorkOrder
    {
        return $this->workOrder($this->fixture(), ['created_at' => '2026-12-14 00:00:00']);
    }

    private function state(MaintenanceWorkOrder $wo, bool $lock = false): array
    {
        return app(ResolveMaintenanceWorkOrderState::class)->resolve(
            $wo, CarbonImmutable::parse('2026-12-14 01:00:00', 'UTC'), $lock
        );
    }

    private function officer(): int
    {
        return (int) User::factory()->create(['is_active' => true])->id;
    }

    // Raw fixture writes simulate persisted histories only. No Action yet.
    private function transition(MaintenanceWorkOrder $wo, int $seq, string $type, string $from, string $to, int $actor, array $changes = []): void
    {
        $this->event($wo, array_replace([
            'sequence_no' => $seq, 'event_type' => $type,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor,
            'assignee_id' => null, 'planned_at' => null, 'execution_mode' => null,
            'created_at' => sprintf('2026-12-14 00:%02d:00', $seq),
            'actual_work' => $type === 'complete' ? 'Synthetic work attempt '.$seq : null,
            'work_result' => $type === 'complete' ? 'Synthetic result '.$seq : null,
        ], $changes));
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => $to]);
    }

    private function assign(MaintenanceWorkOrder $wo, int $assignee, int $seq = 1, string $mode = 'internal'): void
    {
        $this->transition($wo, $seq, $seq === 1 ? 'assign' : 'reassign',
            $seq === 1 ? 'draft' : 'assigned', 'assigned', $this->officer(), [
                'assignee_id' => $assignee, 'planned_at' => '2026-12-15 08:00:00', 'execution_mode' => $mode,
            ]);
    }

    private function complete(MaintenanceWorkOrder $wo, int $assignee): void
    {
        $this->assign($wo, $assignee);
        $this->transition($wo, 2, 'start', 'assigned', 'in_progress', $assignee);
        $this->transition($wo, 3, 'complete', 'in_progress', 'completed', $assignee);
    }

    private function assertUnknown(MaintenanceWorkOrder $wo): void
    {
        $result = $this->state($wo);
        $this->assertSame('unknown', $result['status']);
        $this->assertSame('work_order_history_inconsistent', $result['reason_code']);
        foreach (array_diff_key($result, ['status' => true, 'reason_code' => true]) as $value) {
            $this->assertNull($value);
        }
    }

    public function test_draft_resolves_without_inventing_assignment_or_execution(): void
    {
        $wo = $this->draft();
        $state = $this->state($wo);
        $this->assertSame('draft', $state['status']);
        $this->assertSame('recorded_history', $state['reason_code']);
        $this->assertSame(0, $state['sequence_no']);
        $this->assertSame(0, $state['completion_count']);
        $this->assertSame(0, $state['rework_count']);
        $this->assertNull($state['assignee_id']);
        $this->assertNull($state['started_at']);
        $this->assertNull($state['closed_at']);
    }

    public function test_reassignment_projects_latest_internal_pic_for_vendor(): void
    {
        $wo = $this->draft();
        $first = $this->officer();
        $second = $this->officer();
        $this->assign($wo, $first);
        $this->assertSame($first, $this->state($wo)['assignee_id']);
        $this->assign($wo, $second, 2, 'vendor');
        $state = $this->state($wo);
        $this->assertSame('assigned', $state['status']);
        $this->assertSame($second, $state['assignee_id']);
        $this->assertSame('vendor', $state['execution_mode']);
        $this->assertNotNull($state['planned_at']);
        $this->assertSame(2, $state['sequence_no']);
        $this->assertSame(2, $wo->events()->count());
    }

    public function test_start_complete_and_independent_close_project_audited_actors(): void
    {
        $wo = $this->draft();
        $pic = $this->officer();
        $this->complete($wo, $pic);
        $completed = $this->state($wo);
        $this->assertSame('completed', $completed['status']);
        $this->assertSame($pic, $completed['started_by']);
        $this->assertSame($pic, $completed['last_completed_by']);
        $this->assertSame(1, $completed['completion_count']);
        $this->assertSame('Synthetic work attempt 3', $completed['last_actual_work']);
        $this->assertSame('Synthetic result 3', $completed['last_work_result']);
        $this->assertNull($completed['closed_at']);
        $verifier = $this->officer();
        $this->transition($wo, 4, 'close', 'completed', 'closed', $verifier);
        $closed = $this->state($wo);
        $this->assertSame('closed', $closed['status']);
        $this->assertSame($verifier, $closed['last_verified_by']);
        $this->assertSame($closed['last_verified_at'], $closed['closed_at']);
        $this->assertSame(4, $closed['sequence_no']);
    }

    public function test_rework_preserves_first_start_and_previous_completion_history(): void
    {
        $wo = $this->draft();
        $pic = $this->officer();
        $verifier = $this->officer();
        $this->complete($wo, $pic);
        $first = $this->state($wo);
        $this->transition($wo, 4, 'return_for_rework', 'completed', 'in_progress', $verifier);
        $returned = $this->state($wo);
        $this->assertSame('in_progress', $returned['status']);
        $this->assertSame($first['last_completed_at'], $returned['last_completed_at']);
        $this->assertSame(1, $returned['rework_count']);
        $this->transition($wo, 5, 'complete', 'in_progress', 'completed', $pic);
        $this->transition($wo, 6, 'close', 'completed', 'closed', $verifier);
        $closed = $this->state($wo);
        $this->assertSame('closed', $closed['status']);
        $this->assertSame($first['started_at'], $closed['started_at']);
        $this->assertNotSame($first['last_completed_at'], $closed['last_completed_at']);
        $this->assertSame(2, $closed['completion_count']);
        $this->assertSame('Synthetic result 5', $closed['last_work_result']);
        $this->assertSame('Synthetic result 3', $wo->events()->where('sequence_no', 3)->sole()->work_result);
        $this->assertSame(1, $closed['rework_count']);
        $this->assertSame(6, $wo->events()->count());
    }

    public function test_cancel_from_draft_or_assigned_is_terminal_and_preserves_assignment(): void
    {
        foreach (['draft', 'assigned'] as $from) {
            $wo = $this->draft();
            $pic = $this->officer();
            if ($from === 'assigned') {
                $this->assign($wo, $pic);
            }
            $actor = $this->officer();
            $this->transition($wo, $from === 'draft' ? 1 : 2, 'cancel', $from, 'cancelled', $actor);
            $state = $this->state($wo);
            $this->assertSame('cancelled', $state['status']);
            $this->assertSame($actor, $state['cancelled_by']);
            $this->assertNotNull($state['cancelled_at']);
            $this->assertSame($from === 'draft' ? null : $pic, $state['assignee_id']);
            $this->assertNull($state['started_at']);
        }
    }

    public function test_non_assignee_cannot_start_or_complete_recorded_history(): void
    {
        foreach (['start', 'complete'] as $type) {
            $wo = $this->draft();
            $pic = $this->officer();
            $this->assign($wo, $pic);
            if ($type === 'complete') {
                $this->transition($wo, 2, 'start', 'assigned', 'in_progress', $pic);
            }
            $this->transition($wo, $type === 'start' ? 2 : 3, $type,
                $type === 'start' ? 'assigned' : 'in_progress',
                $type === 'start' ? 'in_progress' : 'completed', $this->officer());
            $this->assertUnknown($wo);
        }
    }

    public function test_executor_cannot_verify_close_or_return_own_work(): void
    {
        foreach (['close' => 'closed', 'return_for_rework' => 'in_progress'] as $type => $to) {
            $wo = $this->draft();
            $pic = $this->officer();
            $this->complete($wo, $pic);
            $this->transition($wo, 4, $type, 'completed', $to, $pic);
            $this->assertUnknown($wo);
        }
    }

    public function test_missing_sequence_or_invalid_previous_state_fails_closed(): void
    {
        $wo = $this->draft();
        $this->transition($wo, 2, 'start', 'assigned', 'in_progress', $this->officer());
        $this->assertUnknown($wo);
        $other = $this->draft();
        $this->transition($other, 1, 'close', 'completed', 'closed', $this->officer());
        $this->assertUnknown($other);
    }

    public function test_terminal_state_cannot_be_reopened_or_cancelled_after_start(): void
    {
        $wo = $this->draft();
        $this->transition($wo, 1, 'cancel', 'draft', 'cancelled', $this->officer());
        $this->transition($wo, 2, 'assign', 'draft', 'assigned', $this->officer(), [
            'assignee_id' => $this->officer(), 'planned_at' => '2026-12-15 08:00:00', 'execution_mode' => 'internal',
        ]);
        $this->assertUnknown($wo);
        $other = $this->draft();
        $this->complete($other, $this->officer());
        $this->transition($other, 4, 'cancel', 'assigned', 'cancelled', $this->officer());
        $this->assertUnknown($other);
        $closed = $this->draft();
        $this->complete($closed, $this->officer());
        $this->transition($closed, 4, 'close', 'completed', 'closed', $this->officer());
        $this->transition($closed, 5, 'return_for_rework', 'completed', 'in_progress', $this->officer());
        $this->assertUnknown($closed);
    }

    public function test_future_or_nonmonotonic_history_fails_closed(): void
    {
        foreach (['2026-12-13 23:59:59', '2026-12-14 01:00:01'] as $time) {
            $wo = $this->draft();
            $this->transition($wo, 1, 'cancel', 'draft', 'cancelled', $this->officer(), ['created_at' => $time]);
            $this->assertUnknown($wo);
        }
        $wo = $this->draft();
        $pic = $this->officer();
        $this->assign($wo, $pic);
        $this->transition($wo, 2, 'start', 'assigned', 'in_progress', $pic, ['created_at' => '2026-12-14 00:00:30']);
        $this->assertUnknown($wo);
        $future = $this->workOrder($this->fixture(), ['created_at' => '2026-12-14 01:00:01']);
        $this->assertUnknown($future);
    }

    public function test_header_status_mismatch_fails_closed_in_both_directions(): void
    {
        $wo = $this->draft();
        DB::table('maintenance_work_orders')->where('id', $wo->id)->update(['status' => 'closed']);
        $this->assertUnknown($wo);
        $other = $this->draft();
        $this->assign($other, $this->officer());
        DB::table('maintenance_work_orders')->where('id', $other->id)->update(['status' => 'draft']);
        $this->assertUnknown($other);
    }

    public function test_fresh_locking_projection_ignores_stale_header_and_loaded_events(): void
    {
        $wo = $this->draft();
        $wo->load('events');
        $this->assertCount(0, $wo->events);
        $pic = $this->officer();
        $this->assign($wo, $pic);
        $this->assertSame('draft', $wo->status);
        $before = $wo->fresh()->getAttributes();
        $state = $this->state($wo, true);
        $this->assertSame('assigned', $state['status']);
        $this->assertSame($pic, $state['assignee_id']);
        $this->assertSame($before, $wo->fresh()->getAttributes());
        $this->assertSame(1, $wo->events()->count());
    }

    public function test_historical_identity_is_not_current_eligibility_or_asset_scope(): void
    {
        $wo = $this->draft();
        $pic = $this->officer();
        $this->assign($wo, $pic);
        User::query()->whereKey($pic)->update(['is_active' => false]);
        $wo->asset->forceFill(['is_active' => false])->save();
        $state = $this->state($wo);
        $this->assertSame('assigned', $state['status']);
        $this->assertSame($pic, $state['assignee_id']);
        $this->assertSame('recorded_history', $state['reason_code']);
    }
}
