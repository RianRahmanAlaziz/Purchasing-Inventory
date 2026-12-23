<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenancePlan;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ListServiceSchedules
{
    public function __construct(
        private readonly ResolveServiceSchedule $resolve
    ) {}

    public function paginate(
        array $filters,
        CarbonImmutable $asOf,
        ?callable $observe = null
    ): LengthAwarePaginator {
        return DB::transaction(function () use (
            $filters,
            $asOf,
            $observe
        ): LengthAwarePaginator {
            $query = MaintenancePlan::query()->with([
                'vehicleProfile.asset.company',
                'openCycle.version',
                'openCycle.baseline',
            ])->where(
                'created_at',
                '<=',
                $asOf->utc()->toDateTimeString()
            );

            foreach (
                [
                    'plan_id' => 'id',
                    'vehicle_profile_id' => 'vehicle_profile_id',
                ] as $field => $column
            ) {
                if (isset($filters[$field])) {
                    $query->where($column, $filters[$field]);
                }
            }

            if (isset($filters['allowed_company_ids'])) {
                $query->whereHas('vehicleProfile.asset', fn ($asset) => $asset->whereIn('company_id', $filters['allowed_company_ids']));
            }

            if (isset($filters['company_id'])) {
                $query->whereHas(
                    'vehicleProfile.asset',
                    fn ($asset) => $asset->where(
                        'company_id',
                        $filters['company_id']
                    )
                );
            }

            if (isset($filters['asset_type'])) {
                $query->whereHas(
                    'vehicleProfile.asset',
                    fn ($asset) => $asset->where(
                        'asset_type',
                        $filters['asset_type']
                    )
                );
            }

            $page = (int) ($filters['page'] ?? 1);
            $perPage = (int) ($filters['per_page'] ?? 15);
            $offset = ($page - 1) * $perPage;
            $total = 0;
            $items = [];

            foreach ($query->lazyById(100) as $plan) {
                $row = $this->resolve->resolve($plan, $asOf);

                if (
                    isset($filters['status'])
                    && $row['status'] !== $filters['status']
                ) {
                    continue;
                }

                if ($observe !== null) {
                    $observe($row);
                }

                if ($total >= $offset && count($items) < $perPage) {
                    $items[] = $row;
                }

                $total++;
            }

            return new LengthAwarePaginator(
                $items,
                $total,
                $perPage,
                $page
            );
        });
    }
}
