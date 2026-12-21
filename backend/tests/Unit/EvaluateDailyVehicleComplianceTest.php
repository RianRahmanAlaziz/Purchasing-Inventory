<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Maintenance\Queries\EvaluateDailyVehicleCompliance;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvaluateDailyVehicleComplianceTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_daily_decision(
        string $asOf, string $enrollment, string $calendar, bool $exempt,
        array $readings, string $status, string $coverage, string $reason,
    ): void {
        $rows = array_map(static fn (array $row): array => [
            'meter_type' => $row[0],
            'measured_at' => CarbonImmutable::parse($row[1], 'UTC'),
            'created_at' => $row[2] === null ? null : CarbonImmutable::parse($row[2], 'UTC'),
        ], $readings);

        $actual = (new EvaluateDailyVehicleCompliance())->evaluate(
            '2026-12-10', CarbonImmutable::parse($asOf, 'UTC'),
            $enrollment, $calendar, $exempt, $rows,
        );

        self::assertSame($status, $actual['obligation_status']);
        self::assertSame($coverage, $actual['coverage_status']);
        self::assertSame($reason, $actual['reason_code']);
        self::assertSame('2026-12-10T09:00:00+00:00', $actual['cutoff_at']);
    }

    public static function cases(): iterable
    {
        $before = '2026-12-10 08:59:59';
        $cutoff = '2026-12-10 09:00:00';
        $after = '2026-12-10 09:00:01';
        $later = '2026-12-11 10:00:00';
        $timely = ['odometer_km', '2026-12-10 08:00:00', $cutoff];
        $late = ['odometer_km', '2026-12-10 08:30:00', $after];
        $unknown = ['odometer_km', '2026-12-10 07:00:00', null];
        $impossible = ['odometer_km', '2026-12-10 08:00:00', '2026-12-10 07:00:00'];

        yield 'before cutoff' => [$before, 'eligible', 'working_day', false, [], 'pending', 'not_recorded', 'awaiting_reading'];
        yield 'exact cutoff' => [$cutoff, 'eligible', 'working_day', false, [], 'pending', 'not_recorded', 'awaiting_reading'];
        yield 'after cutoff' => [$after, 'eligible', 'working_day', false, [], 'overdue', 'not_recorded', 'cutoff_passed_without_reading'];
        yield 'on time at cutoff' => [$cutoff, 'eligible', 'working_day', false, [$timely], 'on_time', 'recorded', 'recorded_by_cutoff'];
        yield 'late backfill' => [$later, 'eligible', 'working_day', false, [$late], 'late', 'recorded', 'recorded_after_cutoff'];
        yield 'later log does not erase timely evidence' => [$later, 'eligible', 'working_day', false, [$late, $timely], 'on_time', 'recorded', 'recorded_by_cutoff'];
        yield 'future entry ignored' => [$cutoff, 'eligible', 'working_day', false, [$late], 'pending', 'not_recorded', 'awaiting_reading'];
        yield 'hourmeter ignored' => [$after, 'eligible', 'working_day', false, [['hourmeter_hours', $before, $cutoff]], 'overdue', 'not_recorded', 'cutoff_passed_without_reading'];
        yield 'previous local day ignored' => [$after, 'eligible', 'working_day', false, [['odometer_km', '2026-12-09 16:59:59', $before]], 'overdue', 'not_recorded', 'cutoff_passed_without_reading'];
        yield 'local midnight included' => [$after, 'eligible', 'working_day', false, [['odometer_km', '2026-12-09 17:00:00', $before]], 'on_time', 'recorded', 'recorded_by_cutoff'];
        yield 'next local midnight excluded' => [$later, 'eligible', 'working_day', false, [['odometer_km', '2026-12-10 17:00:00', $later]], 'overdue', 'not_recorded', 'cutoff_passed_without_reading'];
        yield 'unverified enrollment' => [$after, 'unknown', 'working_day', true, [$timely], 'unknown', 'recorded', 'enrollment_not_verified'];
        yield 'not eligible precedes exemption' => [$after, 'not_eligible', 'working_day', true, [], 'not_required', 'not_recorded', 'not_eligible'];
        yield 'calendar unknown precedes exemption' => [$after, 'eligible', 'unknown', true, [], 'unknown', 'not_recorded', 'calendar_not_ready'];
        yield 'holiday with reading' => [$after, 'eligible', 'not_required', true, [$timely], 'not_required', 'recorded', 'calendar_not_required'];
        yield 'approved exemption' => [$after, 'eligible', 'working_day', true, [], 'exempt', 'not_recorded', 'approved_exemption'];
        yield 'unknown entry timestamp' => [$after, 'eligible', 'working_day', false, [$unknown], 'unknown', 'recorded', 'entry_timestamp_unreliable'];
        yield 'unknown plus late' => [$after, 'eligible', 'working_day', false, [$unknown, $late], 'unknown', 'recorded', 'entry_timestamp_unreliable'];
        yield 'proven timely despite unknown' => [$after, 'eligible', 'working_day', false, [$unknown, $timely], 'on_time', 'recorded', 'recorded_by_cutoff'];
        yield 'impossible entry chronology' => [$after, 'eligible', 'working_day', false, [$impossible], 'unknown', 'recorded', 'entry_timestamp_unreliable'];
        yield 'future measurement ignored' => [$before, 'eligible', 'working_day', false, [['odometer_km', $after, null]], 'pending', 'not_recorded', 'awaiting_reading'];
    }

    public function test_future_obligation_date_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EvaluateDailyVehicleCompliance())->evaluate(
            '2026-12-11', CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'),
            'eligible', 'working_day', false, [],
        );
    }

    public function test_invalid_evidence_status_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EvaluateDailyVehicleCompliance())->evaluate(
            '2026-12-10', CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'),
            'unexpected', 'working_day', false, [],
        );
    }
}
