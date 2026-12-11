<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Current roster snapshot, one row per profile and supported document type. */
final class ListDocumentMonitoring
{
    public function __construct(private readonly ResolveDocumentMonitoring $resolve) {}

    public function paginate(array $filters, CarbonImmutable $asOf): LengthAwarePaginator
    {
        return DB::transaction(function () use ($filters, $asOf): LengthAwarePaginator {
            $query = MaintenanceVehicleProfile::query()->with('asset')
                ->where('created_at', '<=', $asOf->utc()->toDateTimeString())
                ->whereHas('asset', function ($asset) use ($filters): void {
                    $asset->whereIn('asset_type', ['vehicle', 'heavy_equipment']);
                    foreach (['company_id', 'asset_type'] as $field) {
                        if (isset($filters[$field])) {
                            $asset->where($field, $filters[$field]);
                        }
                    }
                    if (isset($filters['asset_active'])) {
                        $asset->where('is_active', (bool) $filters['asset_active']);
                    }
                });
            if (isset($filters['vehicle_profile_id'])) {
                $query->whereKey($filters['vehicle_profile_id']);
            }

            $types = isset($filters['document_type'])
                ? [$filters['document_type']] : MaintenanceDocumentRequirement::TYPES;
            $page = (int) ($filters['page'] ?? 1);
            $perPage = (int) ($filters['per_page'] ?? 15);
            $offset = ($page - 1) * $perPage;
            $total = 0;
            $items = [];
            // Stable profile ID then declared type order. Exact filtered total;
            // bounded page buffer, not a claim of bounded query count.
            foreach ($query->lazyById(100) as $profile) {
                foreach ($types as $type) {
                    $row = $this->resolve->resolve($profile, $type, $asOf);
                    if ((isset($filters['applicability']) && $row['applicability'] !== $filters['applicability'])
                        || (isset($filters['validity_status']) && $row['validity']['status'] !== $filters['validity_status'])
                        || (isset($filters['check_status']) && $row['check']['status'] !== $filters['check_status'])) {
                        continue;
                    }
                    if ($total >= $offset && count($items) < $perPage) {
                        $items[] = $row + [
                            'asset_code' => $profile->asset->asset_code,
                            'asset_name' => $profile->asset->asset_name,
                            'asset_type' => $profile->asset->asset_type,
                        ];
                    }
                    $total++;
                }
            }

            return new LengthAwarePaginator($items, $total, $perPage, $page);
        });
    }
}
