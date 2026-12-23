<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;

final class MaintenanceOperationalCalendarPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.calendars.view')
            && $user->can('maintenance.vehicles.view-all-companies');
    }

    public function view(User $user, MaintenanceOperationalCalendar $resource): bool
    {
        return $this->viewAny($user) && app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $resource->company_id);
    }

    public function create(User $user): bool
    {
        return $user->is_active
            && $user->can('maintenance.calendars.manage')
            && $user->can('maintenance.vehicles.manage-all-companies');
    }

    public function publish(User $user, MaintenanceOperationalCalendar $calendar): bool
    {
        return $this->create($user) && app(ResolveMaintenanceCompanyScope::class)->allows($user, (int) $calendar->company_id);
    }
}
