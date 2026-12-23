<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ListVehicleCompliance
{
    public function __construct(private readonly ResolveDailyVehicleCompliance $resolve, private readonly ResolveOperationalCalendarDay $calendarDay) {}

    public function paginate(
        string $date,
        CarbonImmutable $asOf,
        ?int $companyId,
        ?string $status,
        int $perPage,
        int $page,
        ?callable $observe = null,
        ?array $allowedCompanyIds = null
    ): LengthAwarePaginator {
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta')->addDay()->utc()->format('Y-m-d H:i:s');

        return DB::transaction(function () use ($date, $asOf, $companyId, $status, $perPage, $page, $end, $observe, $allowedCompanyIds): LengthAwarePaginator {
            $query = MaintenanceVehicleProfile::query()->with('asset.company')
                ->where(function ($q): void {
                    // Keep historical participants even if the current master is inactive or has changed.
                    $q->whereHas('operationalEnrollments')
                        ->orWhere(function ($legacy): void {
                            $legacy->whereIn('meter_mode', [
                                MaintenanceVehicleProfile::METER_ODOMETER_KM,
                                MaintenanceVehicleProfile::METER_BOTH,
                            ])->whereHas('asset', fn ($asset) => $asset->where('asset_type', 'vehicle'));
                        });
                })->where(function ($q) use ($end, $asOf): void {
                    $q->whereNull('created_at')->orWhere(function ($known) use ($end, $asOf): void {
                        $known->where('created_at', '<', $end)
                            ->where('created_at', '<=', $asOf->utc()->format('Y-m-d H:i:s'));
                    });
                });

            if ($companyId !== null) {
                // Coarse candidate reduction only; final filter uses effective calendar owner.
                $query->where(function ($q) use ($companyId): void {
                    $q->whereHas('asset', fn ($asset) => $asset->where('company_id', $companyId))
                        ->orWhereHas('operationalEnrollments.calendar', fn ($calendar) => $calendar->where('company_id', $companyId));
                });
            }

            // Lifetime is this report transaction only, never shared across requests.
            $calendarCache = new ComplianceReportCalendarCache($this->calendarDay, $date);
            $total = 0;
            $items = [];
            $offset = ($page - 1) * $perPage;
            // Evaluate before pagination, without accumulating every row in memory.
            // Exact total requires scanning candidates; benchmark at release gate F.
            foreach ($query->lazyById(100) as $profile) {
                $row = $this->resolve->resolve($profile, $date, $asOf, reportCache: $calendarCache);
                if (($allowedCompanyIds !== null && ! in_array($row['obligation_company_id'], $allowedCompanyIds, true))
                    || ($companyId !== null && $row['obligation_company_id'] !== $companyId)
                    || ($status !== null && $row['obligation_status'] !== $status)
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

            return new LengthAwarePaginator($items, $total, $perPage, $page);
        });
    }
}
