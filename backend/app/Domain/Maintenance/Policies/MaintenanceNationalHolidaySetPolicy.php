<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Models\User;

final class MaintenanceNationalHolidaySetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.calendars.view')
            && $user->can('maintenance.vehicles.view-all-companies');
    }

    public function view(User $user, MaintenanceNationalHolidaySet $resource): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.calendars.manage')
            && $user->can('maintenance.vehicles.manage-all-companies');
    }

}
