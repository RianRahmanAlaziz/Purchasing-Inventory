<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Calendar evidence only. Vehicle enrollment and deadline evaluation are separate. */
final class ResolveOperationalCalendarDay
{
    public function resolve(int $companyId, string $date): array
    {
        $calendar = MaintenanceOperationalCalendar::query()->where('company_id', $companyId)->first();

        return $this->resolveCalendar($calendar, $date);
    }

    public function resolveCalendar(?MaintenanceOperationalCalendar $calendar, string $date, bool $currentRead = false): array
    {
        $local = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta');
        if (! $local || $local->toDateString() !== $date) {
            throw new \InvalidArgumentException('Invalid local calendar date.');
        }

        $versionQuery = $calendar?->versions()->where('effective_from', '<=', $date)->orderByDesc('effective_from');
        $version = $currentRead ? $versionQuery?->sharedLock()->first() : $versionQuery?->first();
        $result = ['calendar_version_id' => $version?->id, 'holiday_set_id' => null, 'holiday_name' => null];
        if ($version === null) {
            return $result + ['day_status' => 'unknown', 'reason_code' => 'calendar_not_configured'];
        }

        if ($currentRead) {
            DB::table('maintenance_national_holiday_years')->where('year', $local->year)->sharedLock()->first();
        }
        $setQuery = MaintenanceNationalHolidaySet::query()->where('year', $local->year)
            ->where('effective_from', '<=', $date)->orderByDesc('effective_from');
        $set = ($currentRead ? $setQuery->sharedLock() : $setQuery)->first();
        $result['holiday_set_id'] = $set?->id;

        if ($set !== null && $set->verified_complete) {
            $holidayQuery = $set->holidays()->where('holiday_date', $date);
            $holiday = ($currentRead ? $holidayQuery->sharedLock() : $holidayQuery)->first();
            if ($holiday !== null) {
                $result['holiday_name'] = $holiday->name;

                return $result + ['day_status' => 'not_required', 'reason_code' => 'national_holiday'];
            }
        }

        if (! in_array($local->dayOfWeekIso, $version->working_days, true)) {
            return $result + ['day_status' => 'not_required', 'reason_code' => 'non_working_day'];
        }

        if ($set === null || ! $set->verified_complete) {
            return $result + ['day_status' => 'unknown', 'reason_code' => 'holiday_calendar_not_ready'];
        }

        return $result + ['day_status' => 'working_day', 'reason_code' => 'scheduled_working_day'];
    }
}
