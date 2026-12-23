<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class VisibleMaintenanceWorkOrders
{
    public function query(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', MaintenanceWorkOrder::class);

        return MaintenanceWorkOrder::query()->whereIn('company_id', app(ResolveMaintenanceCompanyScope::class)->requireIds($actor));
    }
}
