<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class VisibleMaintenanceRequests
{
    public function query(User $actor): Builder
    {
        Gate::forUser($actor)->authorize(
            'viewAny',
            MaintenanceRequest::class
        );

        $query = MaintenanceRequest::query();

        if (
            ! Gate::forUser($actor)->allows(
                'viewAllCompanies',
                MaintenanceRequest::class
            )
        ) {
            $query->where(
                'requester_id',
                $actor->id
            );
        }

        return $query;
    }
}
