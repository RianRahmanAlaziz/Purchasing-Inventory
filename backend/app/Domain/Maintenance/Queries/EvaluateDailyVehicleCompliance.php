<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Pure daily obligation decision. No database writes, authorization or reminders.
 * Caller supplies date-effective enrollment/calendar and validated exemption evidence.
 * Reading timestamps must be UTC instants (original created_at, never updated_at).
 */
final class EvaluateDailyVehicleCompliance
{
    /**
     * @param iterable<array{meter_type:string, measured_at:CarbonImmutable, created_at:?CarbonImmutable}> $readings
     * @return array{obligation_status:string, coverage_status:string, reason_code:string, cutoff_at:string}
     */
    public function evaluate(
        string $date,
        CarbonImmutable $asOf,
        string $enrollmentStatus,
        string $calendarStatus,
        bool $hasApprovedExemption,
        iterable $readings,
    ): array {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta');
        if (! $start || $start->toDateString() !== $date || $start->greaterThan($asOf)) {
            throw new InvalidArgumentException('Invalid or future obligation date.');
        }
        if (! in_array($enrollmentStatus, ['unknown', 'eligible', 'not_eligible'], true)
            || ! in_array($calendarStatus, ['unknown', 'working_day', 'not_required'], true)) {
            throw new InvalidArgumentException('Invalid compliance evidence status.');
        }

        $end = $start->addDay();
        $cutoff = $start->setTime(16, 0, 0);
        $recorded = false;
        $timely = false;
        $unknownEntry = false;

        foreach ($readings as $reading) {
            $measured = $reading['measured_at'];
            $created = $reading['created_at'];
            if ($reading['meter_type'] !== MaintenanceMeterReading::TYPE_ODOMETER_KM
                || $measured->lessThan($start) || $measured->greaterThanOrEqualTo($end)
                || $measured->greaterThan($asOf)
                || ($created !== null && $created->greaterThan($asOf))) {
                continue;
            }

            $recorded = true;
            if ($created === null || $created->lessThan($measured)) {
                $unknownEntry = true;
            } elseif ($created->lessThanOrEqualTo($cutoff)) {
                $timely = true;
            }
        }

        [$status, $reason] = match (true) {
            $enrollmentStatus === 'unknown' => ['unknown', 'enrollment_not_verified'],
            $enrollmentStatus === 'not_eligible' => ['not_required', 'not_eligible'],
            $calendarStatus === 'unknown' => ['unknown', 'calendar_not_ready'],
            $calendarStatus === 'not_required' => ['not_required', 'calendar_not_required'],
            $hasApprovedExemption => ['exempt', 'approved_exemption'],
            $timely => ['on_time', 'recorded_by_cutoff'],
            $unknownEntry => ['unknown', 'entry_timestamp_unreliable'],
            $recorded => ['late', 'recorded_after_cutoff'],
            $asOf->lessThanOrEqualTo($cutoff) => ['pending', 'awaiting_reading'],
            default => ['overdue', 'cutoff_passed_without_reading'],
        };

        return [
            'obligation_status' => $status,
            'coverage_status' => $recorded ? 'recorded' : 'not_recorded',
            'reason_code' => $reason,
            'cutoff_at' => $cutoff->utc()->toIso8601String(),
        ];
    }
}
