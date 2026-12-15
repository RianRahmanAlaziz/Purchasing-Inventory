<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * Current-history projection only. Not authorization, availability across
 * bookings, meter master validation, or a historical as-of query.
 */
final class ResolveMaintenanceVehicleLoanState
{
    public function resolve(MaintenanceVehicleLoan $loan, CarbonImmutable $at, bool $lockForUpdate = false): array
    {
        $query = $loan->newQuery()->whereKey($loan->getKey());
        if ($lockForUpdate) {
            if ($loan->getConnection()->transactionLevel() === 0) {
                throw new LogicException('Locking vehicle loan projection requires a transaction.');
            }
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null || $row->created_at->greaterThan($at)
            || ! in_array($row->status, MaintenanceVehicleLoan::STATUSES, true)
            || $row->planned_start_at->lessThanOrEqualTo($row->created_at)
            || $row->planned_end_at->lessThanOrEqualTo($row->planned_start_at)
            || trim($row->purpose) === '' || trim($row->loan_no) === '') {
            return $this->invalid();
        }

        $result = $this->invalid();
        $result['status'] = 'requested';
        $result['reason_code'] = 'recorded_history';
        $result['sequence_no'] = 0;
        $last = $row->created_at;
        $borrower = (int) $row->borrower_id;
        $history = $row->events();
        if ($lockForUpdate) {
            $history->lockForUpdate();
        }

        foreach ($history->get() as $event) {
            if ($event->sequence_no !== $result['sequence_no'] + 1
                || $event->from_status !== $result['status']
                || $event->created_at->lessThan($last) || $event->created_at->greaterThan($at)
                || trim($event->reason) === '') {
                return $this->invalid();
            }
            $expected = match ($event->event_type) {
                'approve' => ['requested', 'approved'],
                'reject' => ['requested', 'rejected'],
                'handover' => ['approved', 'handed_over'],
                'return' => ['handed_over', 'returned'],
                'cancel' => in_array($result['status'], ['requested', 'approved'], true)
                    ? [$result['status'], 'cancelled'] : null,
                default => null,
            };
            if ($expected === null || [$event->from_status, $event->to_status] !== $expected) {
                return $this->invalid();
            }
            $actor = (int) $event->actor_id;
            // Requested cancellation belongs to the borrower; approved
            // cancellation and all officer commands must be independent.
            $ownCancellation = $event->event_type === 'cancel' && $result['status'] === 'requested';
            if ($ownCancellation ? $actor !== $borrower : $actor === $borrower) {
                return $this->invalid();
            }
            $physical = in_array($event->event_type, ['handover', 'return'], true);
            if ($physical) {
                if ($event->odometer_km === null || $event->condition_note === null
                    || trim($event->condition_note) === '') {
                    return $this->invalid();
                }
                try {
                    $km = StockDecimal::parse($event->odometer_km);
                } catch (InvalidArgumentException) {
                    return $this->invalid();
                }
            } elseif ($event->odometer_km !== null || $event->condition_note !== null) {
                return $this->invalid();
            }

            $eventAt = $event->created_at->toISOString();
            switch ($event->event_type) {
                case 'approve':
                    if ($event->created_at->greaterThanOrEqualTo($row->planned_end_at)) {
                        return $this->invalid();
                    }
                    $result['approved_by'] = $actor;
                    $result['approved_at'] = $eventAt;
                    break;
                case 'reject':
                    $result['rejected_by'] = $actor;
                    $result['rejected_at'] = $eventAt;
                    break;
                case 'cancel':
                    $result['cancelled_by'] = $actor;
                    $result['cancelled_at'] = $eventAt;
                    break;
                case 'handover':
                    if ($event->created_at->lessThan($row->planned_start_at)
                        || $event->created_at->greaterThanOrEqualTo($row->planned_end_at)) {
                        return $this->invalid();
                    }
                    $result['handed_over_by'] = $actor;
                    $result['handed_over_at'] = $eventAt;
                    $result['odometer_out_km'] = StockDecimal::format($km);
                    $result['condition_out'] = $event->condition_note;
                    break;
                case 'return':
                    if ($result['odometer_out_km'] === null
                        || $km < StockDecimal::parse($result['odometer_out_km'])) {
                        return $this->invalid();
                    }
                    $result['returned_by'] = $actor;
                    $result['returned_at'] = $eventAt;
                    $result['odometer_in_km'] = StockDecimal::format($km);
                    $result['condition_in'] = $event->condition_note;
                    $result['distance_km'] = StockDecimal::format($km - StockDecimal::parse($result['odometer_out_km']));
                    $result['returned_late'] = $event->created_at->greaterThan($row->planned_end_at);
                    break;
            }
            $result['status'] = $event->to_status;
            $result['sequence_no'] = $event->sequence_no;
            $last = $event->created_at;
        }

        $outstanding = $result['status'] === 'handed_over';
        $expectedCustody = $outstanding ? (int) $row->asset_id : null;
        $actualCustody = $row->outstanding_asset_id === null ? null : (int) $row->outstanding_asset_id;
        if ($row->status !== $result['status'] || $actualCustody !== $expectedCustody) {
            return $this->invalid();
        }
        $result['custody_outstanding'] = $outstanding;
        $result['is_overdue'] = $outstanding && $at->greaterThan($row->planned_end_at);
        $result['is_expired_uncollected'] = $result['status'] === 'approved'
            && $at->greaterThanOrEqualTo($row->planned_end_at);

        return $result;
    }

    private function invalid(): array
    {
        return [
            'status' => 'unknown', 'reason_code' => 'vehicle_loan_history_inconsistent', 'sequence_no' => null,
            'approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'rejected_at' => null,
            'cancelled_by' => null, 'cancelled_at' => null, 'handed_over_by' => null, 'handed_over_at' => null,
            'returned_by' => null, 'returned_at' => null, 'odometer_out_km' => null, 'odometer_in_km' => null,
            'condition_out' => null, 'condition_in' => null, 'distance_km' => null,
            'custody_outstanding' => null, 'is_overdue' => null, 'is_expired_uncollected' => null,
            'returned_late' => null,
        ];
    }
}
