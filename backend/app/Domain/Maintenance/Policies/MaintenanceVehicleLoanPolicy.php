<?php
declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;

final class MaintenanceVehicleLoanPolicy
{
    private function employee(User $user): bool
    {
        return $user->is_active && $user->employee()->where('is_active', true)->exists();
    }
    private function scoped(User $user, int $companyId): bool
    {
        return app(ResolveMaintenanceCompanyScope::class)->allows($user, $companyId);
    }
    public function create(User $user, int $companyId): bool
    {
        return $this->employee($user) && $user->can('maintenance.vehicle-loans.create') && $this->scoped($user, $companyId);
    }
    public function viewOwn(User $user, MaintenanceVehicleLoan $loan): bool
    {
        return $this->employee($user) && $user->can('maintenance.vehicle-loans.view-own')
            && (int) $loan->borrower_id === (int) $user->id;
    }
    public function cancelOwn(User $user, MaintenanceVehicleLoan $loan): bool
    {
        return $this->viewOwn($user, $loan) && $user->can('maintenance.vehicle-loans.cancel-own');
    }
    public function view(User $user, MaintenanceVehicleLoan $loan): bool
    {
        return $this->viewOwn($user, $loan) || $this->officer($user, $loan, 'view', false);
    }
    private function officer(User $user, MaintenanceVehicleLoan $loan, string $permission, bool $independent = true): bool
    {
        return $user->is_active && $user->roles()->where('guard_name', 'web')->exists()
            && $user->can('maintenance.vehicle-loans.view')
            && $user->can('maintenance.vehicle-loans.'.$permission)
            && (! $independent || (int) $loan->borrower_id !== (int) $user->id)
            && $this->scoped($user, (int) $loan->company_id);
    }
    public function approve(User $user, MaintenanceVehicleLoan $loan): bool { return $this->officer($user, $loan, 'approve'); }
    public function reject(User $user, MaintenanceVehicleLoan $loan): bool { return $this->officer($user, $loan, 'reject'); }
    public function cancel(User $user, MaintenanceVehicleLoan $loan): bool { return $this->officer($user, $loan, 'cancel'); }
    public function handover(User $user, MaintenanceVehicleLoan $loan): bool { return $this->officer($user, $loan, 'handover'); }
    public function receiveReturn(User $user, MaintenanceVehicleLoan $loan): bool { return $this->officer($user, $loan, 'return'); }
}
