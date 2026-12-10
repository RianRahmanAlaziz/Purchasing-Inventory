<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Models\User;

final class MaintenanceVehicleExemptionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.vehicles.view')
            && $user->can('maintenance.vehicles.view-all-companies')
            && $user->can('maintenance.exemptions.view');
    }

    public function view(User $user, MaintenanceVehicleExemption $exemption): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.vehicles.manage')
            && $user->can('maintenance.vehicles.manage-all-companies')
            && $user->can('maintenance.exemptions.request');
    }

    public function decide(User $user, MaintenanceVehicleExemption $exemption): bool
    {
        return $user->is_active
            && $user->can('maintenance.vehicles.manage')
            && $user->can('maintenance.vehicles.manage-all-companies')
            && $user->can('maintenance.exemptions.decide')
            && (int) $user->id !== (int) $exemption->requested_by;
    }
}
