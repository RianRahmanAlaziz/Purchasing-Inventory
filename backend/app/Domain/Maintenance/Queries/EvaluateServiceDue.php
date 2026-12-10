<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use Carbon\CarbonImmutable;

/**
 * Pure preventive due calculation for one pinned cycle.
 *
 * Caller must supply the pinned rule, verified baseline and latest reliable
 * as-of meter values from the same profile/type. NULL means missing/unreliable.
 * No lookup, authorization, verification, history mutation or notification.
 */
final class EvaluateServiceDue
{
    // DECIMAL(18,3) scaled to thousandths; fits signed 64-bit PHP integer.
    private const MAX_SCALED = 999999999999999999;

    /**
     * Rule: interval_km / interval_hours / warning_km / warning_hours are
     * decimal strings or null; interval_months / warning_days are ints or null.
     * Baseline: service_date (WIB Y-m-d), odometer_km, hourmeter_hours.
     * Current: odometer_km, hourmeter_hours (decimal strings or null).
     *
     * @return array{status:string, reason_code:string, as_of_date:string, triggers:array}
     */
    public function evaluate(array $rule, ?array $baseline, array $current, CarbonImmutable $asOf): array
    {
        $today = $asOf->setTimezone('Asia/Jakarta')->startOfDay();
        $date = $this->localDate($baseline['service_date'] ?? null);
        $baselineIssue = $baseline === null ? 'baseline_missing'
            : ($date === null || $date->greaterThan($today) ? 'baseline_date_invalid' : null);

        $triggers = [];
        foreach ([
            'odometer_km' => ['interval_km', 'warning_km', 10000000],
            'hourmeter_hours' => ['interval_hours', 'warning_hours', self::MAX_SCALED],
        ] as $name => [$intervalKey, $warningKey, $maximum]) {
            $interval = $rule[$intervalKey] ?? null;
            if ($interval !== null) {
                $triggers[$name] = $this->meter(
                    $interval, $rule[$warningKey] ?? null, $baseline[$name] ?? null,
                    $current[$name] ?? null, $maximum, $baselineIssue,
                );
            } elseif (($rule[$warningKey] ?? null) !== null) {
                $triggers[$name] = $this->result('unknown', 'warning_without_trigger');
            }
        }
        if (($rule['interval_months'] ?? null) !== null) {
            $triggers['calendar'] = $this->calendar(
                $rule['interval_months'], $rule['warning_days'] ?? null, $date, $today, $baselineIssue,
            );
        } elseif (($rule['warning_days'] ?? null) !== null) {
            $triggers['calendar'] = $this->result('unknown', 'warning_without_trigger');
        }

        // A proven reached threshold is not masked by missing evidence on
        // another trigger. Below threshold, unknown is safer than normal.
        $statuses = array_column($triggers, 'status');
        [$status, $reason] = match (true) {
            in_array('overdue', $statuses, true) => ['overdue', 'trigger_overdue'],
            in_array('due', $statuses, true) => ['due', 'trigger_due'],
            $triggers === [] => ['unknown', 'no_trigger_configured'],
            in_array('unknown', $statuses, true) => ['unknown', 'trigger_evidence_or_configuration_unknown'],
            in_array('due_soon', $statuses, true) => ['due_soon', 'trigger_due_soon'],
            default => ['normal', 'all_triggers_below_warning'],
        };

        return [
            'status' => $status, 'reason_code' => $reason,
            'as_of_date' => $today->toDateString(), 'triggers' => $triggers,
        ];
    }

    private function meter(mixed $interval, mixed $warning, mixed $baseline, mixed $current, int $maximum, ?string $baselineIssue): array
    {
        $step = $this->scaled($interval);
        if ($step === null || $step === 0 || $step > $maximum) {
            return $this->result('unknown', 'interval_invalid');
        }
        if ($baselineIssue !== null) {
            return $this->result('unknown', $baselineIssue);
        }
        $start = $this->scaled($baseline);
        if ($start === null) {
            return $this->result('unknown', 'baseline_meter_missing_or_invalid');
        }
        $target = $start + $step;
        if ($target > self::MAX_SCALED) {
            return $this->result('unknown', 'target_out_of_range');
        }
        $targetText = $this->decimal($target);
        $value = $this->scaled($current);
        if ($value === null) {
            return $this->result('unknown', 'current_meter_missing_or_invalid', $targetText);
        }
        $currentText = $this->decimal($value);
        if ($value < $start) {
            return $this->result('unknown', 'meter_below_baseline', $targetText, $currentText);
        }
        $remaining = $this->decimal($target - $value);
        // Invalid warning configuration must not hide a proven due/overdue.
        if ($value >= $target) {
            return $this->result($value > $target ? 'overdue' : 'due', $value > $target ? 'target_exceeded' : 'target_reached', $targetText, $currentText, $remaining);
        }
        $lead = $warning === null ? 0 : $this->scaled($warning);
        if ($lead === null || $lead >= $step) {
            return $this->result('unknown', 'warning_invalid', $targetText, $currentText, $remaining);
        }

        return $this->result($value >= $target - $lead ? 'due_soon' : 'normal',
            $value >= $target - $lead ? 'warning_reached' : 'below_warning',
            $targetText, $currentText, $remaining);
    }

    private function calendar(mixed $interval, mixed $warning, ?CarbonImmutable $date, CarbonImmutable $today, ?string $baselineIssue): array
    {
        if (! is_int($interval) || $interval < 1 || $interval > 65535) {
            return $this->result('unknown', 'interval_invalid');
        }
        if ($baselineIssue !== null || $date === null) {
            return $this->result('unknown', $baselineIssue ?? 'baseline_date_invalid');
        }
        // Avoid generating a date outside the persisted DATE range.
        if ($date->year * 12 + $date->month - 1 + $interval > 9999 * 12 + 11) {
            return $this->result('unknown', 'target_out_of_range');
        }
        $target = $date->addMonthsNoOverflow($interval);
        $targetText = $target->toDateString();
        $currentText = $today->toDateString();
        if ($today->greaterThanOrEqualTo($target)) {
            return $this->result($today->greaterThan($target) ? 'overdue' : 'due',
                $today->greaterThan($target) ? 'target_exceeded' : 'target_reached', $targetText, $currentText);
        }
        $lead = $warning ?? 0;
        if (! is_int($lead) || $lead < 0 || $lead > 65535 || $target->subDays($lead)->lessThanOrEqualTo($date)) {
            return $this->result('unknown', 'warning_invalid', $targetText, $currentText);
        }
        $soon = $today->greaterThanOrEqualTo($target->subDays($lead));

        return $this->result($soon ? 'due_soon' : 'normal', $soon ? 'warning_reached' : 'below_warning', $targetText, $currentText);
    }

    private function localDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || (int) $parts[1] < 1000 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Jakarta');
    }

    private function scaled(mixed $value): ?int
    {
        // Never cast float; accept only unsigned, fixed-point DECIMAL strings.
        if (! is_string($value) || preg_match('/\A([0-9]{1,15})(?:\.([0-9]{1,3}))?\z/', $value, $parts) !== 1) {
            return null;
        }

        return (int) ($parts[1].str_pad($parts[2] ?? '', 3, '0'));
    }

    private function decimal(int $value): string
    {
        $absolute = abs($value);

        return ($value < 0 ? '-' : '').intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function result(string $status, string $reason, ?string $target = null, ?string $current = null, ?string $remaining = null): array
    {
        return ['status' => $status, 'reason_code' => $reason, 'target' => $target, 'current' => $current, 'remaining_meter' => $remaining];
    }
}
