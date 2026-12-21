<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use Carbon\CarbonImmutable;

/** Shared read-only evaluator; mutation callers must supply their own locks and authorization. */
final class ResolveDailyVehicleCompliance
{
    public function __construct(
        private readonly ResolveVehicleOperationalHistory $history,
        private readonly ResolveOperationalCalendarDay $calendarDay,
        private readonly ResolveVehicleExemption $exemptions,
        private readonly EvaluateDailyVehicleCompliance $evaluate,
    ) {}

    public function resolve(MaintenanceVehicleProfile $profile, string $date, CarbonImmutable $asOf, bool $currentRead = false, ?ComplianceReportCalendarCache $reportCache = null): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta');
        $end = $start->addDay();
        $today = $asOf->setTimezone('Asia/Jakarta')->toDateString();
        $enrollment = $this->history->enrollment($profile, $date, $currentRead);
        if (! $currentRead && $reportCache !== null) {
            [$calendar, $day] = $reportCache->resolve($enrollment['calendar_id'] === null ? null : (int) $enrollment['calendar_id'], $date);
        } else {
            $calendar = $enrollment['calendar_id'] === null ? null
                : ($currentRead ? MaintenanceOperationalCalendar::query()->sharedLock() : MaintenanceOperationalCalendar::query())->find($enrollment['calendar_id']);
            $day = $this->calendarDay->resolveCalendar($calendar, $date, $currentRead);
        }
        $exemption = $enrollment['status'] === 'eligible' && $day['day_status'] === 'working_day'
            ? $this->exemptions->resolve($profile, $date, $asOf, $currentRead) : null;

        $readingQuery = $profile->meterReadings()
            ->where('meter_type', MaintenanceMeterReading::TYPE_ODOMETER_KM)
            ->where('measured_at', '>=', $start->utc()->format('Y-m-d H:i:s'))
            ->where('measured_at', '<', $end->utc()->format('Y-m-d H:i:s'))
            ->where('measured_at', '<=', $asOf->utc()->format('Y-m-d H:i:s'))
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('created_at')->orWhere('created_at', '<=', $asOf->utc()->format('Y-m-d H:i:s'));
            });
        $readings = ($currentRead ? $readingQuery->sharedLock() : $readingQuery)->get();

        $evidence = $readings->map(static fn (MaintenanceMeterReading $reading): array => [
            'meter_type' => $reading->meter_type,
            'measured_at' => CarbonImmutable::parse($reading->getRawOriginal('measured_at'), 'UTC'),
            'created_at' => $reading->getRawOriginal('created_at') === null ? null
                : CarbonImmutable::parse($reading->getRawOriginal('created_at'), 'UTC'),
        ]);
        $result = $this->evaluate->evaluate(
            $date, $asOf, $enrollment['status'], $day['day_status'], $exemption !== null, $evidence,
        );
        if ($enrollment['status'] === 'eligible' && $day['day_status'] !== 'working_day') {
            $result['reason_code'] = $day['reason_code'];
        }

        $pic = $this->history->pic($profile, $date, $currentRead);
        $currentPic = $today === $date ? $pic : $this->history->pic($profile, $today, $currentRead);
        $latest = $readings->first();
        $asset = $profile->asset;

        return $result + [
            'vehicle_profile_id' => (int) $profile->id,
            'asset_id' => (int) $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->asset_name,
            'owner_company_id' => (int) $asset->company_id,
            'owner_company_name' => $asset->company?->name,
            'obligation_company_id' => $calendar === null ? (int) $asset->company_id : (int) $calendar->company_id,
            'fleet_number' => $profile->fleet_number,
            'registration_number' => $profile->registration_number,
            'date' => $date,
            'enrollment_id' => $enrollment['enrollment_id'],
            'enrollment_status' => $enrollment['status'],
            'calendar_version_id' => $day['calendar_version_id'],
            'holiday_set_id' => $day['holiday_set_id'],
            'holiday_name' => $day['holiday_name'],
            'exemption_id' => $exemption?->id,
            'pic' => $pic,
            'follow_up_pic' => $currentPic,
            'reminder_count' => $profile->operationalReminders()->where('obligation_date', $date)
                ->where('created_at', '<=', $asOf->utc()->format('Y-m-d H:i:s'))->reorder()->count(),
            'pic_configuration_issue' => $currentPic['status'] !== 'assigned',
            'manual_follow_up_candidate' => $result['obligation_status'] === 'overdue' && $currentPic['status'] === 'assigned',
            'latest_daily_reading' => $latest === null ? null : [
                'id' => (int) $latest->id,
                'measured_at' => CarbonImmutable::parse($latest->getRawOriginal('measured_at'), 'UTC')->toIso8601String(),
                'created_at' => $latest->getRawOriginal('created_at') === null ? null
                    : CarbonImmutable::parse($latest->getRawOriginal('created_at'), 'UTC')->toIso8601String(),
                'reading_value' => (string) $latest->reading_value,
            ],
        ];
    }
}
