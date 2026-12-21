<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Pure arithmetic. Caller supplies trusted, independently approved effective
 * rule/document/check snapshots; this class does not verify actors or lineage.
 * Dates are actual evidence, never derived from check frequency.
 */
final class EvaluateDocumentValidity
{
    private const TZ = 'Asia/Jakarta';

    public function evaluate(?array $rule, ?array $document, ?array $check, CarbonImmutable $asOf): array
    {
        $today = $asOf->setTimezone(self::TZ)->startOfDay();
        $applicability = $rule['applicability'] ?? null;
        if ($applicability !== 'required') {
            $status = $applicability === 'not_required' ? 'not_required' : 'unknown';
            $reason = $status === 'not_required' ? 'approved_not_required' : 'applicability_unknown';

            return [
                'as_of_date' => $today->toDateString(),
                'validity' => $this->status($status, $reason),
                'check' => $this->status($status, $reason),
            ];
        }

        return [
            'as_of_date' => $today->toDateString(),
            'validity' => $this->validity($document, $rule['expiry_warning_days'] ?? null, $asOf, $today),
            'check' => $this->check($check, $rule, $today),
        ];
    }

    private function validity(?array $document, mixed $warning, CarbonImmutable $asOf, CarbonImmutable $today): array
    {
        if ($document === null) {
            return $this->status('missing', 'approved_document_missing');
        }

        $from = $this->date($document['valid_from'] ?? null);
        $end = $this->date($document['expires_on'] ?? null);
        if ($from === null || $end === null || $from->greaterThan($end)) {
            return $this->status('unknown', 'actual_validity_dates_missing_or_invalid');
        }

        // Dates with exact timestamps are source-local calendar dates; convert
        // to the source zone for consistency, and use UTC instants for comparison.
        $start = $this->boundary($from, $document['valid_from_at_utc'] ?? null, $document['valid_from_timezone'] ?? null);
        $exactEnd = ($document['expires_at_utc'] ?? null) !== null;
        $expiry = $this->boundary($end, $document['expires_at_utc'] ?? null, $document['expiry_timezone'] ?? null);
        if ($start === null || $expiry === null) {
            return $this->status('unknown', 'validity_timestamp_invalid');
        }
        $exclusiveEnd = $exactEnd ? $expiry : $end->addDay();
        if ($start->greaterThanOrEqualTo($exclusiveEnd)) {
            return $this->status('unknown', 'validity_window_invalid');
        }

        // Date-only end is inclusive WIB. Explicit end instant is exclusive:
        // at that instant no continuing coverage is inferred.
        $target = $expiry->setTimezone(self::TZ)->startOfDay();
        $remaining = (int) $today->diffInDays($target, false);
        if ($asOf->greaterThanOrEqualTo($exclusiveEnd)) {
            return $this->status('expired', 'actual_expiry_reached', $target->toDateString(), $remaining);
        }
        if ($asOf->lessThan($start)) {
            return $this->status('not_yet_valid', 'actual_start_not_reached', $target->toDateString(), $remaining);
        }
        if ($remaining === 0) {
            return $this->status('expires_today', 'actual_expiry_today', $target->toDateString(), $remaining);
        }
        if (! $this->validWarning($warning)) {
            return $this->status('unknown', 'expiry_warning_invalid', $target->toDateString(), $remaining);
        }
        $soon = $remaining <= $warning;

        return $this->status($soon ? 'expiring_soon' : 'valid', $soon ? 'expiry_warning_reached' : 'before_expiry_warning',
            $target->toDateString(), $remaining);
    }

    private function check(?array $check, array $rule, CarbonImmutable $today): array
    {
        if ($check === null) {
            return $this->status('unknown', 'verified_check_missing');
        }
        $result = $check['result'] ?? null;
        if ($result === 'unable_to_verify') {
            return $this->status('unknown', 'check_unable_to_verify');
        }
        if (! in_array($result, ['satisfactory', 'issues_found'], true)) {
            return $this->status('unknown', 'check_result_invalid');
        }
        $last = $this->date($check['check_date'] ?? null);
        if ($last === null || $last->greaterThan($today)) {
            return $this->status('unknown', 'check_date_invalid');
        }
        $months = $rule['check_interval_months'] ?? null;
        if (! is_int($months) || $months < 1 || $months > 65535) {
            return $this->status('unknown', 'check_interval_invalid');
        }
        if ($last->year * 12 + $last->month - 1 + $months > 9999 * 12 + 11) {
            return $this->status('unknown', 'check_target_out_of_range');
        }
        $target = $last->addMonthsNoOverflow($months);
        $remaining = (int) $today->diffInDays($target, false);
        if ($remaining <= 0) {
            return $this->status($remaining === 0 ? 'due' : 'overdue', $remaining === 0 ? 'check_due_today' : 'check_due_passed',
                $target->toDateString(), $remaining);
        }
        $warning = $rule['check_warning_days'] ?? null;
        if (! $this->validWarning($warning) || $warning >= 28 * $months) {
            return $this->status('unknown', 'check_warning_invalid', $target->toDateString(), $remaining);
        }
        $soon = $remaining <= $warning;

        return $this->status($soon ? 'due_soon' : 'normal', $soon ? 'check_warning_reached' : 'before_check_warning',
            $target->toDateString(), $remaining);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || (int) $parts[1] < 1000 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, self::TZ);
    }

    private function boundary(CarbonImmutable $date, mixed $instant, mixed $timezone): ?CarbonImmutable
    {
        if ($instant === null && $timezone === null) {
            return $date;
        }
        if (! is_string($instant) || ! is_string($timezone)
            || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})\z/', $instant, $parts) !== 1
            || $this->date($parts[1]) === null || (int) $parts[2] > 23 || (int) $parts[3] > 59 || (int) $parts[4] > 59) {
            return null;
        }
        $utc = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $instant, 'UTC');

        return $utc->setTimezone($timezone)->toDateString() === $date->toDateString() ? $utc : null;
    }

    private function validWarning(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 65535;
    }

    private function status(string $status, string $reason, ?string $target = null, ?int $remaining = null): array
    {
        return ['status' => $status, 'reason_code' => $reason, 'target_date' => $target, 'remaining_days' => $remaining];
    }
}
