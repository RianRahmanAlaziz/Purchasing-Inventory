<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class VisibleAssignedMaintenanceWorkOrders
{
    public const ACTIVE_STATUSES = ['assigned', 'in_progress', 'completed'];

    public function query(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAssigned', MaintenanceWorkOrder::class);

        // Candidate selection only. The controller must validate the linked
        // ledger and current assignee before returning any candidate details.
        // Existing (assignee_id, work_order_id) and (work_order_id, sequence_no)
        // indexes support the correlated latest-assignment predicate.
        return MaintenanceWorkOrder::query()
            ->whereNotNull('request_id')
            ->where('work_type', 'corrective')
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->whereExists(function ($assignment) use ($actor): void {
                $assignment->selectRaw('1')->from('maintenance_work_order_events as assignment')
                    ->whereColumn('assignment.work_order_id', 'maintenance_work_orders.id')
                    ->where('assignment.assignee_id', $actor->id)
                    ->whereIn('assignment.event_type', ['assign', 'reassign'])
                    ->whereNotExists(function ($later): void {
                        $later->selectRaw('1')->from('maintenance_work_order_events as later_assignment')
                            ->whereColumn('later_assignment.work_order_id', 'assignment.work_order_id')
                            ->whereColumn('later_assignment.sequence_no', '>', 'assignment.sequence_no')
                            ->whereIn('later_assignment.event_type', ['assign', 'reassign']);
                    });
            });
    }
}
