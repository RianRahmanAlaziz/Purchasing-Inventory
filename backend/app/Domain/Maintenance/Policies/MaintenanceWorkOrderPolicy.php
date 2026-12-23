<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class MaintenanceWorkOrderPolicy
{
    // Provisional global read only. Neither creator, requester, asset PIC
    // nor assignment is an implicit grant of Work Order access.
    public function viewAny(User $user): bool
    {
        return Gate::forUser($user)->allows('viewAllCompanies', MaintenanceRequest::class)
            && $user->can('maintenance.assets.view')
            && $user->can('maintenance.assets.view-all-companies')
            && $user->can('maintenance.work-orders.view')
            && $user->can('maintenance.work-orders.view-all-companies');
    }

    public function assign(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.assign')
            && $user->can('maintenance.work-orders.assign-all-companies');
    }

    public function receiveAssignment(User $user): bool
    {
        return $user->is_active
            && ($user->roles()->where('guard_name', 'web')->exists()
                || $user->employee()->where('is_active', true)->exists())
            && $user->can('maintenance.work-orders.be-assigned');
    }

    // Explicit cross-company execution authority is NOT global read access.
    // The Action must additionally prove the actor is the current PIC.
    public function start(User $user): bool
    {
        return $this->receiveAssignment($user)
            && $user->can('maintenance.work-orders.execute-all-companies')
            && $user->can('maintenance.work-orders.start');
    }

    public function complete(User $user): bool
    {
        return $this->receiveAssignment($user)
            && $user->can('maintenance.work-orders.execute-all-companies')
            && $user->can('maintenance.work-orders.complete');
    }

    public function returnForRework(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.verify-all-companies')
            && $user->can('maintenance.work-orders.return-for-rework');
    }

    public function close(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.verify-all-companies')
            && $user->can('maintenance.work-orders.close');
    }

    public function cancel(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.cancel')
            && $user->can('maintenance.work-orders.cancel-all-companies');
    }

    // Assigned read is a separate, narrow scope; never grant global viewAny.
    // Existing explicit cross-company execution scope is required in this
    // provisional slice until the final PT authorization matrix is approved.
    public function viewAssigned(User $user): bool
    {
        return $this->receiveAssignment($user)
            && $user->can('maintenance.work-orders.execute-all-companies')
            && $user->can('maintenance.work-orders.view-assigned');
    }

    public function uploadEvidence(User $user): bool
    {
        return $this->viewAssigned($user)
            && $user->can('maintenance.work-orders.evidence.upload');
    }

    public function viewEvidence(User $user): bool
    {
        return ($this->viewAny($user) || $this->viewAssigned($user))
            && $user->can('maintenance.work-orders.evidence.view');
    }

    // Explicit Warehouse handover authority. No implicit permission from
    // PIC assignment, role names, or generic inventory adjustment.
    public function issuePart(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.parts.issue')
            && $user->can('maintenance.work-orders.parts.issue-all-companies');
    }

    public function returnPart(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.parts.return')
            && $user->can('maintenance.work-orders.parts.return-all-companies');
    }

    public function planPart(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.parts.plan')
            && $user->can('maintenance.work-orders.parts.plan-all-companies');
    }

    public function viewParts(User $user): bool
    {
        return ($this->viewAny($user) || $this->viewAssigned($user))
            && $user->can('maintenance.work-orders.parts.view');
    }

    public function viewHistory(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.work-orders.view-history');
    }

    public function view(User $user, MaintenanceWorkOrder $workOrder): bool
    {
        return $this->viewAny($user) && app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $workOrder->company_id);
    }
}
