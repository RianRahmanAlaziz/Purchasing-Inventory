<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;

/** Resolve recorded versions, never infer history from the current master. */
final class ResolveVehicleOperationalHistory
{
    public function enrollment(MaintenanceVehicleProfile $profile, string $date, bool $currentRead = false): array
    {
        $query = $profile->operationalEnrollments()->where('effective_from', '<=', $date);
        $row = ($currentRead ? $query->sharedLock() : $query)->first();

        return [
            'enrollment_id' => $row?->id,
            'calendar_id' => $row?->calendar_id,
            'effective_from' => $row?->effective_from->toDateString(),
            'eligible' => $row?->eligible,
            'status' => $row === null ? 'unknown' : ($row->eligible ? 'eligible' : 'not_eligible'),
        ];
    }

    public function pic(MaintenanceVehicleProfile $profile, string $date, bool $currentRead = false): array
    {
        $query = $profile->picAssignments()->where('effective_from', '<=', $date);
        $row = ($currentRead ? $query->sharedLock() : $query->with('pic:id,name,is_active'))->first();
        $user = $currentRead && $row?->user_id !== null
            ? User::query()->sharedLock()->find($row->user_id, ['id', 'name', 'is_active'])
            : $row?->pic;

        return [
            'assignment_id' => $row?->id,
            'user_id' => $row?->user_id,
            'name' => $user?->name,
            'effective_from' => $row?->effective_from->toDateString(),
            // Account availability is current, not historical account activity.
            'status' => $row === null ? 'unknown' : ($row->user_id === null ? 'unassigned' : ($user?->is_active ? 'assigned' : 'unavailable')),
            'availability_basis' => 'current_account_status',
        ];
    }
}
