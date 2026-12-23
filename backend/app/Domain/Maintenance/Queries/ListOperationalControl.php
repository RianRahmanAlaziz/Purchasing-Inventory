<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read-only coverage preview, not a business overdue decision.
 * Current eligible roster; evidence by measurement time, not entry deadline.
 */
final class ListOperationalControl
{
    public function paginate(
        CarbonImmutable $start,
        CarbonImmutable $end,
        CarbonImmutable $asOf,
        ?int $companyId,
        ?string $status,
        int $perPage,
        ?array $allowedCompanies = null
    ): LengthAwarePaginator {
        $startUtc = $start->utc()->format('Y-m-d H:i:s');
        $endUtc = $end->utc()->format('Y-m-d H:i:s');
        $asOfUtc = $asOf->utc()->format('Y-m-d H:i:s');

        // Natural key (profile, type, measured_at) ensures one row at MAX.
        // Use a grouped join to avoid one query per profile.
        $last = DB::table('maintenance_meter_readings')
            ->where('meter_type', MaintenanceMeterReading::TYPE_ODOMETER_KM)
            ->where('measured_at', '<', $endUtc)
            ->where('measured_at', '<=', $asOfUtc)
            ->select('vehicle_profile_id')
            ->selectRaw('MAX(measured_at) AS latest_at')
            ->groupBy('vehicle_profile_id');

        $query = DB::table('maintenance_vehicle_profiles as vp')
            ->join('maintenance_assets as ma', 'ma.id', '=', 'vp.asset_id')
            ->join('companies as c', 'c.id', '=', 'ma.company_id')
            ->leftJoinSub($last, 'last_meter', 'last_meter.vehicle_profile_id', '=', 'vp.id')
            ->leftJoin('maintenance_meter_readings as mr', function ($join): void {
                $join->on('mr.vehicle_profile_id', '=', 'vp.id')
                    ->on('mr.measured_at', '=', 'last_meter.latest_at')
                    ->where('mr.meter_type', MaintenanceMeterReading::TYPE_ODOMETER_KM);
            })
            ->where('ma.is_active', true)
            ->where('ma.asset_type', 'vehicle')
            ->whereNull('c.deleted_at')
            ->whereIn('vp.meter_mode', [
                MaintenanceVehicleProfile::METER_ODOMETER_KM,
                MaintenanceVehicleProfile::METER_BOTH,
            ])
            ->select([
                'vp.id as vehicle_profile_id', 'vp.asset_id',
                'ma.asset_code', 'ma.asset_name', 'ma.company_id as owner_company_id',
                'c.name as owner_company_name', 'vp.fleet_number', 'vp.registration_number',
                'vp.meter_mode', 'mr.id as last_reading_id',
                'mr.measured_at as last_measured_at', 'mr.reading_value as last_reading_value',
            ])
            ->selectRaw("CASE WHEN mr.measured_at >= ? THEN 'recorded' ELSE 'not_recorded' END AS coverage_status", [$startUtc]);

        if ($allowedCompanies !== null) {
            $query->whereIn('ma.company_id', $allowedCompanies);
        }
        if ($companyId !== null) {
            $query->where('ma.company_id', $companyId);
        }
        if ($status === 'recorded') {
            $query->where('mr.measured_at', '>=', $startUtc);
        } elseif ($status === 'not_recorded') {
            $query->where(function ($missing) use ($startUtc): void {
                $missing->whereNull('mr.id')->orWhere('mr.measured_at', '<', $startUtc);
            });
        }

        $page = $query->orderBy('ma.company_id')->orderBy('vp.id')->paginate($perPage);
        $page->setCollection($page->getCollection()->map(static fn ($row): array => [
            'vehicle_profile_id' => (int) $row->vehicle_profile_id,
            'asset_id' => (int) $row->asset_id,
            'asset_code' => $row->asset_code,
            'asset_name' => $row->asset_name,
            'owner_company_id' => (int) $row->owner_company_id,
            'owner_company_name' => $row->owner_company_name,
            'fleet_number' => $row->fleet_number,
            'registration_number' => $row->registration_number,
            'meter_mode' => $row->meter_mode,
            'meter_type' => MaintenanceMeterReading::TYPE_ODOMETER_KM,
            'coverage_status' => $row->coverage_status,
            'manual_follow_up_candidate' => $row->coverage_status === 'not_recorded',
            'last_reading' => $row->last_reading_id === null ? null : [
                'id' => (int) $row->last_reading_id,
                'reading_value' => (string) $row->last_reading_value,
                'measured_at' => CarbonImmutable::parse($row->last_measured_at, 'UTC')->toIso8601String(),
            ],
        ]));

        return $page;
    }
}
