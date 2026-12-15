<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Models\User;

final class MaintenanceRequestPolicy
{
    private function eligible(User $user): bool
    {
        return $user->is_active
            && (
                $user->roles()
                ->where('guard_name', 'web')
                ->exists()
                || $user->employee()
                ->where('is_active', true)
                ->exists()
            );
    }

    public function create(User $user): bool
    {
        return $this->eligible($user)
            && $user->can(
                'maintenance.requests.create'
            );
    }

    public function createLinked(User $user): bool
    {
        return $this->create($user)
            && $user->can(
                'maintenance.requests.create-all-companies'
            )
            && $user->can(
                'maintenance.assets.view'
            )
            && $user->can(
                'maintenance.assets.view-all-companies'
            );
    }

    public function viewAny(User $user): bool
    {
        return $this->eligible($user)
            && $user->can(
                'maintenance.requests.view'
            );
    }

    public function viewAllCompanies(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can(
                'maintenance.requests.view-all-companies'
            );
    }

    // Provisional global triage only; no inferred company membership.
    public function review(User $user): bool
    {
        return $this->viewAllCompanies($user)
            && $user->can('maintenance.requests.review')
            && $user->can('maintenance.assets.view')
            && $user->can('maintenance.assets.view-all-companies');
    }

    private function decisionScope(User $user): bool
    {
        return $this->viewAllCompanies($user)
            && $user->can('maintenance.assets.view')
            && $user->can('maintenance.assets.view-all-companies');
    }

    public function approve(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.requests.approve');
    }

    public function reject(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.requests.reject');
    }

    public function resolveWithoutWorkOrder(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.requests.resolve-without-wo');
    }

    public function cancelOwn(User $user): bool
    {
        return $this->viewAny($user)
            && $user->can('maintenance.requests.cancel-own');
    }

    public function cancel(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.requests.cancel');
    }

    public function convertToWorkOrder(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.work-orders.create')
            && $user->can('maintenance.work-orders.create-all-companies');
    }

    public function viewHistory(User $user): bool
    {
        return $this->decisionScope($user)
            && $user->can('maintenance.requests.view-history');
    }

    public function view(
        User $user,
        MaintenanceRequest $maintenanceRequest,
    ): bool {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($this->viewAllCompanies($user)) {
            return true;
        }

        return $maintenanceRequest->requester_id !== null
            && (int) $maintenanceRequest->requester_id
            === (int) $user->id;
    }
}
