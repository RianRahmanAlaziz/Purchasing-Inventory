<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Internal current-history projection, not authorization or a historical as-of
 * query. The header status is a cached invariant, not the source of truth.
 */
final class ResolveMaintenanceWorkOrderState
{
    public function resolve(MaintenanceWorkOrder $workOrder, CarbonImmutable $at, bool $lockForUpdate = false): array
    {
        $header = $workOrder->newQuery()->whereKey($workOrder->getKey());
        if ($lockForUpdate) {
            if ($workOrder->getConnection()->transactionLevel() === 0) {
                throw new LogicException('Locking Work Order projection requires a transaction.');
            }
            $header->lockForUpdate();
        }
        // Ignore previously loaded relations and stale header attributes.
        $row = $header->first();
        if ($row === null || $row->created_at->greaterThan($at)
            || ! in_array($row->status, MaintenanceWorkOrder::STATUSES, true)) {
            return $this->invalid();
        }

        $result = $this->emptyState();
        $result['status'] = 'draft';
        $result['reason_code'] = 'recorded_history';
        $result['sequence_no'] = 0;
        $result['completion_count'] = 0;
        $result['rework_count'] = 0;
        $last = $row->created_at;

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
                'assign' => ['draft', 'assigned'],
                'reassign' => ['assigned', 'assigned'],
                'start' => ['assigned', 'in_progress'],
                'complete' => ['in_progress', 'completed'],
                'return_for_rework' => ['completed', 'in_progress'],
                'close' => ['completed', 'closed'],
                'cancel' => in_array($result['status'], ['draft', 'assigned'], true)
                    ? [$result['status'], 'cancelled'] : null,
                default => null,
            };
            if ($expected === null || [$event->from_status, $event->to_status] !== $expected) {
                return $this->invalid();
            }

            $actor = (int) $event->actor_id;
            $eventAt = $event->created_at->toISOString();
            $assignment = in_array($event->event_type, ['assign', 'reassign'], true);
            if ($assignment) {
                if ($event->assignee_id === null || $event->planned_at === null
                    || ! in_array($event->execution_mode, ['internal', 'vendor'], true)) {
                    return $this->invalid();
                }
                $result['assignee_id'] = (int) $event->assignee_id;
                $result['planned_at'] = $event->planned_at->toISOString();
                $result['execution_mode'] = $event->execution_mode;
                $result['assigned_by'] = $actor;
                $result['assigned_at'] = $eventAt;
            } elseif ($event->assignee_id !== null || $event->planned_at !== null || $event->execution_mode !== null) {
                return $this->invalid();
            }

            if ($event->event_type === 'complete') {
                if ($event->actual_work === null || trim($event->actual_work) === ''
                    || $event->work_result === null || trim($event->work_result) === '') {
                    return $this->invalid();
                }
            } elseif ($event->actual_work !== null || $event->work_result !== null) {
                return $this->invalid();
            }

            switch ($event->event_type) {
                case 'start':
                    if ($actor !== $result['assignee_id'] || $result['started_at'] !== null) {
                        return $this->invalid();
                    }
                    $result['started_at'] = $eventAt;
                    $result['started_by'] = $actor;
                    break;
                case 'complete':
                    if ($actor !== $result['assignee_id'] || $result['started_at'] === null) {
                        return $this->invalid();
                    }
                    $result['completion_count']++;
                    $result['last_completed_at'] = $eventAt;
                    $result['last_completed_by'] = $actor;
                    $result['last_actual_work'] = $event->actual_work;
                    $result['last_work_result'] = $event->work_result;
                    break;
                case 'return_for_rework':
                case 'close':
                    // Provisional independent verification applies to both
                    // acceptance and return. No post-start reassignment.
                    if ($result['last_completed_by'] === null
                        || in_array($actor, [$result['assignee_id'], $result['started_by'], $result['last_completed_by']], true)) {
                        return $this->invalid();
                    }
                    $result['last_verified_at'] = $eventAt;
                    $result['last_verified_by'] = $actor;
                    if ($event->event_type === 'close') {
                        $result['closed_at'] = $eventAt;
                    } else {
                        $result['rework_count']++;
                    }
                    break;
                case 'cancel':
                    if ($result['started_at'] !== null) {
                        return $this->invalid();
                    }
                    $result['cancelled_at'] = $eventAt;
                    $result['cancelled_by'] = $actor;
                    break;
            }

            $result['status'] = $event->to_status;
            $result['sequence_no'] = $event->sequence_no;
            $last = $event->created_at;
        }

        if ($row->status !== $result['status']) {
            return $this->invalid();
        }

        return $result;
    }

    private function emptyState(): array
    {
        return [
            'status' => 'unknown', 'reason_code' => 'work_order_history_inconsistent',
            'sequence_no' => null, 'assignee_id' => null, 'planned_at' => null,
            'execution_mode' => null, 'assigned_by' => null, 'assigned_at' => null,
            'started_at' => null, 'started_by' => null,
            'last_completed_at' => null, 'last_completed_by' => null,
            'last_actual_work' => null, 'last_work_result' => null,
            'completion_count' => null, 'rework_count' => null,
            'last_verified_at' => null, 'last_verified_by' => null, 'closed_at' => null,
            'cancelled_at' => null, 'cancelled_by' => null,
        ];
    }

    private function invalid(): array
    {
        return $this->emptyState();
    }
}
