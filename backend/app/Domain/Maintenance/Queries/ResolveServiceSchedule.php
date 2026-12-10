<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenanceServiceRecord;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;

/**
 * Current snapshot only; not a historical status reconstruction.
 * Caller owns authorization and report transaction.
 */
final class ResolveServiceSchedule
{
    public function __construct(private readonly EvaluateServiceDue $evaluate) {}

    public function resolve(MaintenancePlan $plan, CarbonImmutable $asOf): array
    {
        $today = $asOf->setTimezone('Asia/Jakarta')->toDateString();
        $profile = $plan->vehicleProfile;
        $asset = $profile->asset;
        $effective = $plan->versions()->where('effective_from', '<=', $today)
            ->where('published_at', '<=', $asOf->utc()->toDateTimeString())->first();
        $cycle = $plan->openCycle;
        $version = $cycle?->version;
        $baseline = $cycle?->baseline;
        $evidence = [];
        $issue = null;
        $assessment = null;

        if ($cycle === null) {
            $issue = $plan->serviceCycles()->exists() || $plan->serviceRecords()->exists()
                ? 'open_cycle_missing_with_history'
                : ($effective === null ? 'no_effective_version' : 'baseline_missing');
            // Targets are not fabricated without a verified baseline.
            if ($effective !== null && $issue === 'baseline_missing') {
                $assessment = $this->evaluate->evaluate($this->rule($effective), null, [], $asOf);
            }
        } elseif ($version === null || $baseline === null || $effective === null
            || $cycle->opened_at->greaterThan($asOf)
            || $baseline->verified_at->greaterThan($baseline->created_at)
            || $baseline->created_at->greaterThan($cycle->opened_at)
            || $baseline->service_date->toDateString() > $baseline->verified_at->copy()->setTimezone('Asia/Jakarta')->toDateString()
            || (int) $baseline->recorded_by === (int) $baseline->verified_by
            || $version->published_at->greaterThan($cycle->opened_at)
            || $version->effective_from->toDateString() > $cycle->opened_at->copy()->setTimezone('Asia/Jakarta')->toDateString()) {
            $issue = 'cycle_evidence_unreliable';
        } else {
            $values = ['service_date' => $baseline->service_date->toDateString(),
                'odometer_km' => $baseline->odometer_km, 'hourmeter_hours' => $baseline->hourmeter_hours];
            $current = [];
            foreach ([
                ['odometer_km', 'odometer_reading_id', 'interval_km', $profile->usesOdometer()],
                ['hourmeter_hours', 'hourmeter_reading_id', 'interval_hours', $profile->usesHourmeter()],
            ] as [$field, $idField, $interval, $supported]) {
                if ($version->{$interval} === null) {
                    continue;
                }
                $meter = $this->meter($profile, $baseline, $field, $idField, $supported, $asOf);
                $evidence[$field] = $meter;
                if (! $meter['baseline_reliable']) {
                    $values[$field] = null;
                }
                $current[$field] = $meter['usable'] ? $meter['reading_value'] : null;
            }
            $assessment = $this->evaluate->evaluate($this->rule($version), $values, $current, $asOf);
        }

        return [
            'plan_id' => (int) $plan->id,
            'vehicle_profile_id' => (int) $profile->id,
            'asset_id' => (int) $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->asset_name,
            'asset_type' => $asset->asset_type,
            'asset_active' => (bool) $asset->is_active,
            'owner_company_id' => (int) $asset->company_id,
            'owner_company_name' => $asset->company?->name,
            'service_code' => $plan->service_code,
            'service_name' => $version?->service_name ?? $effective?->service_name,
            'effective_version_id' => $effective?->id,
            'pinned_version_id' => $version?->id,
            'cycle_id' => $cycle?->id,
            'baseline_service_id' => $baseline?->id,
            'baseline_service_date' => $baseline?->service_date->toDateString(),
            'status' => $assessment['status'] ?? 'unknown',
            'reason_code' => $issue ?? $assessment['reason_code'],
            'triggers' => $assessment['triggers'] ?? [],
            'meter_evidence' => $evidence,
            'as_of_date' => $today,
        ];
    }

