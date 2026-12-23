<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Current roster snapshot, one row per profile and supported document type. */
final class ListDocumentMonitoring
{
    public function __construct(private readonly ResolveDocumentMonitoring $resolve) {}

    public function paginate(
        array $filters,
        CarbonImmutable $asOf,
        ?callable $observe = null
    ): LengthAwarePaginator {
        return DB::transaction(function () use ($filters, $asOf, $observe): LengthAwarePaginator {
            $query = MaintenanceVehicleProfile::query()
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
            if (isset($filters['allowed_company_ids'])) {
                $query->whereHas('asset', fn ($asset) => $asset->whereIn('company_id', $filters['allowed_company_ids']));
            }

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
            // Stable profile ID then declared type order. Batch approved
            // histories and existence flags, never query per document slot.
            $query->chunkById(100, function ($profiles) use ($types, $asOf, $filters, $offset, $perPage, &$total, &$items, $observe): void {
                $profiles = new EloquentCollection($profiles->all());
                foreach ($this->resolve->resolveBatch($profiles, $types, $asOf) as $row) {
                    if ((isset($filters['applicability']) && $row['applicability'] !== $filters['applicability'])
                        || (isset($filters['validity_status']) && $row['validity']['status'] !== $filters['validity_status'])
                        || (isset($filters['check_status']) && $row['check']['status'] !== $filters['check_status'])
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
            });

            return new LengthAwarePaginator($items, $total, $perPage, $page);
        });
    }
}
