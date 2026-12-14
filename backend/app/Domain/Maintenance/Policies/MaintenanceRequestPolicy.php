<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Policies;

use App\Models\User;

/** Provisional own-intake only; not a tenant or request-read policy. */
final class MaintenanceRequestPolicy
{
    public function create(User $user): bool
    {
        return $user->is_active
            && ($user->roles()->where('guard_name', 'web')->exists()
                || $user->employee()->where('is_active', true)->exists())
            && $user->can('maintenance.requests.create');
    }

    public function createLinked(User $user): bool
    {
        return $this->create($user)
            && $user->can('maintenance.requests.create-all-companies')
            && $user->can('maintenance.assets.view')
            && $user->can('maintenance.assets.view-all-companies');
    }
}
