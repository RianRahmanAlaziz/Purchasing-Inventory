<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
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

        if (Gate::forUser($actor)->allows('viewAllCompanies', MaintenanceRequest::class)) {
            $scope = app(ResolveMaintenanceCompanyScope::class);
            $ids = $scope->companyIds($actor);
            $all = $scope->effectiveMode($actor) === 'all';
            $visible = [];
            foreach ((clone $query)->lazyById(100) as $row) {
                $state = app(ResolveMaintenanceRequestState::class)->resolve($row, CarbonImmutable::now('UTC'));
                $company = $state['reviewed_company_id'] ?? $row->reported_company_id;
                if ((int) $row->requester_id === (int) $actor->id
                    || ($state['status'] !== 'unknown' && in_array((int) $company, $ids, true))
                    || ($all && $company === null)) {
                    $visible[] = $row->id;
                }
            }
            $query->whereIn('id', $visible);
        }

        return $query;
    }
}