    private function meter(MaintenanceVehicleProfile $profile, MaintenanceServiceRecord $baseline, string $field, string $idField, bool $supported, CarbonImmutable $asOf): array
    {
        $result = [
            'baseline_reliable' => true, 'usable' => false, 'reason_code' => 'current_meter_missing',
            'reading_id' => null, 'reading_value' => null, 'measured_at' => null, 'created_at' => null, 'corrected_at' => null,
        ];
        if (! $supported) {
            return array_replace($result, ['baseline_reliable' => false, 'reason_code' => 'meter_mode_unsupported']);
        }
        if ($baseline->{$field} === null) {
            return array_replace($result, ['baseline_reliable' => false, 'reason_code' => 'baseline_meter_missing']);
        }
        $query = $profile->meterReadings()->where('meter_type', $field);
        $linked = null;
        if ($baseline->{$idField} !== null) {
            $linked = (clone $query)->find($baseline->{$idField});
            if ($linked === null || ! $this->reliable($linked, $asOf)
                || $linked->reading_value !== $baseline->{$field}
                || $linked->measured_at->copy()->setTimezone('Asia/Jakarta')->toDateString() !== $baseline->service_date->toDateString()
                || $linked->created_at->greaterThan($baseline->verified_at)
                || ($linked->corrected_at !== null && $linked->corrected_at->greaterThan($baseline->verified_at))) {
                return array_replace($result, ['baseline_reliable' => false, 'reason_code' => 'baseline_meter_reconciliation_required']);
            }
        }

        // Do not silently fall back from the latest measured row to an older
        // apparently healthy value when the latest evidence is unreliable.
        $latest = (clone $query)->where('measured_at', '<=', $asOf->utc()->toDateTimeString())->first();
        if ($latest === null) {
            return $result;
        }
        $result = array_replace($result, [
            'reading_id' => (int) $latest->id, 'reading_value' => $latest->reading_value,
            'measured_at' => $latest->measured_at->toIso8601String(),
            'created_at' => $latest->created_at?->toIso8601String(),
            'corrected_at' => $latest->corrected_at?->toIso8601String(),
        ]);
        if (! $this->reliable($latest, $asOf)) {
            return array_replace($result, ['reason_code' => 'current_meter_timestamp_unreliable']);
        }
        $measuredDate = $latest->measured_at->copy()->setTimezone('Asia/Jakarta')->toDateString();
        $serviceDate = $baseline->service_date->toDateString();
        if ($measuredDate < $serviceDate || ($measuredDate === $serviceDate
            && ($linked === null || $latest->measured_at->lessThan($linked->measured_at)))) {
            return array_replace($result, ['reason_code' => 'meter_not_proven_after_service']);
        }

        $before = (clone $query)->where('measured_at', '<', $latest->measured_at->format('Y-m-d H:i:s'))->first();
        if ($before !== null && (! $this->reliable($before, $asOf)
            || StockDecimal::parse($latest->reading_value) < StockDecimal::parse($before->reading_value))) {
            return array_replace($result, ['reason_code' => 'meter_history_inconsistent']);
        }
        if (StockDecimal::parse($latest->reading_value) < StockDecimal::parse($baseline->{$field})) {
            return array_replace($result, ['reason_code' => 'meter_below_baseline']);
        }

        return array_replace($result, ['usable' => true, 'reason_code' => 'latest_reliable_reading']);
    }

    private function reliable(MaintenanceMeterReading $reading, CarbonImmutable $asOf): bool
    {
        return $reading->created_at !== null
            && $reading->measured_at->lessThanOrEqualTo($asOf)
            && $reading->created_at->greaterThanOrEqualTo($reading->measured_at)
            && $reading->created_at->lessThanOrEqualTo($asOf)
            && ($reading->corrected_at === null || ($reading->corrected_at->greaterThanOrEqualTo($reading->created_at)
                && $reading->corrected_at->lessThanOrEqualTo($asOf)));
    }

    private function rule($version): array
    {
        return $version->only(['interval_km', 'interval_hours', 'interval_months', 'warning_km', 'warning_hours', 'warning_days']);
    }
}
