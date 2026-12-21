<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;

/** Exemption evidence only. Calendar and enrollment must be evaluated separately. */
final class ResolveVehicleExemption
{
    public function resolve(MaintenanceVehicleProfile $profile, string $date, CarbonImmutable $asOf, bool $currentRead = false): ?MaintenanceVehicleExemption
    {
        $query = $profile->exemptions()
            ->where('status', MaintenanceVehicleExemption::STATUS_APPROVED)
            ->where('from_date', '<=', $date)->where('to_date', '>=', $date)
            ->whereNotNull('decided_by')->whereNotNull('decided_at')
            ->whereColumn('decided_by', '!=', 'requested_by')
            ->where('decided_at', '<=', $asOf->utc()->format('Y-m-d H:i:s'));
        $rows = ($currentRead ? $query->sharedLock() : $query)->get();

        // Fail closed if inconsistent overlapping approved legacy rows exist.
        if ($rows->count() !== 1) {
            return null;
        }
        $row = $rows->sole();
        $cutoff = CarbonImmutable::parse($row->from_date->toDateString().' 16:00:00', 'Asia/Jakarta');
        if ($row->decided_at->greaterThan($cutoff)
            || $row->requested_at->greaterThan($row->decided_at)) {
            return null;
        }

        return $row;
    }
}
