<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Maintenance\Queries\EvaluateServiceDue;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvaluateServiceDueTest extends TestCase
{
    #[DataProvider('meterCases')]
    public function test_exact_meter_decision(array $rule, ?array $baseline, array $current, string $trigger, string $status, string $reason, ?string $target, ?string $remaining): void
    {
        $result = (new EvaluateServiceDue())->evaluate($rule, $baseline, $current, CarbonImmutable::parse('2027-01-20 01:00:00', 'UTC'));
        self::assertSame($status, $result['status']);
        self::assertSame($status, $result['triggers'][$trigger]['status']);
        self::assertSame($reason, $result['triggers'][$trigger]['reason_code']);
        self::assertSame($target, $result['triggers'][$trigger]['target']);
        self::assertSame($remaining, $result['triggers'][$trigger]['remaining_meter']);
    }

    public static function meterCases(): iterable
    {
        $km = ['interval_km' => '10000.000', 'warning_km' => '1000.000'];
        $base = ['service_date' => '2026-12-10', 'odometer_km' => '40000.125', 'hourmeter_hours' => '1200.500'];
        foreach ([
            'below warning' => ['49000.124', 'normal', 'below_warning', '1000.001'],
            'warning exact' => ['49000.125', 'due_soon', 'warning_reached', '1000.000'],
            'one thousandth before due' => ['50000.124', 'due_soon', 'warning_reached', '0.001'],
            'exact due' => ['50000.125', 'due', 'target_reached', '0.000'],
            'one thousandth overdue' => ['50000.126', 'overdue', 'target_exceeded', '-0.001'],
            'after actual delayed service threshold' => ['50500.125', 'overdue', 'target_exceeded', '-500.000'],
        ] as $name => [$value, $status, $reason, $remaining]) {
            yield $name => [$km, $base, ['odometer_km' => $value], 'odometer_km', $status, $reason, '50000.125', $remaining];
        }
        yield 'missing baseline' => [$km, null, ['odometer_km' => '0'], 'odometer_km', 'unknown', 'baseline_missing', null, null];
        yield 'missing baseline meter' => [$km, array_replace($base, ['odometer_km' => null]), [], 'odometer_km', 'unknown', 'baseline_meter_missing_or_invalid', null, null];
        yield 'missing current meter' => [$km, $base, [], 'odometer_km', 'unknown', 'current_meter_missing_or_invalid', '50000.125', null];
        yield 'meter reset or reversal' => [$km, $base, ['odometer_km' => '40000.124'], 'odometer_km', 'unknown', 'meter_below_baseline', '50000.125', null];
        yield 'float rejected' => [$km, $base, ['odometer_km' => 49000.125], 'odometer_km', 'unknown', 'current_meter_missing_or_invalid', '50000.125', null];
        yield 'excess precision rejected' => [$km, $base, ['odometer_km' => '50000.1251'], 'odometer_km', 'unknown', 'current_meter_missing_or_invalid', '50000.125', null];
        yield 'future baseline rejected' => [$km, array_replace($base, ['service_date' => '2027-01-21']), [], 'odometer_km', 'unknown', 'baseline_date_invalid', null, null];
        yield 'impossible baseline date rejected' => [$km, array_replace($base, ['service_date' => '2026-02-30']), [], 'odometer_km', 'unknown', 'baseline_date_invalid', null, null];
        yield 'interval above max' => [array_replace($km, ['interval_km' => '10000.001']), $base, [], 'odometer_km', 'unknown', 'interval_invalid', null, null];
        yield 'zero interval' => [array_replace($km, ['interval_km' => '0']), $base, [], 'odometer_km', 'unknown', 'interval_invalid', null, null];
        yield 'invalid warning' => [array_replace($km, ['warning_km' => '10000']), $base, ['odometer_km' => '40000.125'], 'odometer_km', 'unknown', 'warning_invalid', '50000.125', '10000.000'];
        yield 'bad warning does not mask due' => [array_replace($km, ['warning_km' => '10000']), $base, ['odometer_km' => '50000.125'], 'odometer_km', 'due', 'target_reached', '50000.125', '0.000'];
        yield 'no warning' => [array_replace($km, ['warning_km' => null]), $base, ['odometer_km' => '50000.124'], 'odometer_km', 'normal', 'below_warning', '50000.125', '0.001'];
        yield 'zero is explicit valid baseline' => [['interval_km' => '10000'], array_replace($base, ['odometer_km' => '0']), ['odometer_km' => '0'], 'odometer_km', 'normal', 'below_warning', '10000.000', '10000.000'];
        yield 'verified service starts new target' => [$km, array_replace($base, ['odometer_km' => '50500.000']), ['odometer_km' => '50500'], 'odometer_km', 'normal', 'below_warning', '60500.000', '10000.000'];
        yield 'hourmeter exact' => [['interval_hours' => '250.125', 'warning_hours' => '25'], $base, ['hourmeter_hours' => '1450.625'], 'hourmeter_hours', 'due', 'target_reached', '1450.625', '0.000'];
        yield 'hourmeter overdue' => [['interval_hours' => '250.125'], $base, ['hourmeter_hours' => '1450.626'], 'hourmeter_hours', 'overdue', 'target_exceeded', '1450.625', '-0.001'];
        yield 'large exact decimal' => [['interval_hours' => '0.001'], array_replace($base, ['hourmeter_hours' => '999999999999999.997']), ['hourmeter_hours' => '999999999999999.998'], 'hourmeter_hours', 'due', 'target_reached', '999999999999999.998', '0.000'];
        yield 'target overflow' => [['interval_hours' => '0.002'], array_replace($base, ['hourmeter_hours' => '999999999999999.999']), [], 'hourmeter_hours', 'unknown', 'target_out_of_range', null, null];
    }

    #[DataProvider('calendarCases')]
    public function test_calendar_decision(string $baseline, string $asOf, int $months, ?int $warning, string $status, string $reason, ?string $target, string $localDate): void
    {
        $result = (new EvaluateServiceDue())->evaluate(
            ['interval_months' => $months, 'warning_days' => $warning],
            ['service_date' => $baseline], [], CarbonImmutable::parse($asOf, 'UTC'),
        );
        self::assertSame($status, $result['status']);
        self::assertSame($localDate, $result['as_of_date']);
        self::assertSame($reason, $result['triggers']['calendar']['reason_code']);
        self::assertSame($target, $result['triggers']['calendar']['target']);
    }

    public static function calendarCases(): iterable
    {
        yield 'end of month clamped' => ['2026-12-31', '2027-02-01 00:00:00', 2, 14, 'normal', 'below_warning', '2027-02-28', '2027-02-01'];
        yield 'warning day inclusive' => ['2026-12-31', '2027-02-13 17:00:00', 2, 14, 'due_soon', 'warning_reached', '2027-02-28', '2027-02-14'];
        yield 'one second before WIB due' => ['2026-12-31', '2027-02-27 16:59:59', 2, 14, 'due_soon', 'warning_reached', '2027-02-28', '2027-02-27'];
        yield 'due midnight WIB' => ['2026-12-31', '2027-02-27 17:00:00', 2, 14, 'due', 'target_reached', '2027-02-28', '2027-02-28'];
        yield 'due full day even Sunday' => ['2026-12-31', '2027-02-28 16:59:59', 2, 14, 'due', 'target_reached', '2027-02-28', '2027-02-28'];
        yield 'overdue next WIB day' => ['2026-12-31', '2027-02-28 17:00:00', 2, 14, 'overdue', 'target_exceeded', '2027-02-28', '2027-03-01'];
        yield 'leap year clamp' => ['2028-01-31', '2028-02-29 00:00:00', 1, null, 'due', 'target_reached', '2028-02-29', '2028-02-29'];
        yield 'not sixty days' => ['2027-01-31', '2027-03-31 00:00:00', 2, null, 'due', 'target_reached', '2027-03-31', '2027-03-31'];
        yield 'warning too long' => ['2027-01-31', '2027-02-01 00:00:00', 1, 28, 'unknown', 'warning_invalid', '2027-02-28', '2027-02-01'];
        yield 'bad warning cannot mask overdue' => ['2027-01-31', '2027-03-01 00:00:00', 1, 28, 'overdue', 'target_exceeded', '2027-02-28', '2027-03-01'];
        yield 'invalid calendar interval' => ['2027-01-01', '2027-01-02 00:00:00', 0, 0, 'unknown', 'interval_invalid', null, '2027-01-02'];
    }

    #[DataProvider('combinedCases')]
    public function test_combined_uses_or_and_preserves_unknown(?string $hour, string $asOf, string $expected, string $hourStatus, string $calendarStatus): void
    {
        $result = (new EvaluateServiceDue())->evaluate(
            ['interval_hours' => '250', 'warning_hours' => '25', 'interval_months' => 2, 'warning_days' => 14],
            ['service_date' => '2026-12-10', 'hourmeter_hours' => '1200'],
            ['hourmeter_hours' => $hour], CarbonImmutable::parse($asOf, 'UTC'),
        );
        self::assertSame($expected, $result['status']);
        self::assertSame($hourStatus, $result['triggers']['hourmeter_hours']['status']);
        self::assertSame($calendarStatus, $result['triggers']['calendar']['status']);
    }

    public static function combinedCases(): iterable
    {
        yield 'all below' => ['1400', '2027-01-20', 'normal', 'normal', 'normal'];
        yield 'hour warning' => ['1425', '2027-01-20', 'due_soon', 'due_soon', 'normal'];
        yield 'hour due first' => ['1450', '2027-01-20', 'due', 'due', 'normal'];
        yield 'calendar due first' => ['1400', '2027-02-10', 'due', 'normal', 'due'];
        yield 'overdue beats due' => ['1451', '2027-02-10', 'overdue', 'overdue', 'due'];
        yield 'due beats missing evidence' => [null, '2027-02-10', 'due', 'unknown', 'due'];
        yield 'overdue beats missing evidence' => [null, '2027-02-11', 'overdue', 'unknown', 'overdue'];
        yield 'unknown beats normal' => [null, '2027-01-20', 'unknown', 'unknown', 'normal'];
        yield 'unknown beats warning' => [null, '2027-01-27', 'unknown', 'unknown', 'due_soon'];
    }

    public function test_no_trigger_is_unknown_and_warning_alone_is_not_a_trigger(): void
    {
        $evaluate = new EvaluateServiceDue();
        $asOf = CarbonImmutable::parse('2027-01-20', 'UTC');
        $baseline = ['service_date' => '2026-12-10'];
        $empty = $evaluate->evaluate([], $baseline, [], $asOf);
        self::assertSame('unknown', $empty['status']);
        self::assertSame('no_trigger_configured', $empty['reason_code']);
        self::assertSame([], $empty['triggers']);
        $orphan = $evaluate->evaluate(['warning_km' => '1000'], $baseline, [], $asOf);
        self::assertSame('unknown', $orphan['status']);
        self::assertSame('warning_without_trigger', $orphan['triggers']['odometer_km']['reason_code']);
    }

    public function test_vehicle_calendar_and_km_are_independent_and_no_database_is_required(): void
    {
        $evaluate = new EvaluateServiceDue();
        $rule = ['interval_km' => '5000', 'interval_months' => 6];
        $baseline = ['service_date' => '2026-12-10', 'odometer_km' => '40000'];
        $result = $evaluate->evaluate($rule, $baseline, ['odometer_km' => '45001'], CarbonImmutable::parse('2027-01-20', 'UTC'));
        self::assertSame('overdue', $result['status']);
        self::assertSame('45000.000', $result['triggers']['odometer_km']['target']);
        self::assertSame('2027-06-10', $result['triggers']['calendar']['target']);
        self::assertSame('normal', $result['triggers']['calendar']['status']);
        self::assertSame($result, $evaluate->evaluate($rule, $baseline, ['odometer_km' => '45001'], CarbonImmutable::parse('2027-01-20', 'UTC')));
    }
}
