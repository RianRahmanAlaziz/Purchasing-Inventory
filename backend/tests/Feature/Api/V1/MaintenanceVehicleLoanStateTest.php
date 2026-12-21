<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Queries\ResolveMaintenanceVehicleLoanState;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceVehicleLoanStateTest extends TestCase
{
    use DatabaseTransactions, MaintenanceVehicleLoanSchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function state(MaintenanceVehicleLoan $loan, ?CarbonImmutable $at = null, bool $lock = false): array
    {
        return app(ResolveMaintenanceVehicleLoanState::class)->resolve($loan,
            $at ?? CarbonImmutable::instance($loan->planned_end_at)->addHour(), $lock);
    }

    private function project(MaintenanceVehicleLoan $loan, string $status): void
    {
        // Synthetic fixture projection only, never an application workflow.
        DB::table('maintenance_vehicle_loans')->where('id', $loan->id)->update(['status' => $status]);
    }

    private function approved(array $f): MaintenanceVehicleLoan
    {
        $loan = $this->loan($f);
        $this->event($loan, $f[3], ['created_at' => $loan->created_at]);
        $this->project($loan, 'approved');
        return $loan;
    }

    private function handedOver(array $f, array $changes = []): MaintenanceVehicleLoan
    {
        $loan = $this->approved($f);
        $this->event($loan, $f[3], array_replace($this->handoverFields(),
            ['created_at' => $loan->planned_start_at], $changes));
        $this->project($loan, 'handed_over');
        return $loan;
    }

    private function assertInvalid(MaintenanceVehicleLoan $loan, ?CarbonImmutable $at = null): void
    {
        $state = $this->state($loan, $at);
        $this->assertSame('unknown', $state['status']);
        $this->assertSame('vehicle_loan_history_inconsistent', $state['reason_code']);
        foreach (array_diff_key($state, ['status' => true, 'reason_code' => true]) as $value) {
            $this->assertNull($value);
        }
    }

    public function test_requested_is_valid_and_has_no_reservation_or_custody_projection(): void
    {
        $loan = $this->loan($this->fixture());
        $s = $this->state($loan);
        $this->assertSame('requested', $s['status']);
        $this->assertSame(0, $s['sequence_no']);
        $this->assertSame('recorded_history', $s['reason_code']);
        $this->assertFalse($s['custody_outstanding']);
        $this->assertFalse($s['is_overdue']);
        $this->assertFalse($s['is_expired_uncollected']);
        $this->assertNull($s['returned_late']);
    }

    public function test_approval_reads_fresh_history_and_expired_booking_is_only_a_flag(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $loan->load('events');
        $this->event($loan, $f[3], ['created_at' => $loan->created_at]);
        $this->project($loan, 'approved');
        $s = $this->state($loan, CarbonImmutable::instance($loan->planned_end_at)->subSecond(), true);
        $this->assertSame('requested', $loan->status);
        $this->assertCount(0, $loan->events);
        $this->assertSame('approved', $s['status']);
        $this->assertSame(1, $s['sequence_no']);
        $this->assertSame((int) $f[3]->id, $s['approved_by']);
        $this->assertFalse($s['is_expired_uncollected']);
        $this->assertTrue($this->state($loan, CarbonImmutable::instance($loan->planned_end_at))['is_expired_uncollected']);
        $this->assertSame('approved', $loan->fresh()->status);
    }

    public function test_handover_at_start_and_overdue_without_automatic_status_change(): void
    {
        $f = $this->fixture();
        $loan = $this->handedOver($f);
        $s = $this->state($loan, CarbonImmutable::instance($loan->planned_end_at));
        $this->assertSame('handed_over', $s['status']);
        $this->assertSame(2, $s['sequence_no']);
        $this->assertTrue($s['custody_outstanding']);
        $this->assertFalse($s['is_overdue']);
        $this->assertSame('12345.125', $s['odometer_out_km']);
        $this->assertSame('Synthetic handover condition', $s['condition_out']);
        $this->assertTrue($this->state($loan)['is_overdue']);
        $this->assertSame('handed_over', $loan->fresh()->status);
    }

    public function test_return_projects_exact_distance_and_late_return_flag_without_stock_or_meter_writes(): void
    {
        $f = $this->fixture();
        $loan = $this->handedOver($f);
        $before = [DB::table('stock_movements')->count(), DB::table('maintenance_meter_readings')->count()];
        $this->event($loan, $f[3], array_replace($this->returnFields(),
            ['created_at' => $loan->planned_end_at->copy()->addSecond()]));
        $this->project($loan, 'returned');
        $s = $this->state($loan);
        $this->assertSame('returned', $s['status']);
        $this->assertSame(3, $s['sequence_no']);
        $this->assertSame('12355.250', $s['odometer_in_km']);
        $this->assertSame('10.125', $s['distance_km']);
        $this->assertTrue($s['returned_late']);
        $this->assertFalse($s['custody_outstanding']);
        $this->assertFalse($s['is_overdue']);
        $this->assertSame((int) $f[3]->id, $s['returned_by']);
        $this->assertSame($before, [DB::table('stock_movements')->count(), DB::table('maintenance_meter_readings')->count()]);
    }

    public function test_return_exactly_at_end_and_equal_km_are_valid(): void
    {
        $f = $this->fixture();
        $loan = $this->handedOver($f);
        $this->event($loan, $f[3], array_replace($this->returnFields(),
            ['created_at' => $loan->planned_end_at, 'odometer_km' => '12345.125']));
        $this->project($loan, 'returned');
        $s = $this->state($loan);
        $this->assertSame('returned', $s['status']);
        $this->assertFalse($s['returned_late']);
        $this->assertSame('0.000', $s['distance_km']);
    }

    public function test_rejection_and_both_cancellation_paths_are_valid(): void
    {
        $f = $this->fixture();
        $rejected = $this->loan($f);
        $this->event($rejected, $f[3], ['event_type' => 'reject', 'to_status' => 'rejected']);
        $this->project($rejected, 'rejected');
        $this->assertSame('rejected', $this->state($rejected)['status']);
        $own = $this->loan($f);
        $this->event($own, $f[2], ['event_type' => 'cancel', 'to_status' => 'cancelled']);
        $this->project($own, 'cancelled');
        $this->assertSame((int) $f[2]->id, $this->state($own)['cancelled_by']);
        $approved = $this->approved($f);
        $this->event($approved, $f[3], ['sequence_no' => 2, 'event_type' => 'cancel', 'from_status' => 'approved', 'to_status' => 'cancelled']);
        $this->project($approved, 'cancelled');
        $s = $this->state($approved);
        $this->assertSame('cancelled', $s['status']);
        $this->assertSame(2, $s['sequence_no']);
        $this->assertFalse($s['custody_outstanding']);
    }

    public function test_self_approval_rejection_and_wrong_cancellation_actor_are_invalid(): void
    {
        $f = $this->fixture();
        foreach ([['approve', 'approved', $f[2]], ['reject', 'rejected', $f[2]], ['cancel', 'cancelled', $f[3]]] as [$op, $status, $actor]) {
            $loan = $this->loan($f);
            $this->event($loan, $actor, ['event_type' => $op, 'to_status' => $status]);
            $this->project($loan, $status);
            $this->assertInvalid($loan);
        }
        $loan = $this->approved($f);
        $this->event($loan, $f[2], ['sequence_no' => 2, 'event_type' => 'cancel', 'from_status' => 'approved', 'to_status' => 'cancelled']);
        $this->project($loan, 'cancelled');
        $this->assertInvalid($loan);
    }

    public function test_self_handover_and_self_return_are_invalid(): void
    {
        $f = $this->fixture();
        $loan = $this->approved($f);
        $this->event($loan, $f[2], array_replace($this->handoverFields(), ['created_at' => $loan->planned_start_at]));
        $this->project($loan, 'handed_over');
        $this->assertInvalid($loan);
        // Use a distinct vehicle because the synthetic invalid header is still in custody.
        $f = $this->fixture();
        $loan = $this->handedOver($f);
        $this->event($loan, $f[2], array_replace($this->returnFields(), ['created_at' => $loan->planned_end_at]));
        $this->project($loan, 'returned');
        $this->assertInvalid($loan);
    }

    public function test_early_or_expired_handover_and_expired_approval_are_invalid(): void
    {
        foreach (['early', 'expired'] as $kind) {
            $f = $this->fixture();
            $loan = $this->approved($f);
            $when = $kind === 'early' ? $loan->planned_start_at->copy()->subSecond() : $loan->planned_end_at;
            $this->event($loan, $f[3], array_replace($this->handoverFields(), ['created_at' => $when]));
            $this->project($loan, 'handed_over');
            $this->assertInvalid($loan);
        }
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3], ['created_at' => $loan->planned_end_at]);
        $this->project($loan, 'approved');
        $this->assertInvalid($loan);
    }

    public function test_decreasing_odometer_and_reverse_chronology_are_invalid(): void
    {
        foreach (['km', 'time'] as $kind) {
            $f = $this->fixture();
            $loan = $this->handedOver($f);
            $changes = $kind === 'km' ? ['odometer_km' => '12345.124', 'created_at' => $loan->planned_end_at]
                : ['created_at' => $loan->planned_start_at->copy()->subSecond()];
            $this->event($loan, $f[3], array_replace($this->returnFields(), $changes));
            $this->project($loan, 'returned');
            $this->assertInvalid($loan);
        }
    }

    public function test_missing_event_header_mismatch_and_event_after_terminal_are_invalid(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->event($loan, $f[3], array_replace($this->handoverFields(), ['created_at' => $loan->planned_start_at]));
        $this->project($loan, 'handed_over');
        $this->assertInvalid($loan);
        $loan = $this->loan($f);
        $this->project($loan, 'approved');
        $this->assertInvalid($loan);
        $loan = $this->loan($f);
        $this->event($loan, $f[3], ['event_type' => 'reject', 'to_status' => 'rejected']);
        $this->event($loan, $f[3], array_replace($this->handoverFields(), ['created_at' => $loan->planned_start_at]));
        $this->project($loan, 'rejected');
        $this->assertInvalid($loan);
    }

    public function test_future_header_or_event_fails_closed_not_historical_as_of(): void
    {
        $f = $this->fixture();
        $loan = $this->loan($f);
        $this->assertInvalid($loan, CarbonImmutable::instance($loan->created_at)->subSecond());
        $loan = $this->handedOver($f);
        $this->assertInvalid($loan, CarbonImmutable::instance($loan->planned_start_at)->subSecond());
        $this->assertSame('handed_over', $this->state($loan)['status']);
    }
}
