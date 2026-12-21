<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Maintenance\Queries\EvaluateDocumentValidity;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvaluateDocumentValidityTest extends TestCase
{
    private const RULE = [
        'applicability' => 'required',
        'check_interval_months' => 6,
        'check_warning_days' => 14,
        'expiry_warning_days' => 30,
    ];
    private const DOC = ['valid_from' => '2026-07-01', 'expires_on' => '2026-12-31'];

    #[DataProvider('validityCases')]
    public function test_validity_boundaries(?array $document, string $at, string $status, string $reason, ?string $target, ?int $remaining, array $rule = []): void
    {
        $result = (new EvaluateDocumentValidity())->evaluate(array_replace(self::RULE, $rule), $document, null, CarbonImmutable::parse($at, 'UTC'));
        self::assertSame([
            'status' => $status, 'reason_code' => $reason, 'target_date' => $target, 'remaining_days' => $remaining,
        ], $result['validity']);
        self::assertSame('unknown', $result['check']['status']);
    }

    public static function validityCases(): iterable
    {
        yield 'more than 30 days' => [self::DOC, '2026-11-30 00:00:00', 'valid', 'before_expiry_warning', '2026-12-31', 31];
        yield 'exact 30 days' => [self::DOC, '2026-12-01 00:00:00', 'expiring_soon', 'expiry_warning_reached', '2026-12-31', 30];
        yield 'inclusive end last second WIB' => [self::DOC, '2026-12-31 16:59:59', 'expires_today', 'actual_expiry_today', '2026-12-31', 0];
        yield 'next day WIB' => [self::DOC, '2026-12-31 17:00:00', 'expired', 'actual_expiry_reached', '2026-12-31', -1];
        yield 'future start' => [self::DOC, '2026-06-30 16:59:59', 'not_yet_valid', 'actual_start_not_reached', '2026-12-31', 184];
        yield 'actual start' => [self::DOC, '2026-06-30 17:00:00', 'valid', 'before_expiry_warning', '2026-12-31', 183];
        yield 'no approved document' => [null, '2026-12-01 00:00:00', 'missing', 'approved_document_missing', null, null];
        yield 'unknown expiry' => [array_replace(self::DOC, ['expires_on' => null]), '2026-12-01 00:00:00', 'unknown', 'actual_validity_dates_missing_or_invalid', null, null];
        yield 'unknown start' => [array_replace(self::DOC, ['valid_from' => null]), '2026-12-01 00:00:00', 'unknown', 'actual_validity_dates_missing_or_invalid', null, null];
        yield 'invalid date' => [array_replace(self::DOC, ['expires_on' => '2026-02-30']), '2026-12-01 00:00:00', 'unknown', 'actual_validity_dates_missing_or_invalid', null, null];
        yield 'end before start' => [array_replace(self::DOC, ['expires_on' => '2026-06-30']), '2026-12-01 00:00:00', 'unknown', 'actual_validity_dates_missing_or_invalid', null, null];
        $timed = array_replace(self::DOC, ['expires_at_utc' => '2026-12-31 05:00:00', 'expiry_timezone' => 'Asia/Jakarta']);
        yield 'instant one second before' => [$timed, '2026-12-31 04:59:59', 'expires_today', 'actual_expiry_today', '2026-12-31', 0];
        yield 'instant exact boundary' => [$timed, '2026-12-31 05:00:00', 'expired', 'actual_expiry_reached', '2026-12-31', 0];
        yield 'source zone differs from WIB' => [array_replace(self::DOC, ['expires_at_utc' => '2027-01-01 04:00:00', 'expiry_timezone' => 'America/New_York']),
            '2027-01-01 03:59:59', 'expires_today', 'actual_expiry_today', '2027-01-01', 0];
        yield 'invalid zone' => [array_replace($timed, ['expiry_timezone' => 'Invalid/Zone']), '2026-12-01 00:00:00', 'unknown', 'validity_timestamp_invalid', null, null];
        yield 'timestamp source date mismatch' => [array_replace($timed, ['expires_at_utc' => '2026-12-30 05:00:00']), '2026-12-01 00:00:00', 'unknown', 'validity_timestamp_invalid', null, null];
        yield 'timestamp missing zone' => [array_replace($timed, ['expiry_timezone' => null]), '2026-12-01 00:00:00', 'unknown', 'validity_timestamp_invalid', null, null];
        yield 'zone without timestamp' => [array_replace(self::DOC, ['expiry_timezone' => 'Asia/Jakarta']), '2026-12-01 00:00:00', 'unknown', 'validity_timestamp_invalid', null, null];
        yield 'start instant not reached' => [array_replace(self::DOC, ['valid_from_at_utc' => '2026-07-01 04:00:00', 'valid_from_timezone' => 'Asia/Jakarta']),
            '2026-07-01 03:59:59', 'not_yet_valid', 'actual_start_not_reached', '2026-12-31', 183];
        yield 'invalid warning before expiry' => [self::DOC, '2026-12-01 00:00:00', 'unknown', 'expiry_warning_invalid', '2026-12-31', 30, ['expiry_warning_days' => -1]];
        yield 'invalid warning cannot hide expired' => [self::DOC, '2026-12-31 17:00:00', 'expired', 'actual_expiry_reached', '2026-12-31', -1, ['expiry_warning_days' => -1]];
    }

    #[DataProvider('checkCases')]
    public function test_check_boundaries(?array $check, string $at, string $status, string $reason, ?string $target, ?int $remaining, array $rule = []): void
    {
        $result = (new EvaluateDocumentValidity())->evaluate(array_replace(self::RULE, $rule), null, $check, CarbonImmutable::parse($at, 'UTC'));
        self::assertSame([
            'status' => $status, 'reason_code' => $reason, 'target_date' => $target, 'remaining_days' => $remaining,
        ], $result['check']);
        self::assertSame('missing', $result['validity']['status']);
    }

    public static function checkCases(): iterable
    {
        $baseline = ['check_date' => '2026-08-31', 'result' => 'satisfactory'];
        yield 'no check' => [null, '2027-02-01 00:00:00', 'unknown', 'verified_check_missing', null, null];
        yield 'no month overflow and below warning' => [$baseline, '2027-02-13 00:00:00', 'normal', 'before_check_warning', '2027-02-28', 15];
        yield 'warning exact' => [$baseline, '2027-02-14 00:00:00', 'due_soon', 'check_warning_reached', '2027-02-28', 14];
        yield 'due WIB' => [$baseline, '2027-02-27 17:00:00', 'due', 'check_due_today', '2027-02-28', 0];
        yield 'overdue WIB' => [$baseline, '2027-02-28 17:00:00', 'overdue', 'check_due_passed', '2027-02-28', -1];
        yield 'leap year' => [['check_date' => '2027-08-31', 'result' => 'satisfactory'], '2028-02-29 00:00:00', 'due', 'check_due_today', '2028-02-29', 0];
        yield 'issues recorded in completed check' => [array_replace($baseline, ['result' => 'issues_found']), '2027-02-14 00:00:00', 'due_soon', 'check_warning_reached', '2027-02-28', 14];
        yield 'unable to verify' => [array_replace($baseline, ['result' => 'unable_to_verify']), '2027-02-14 00:00:00', 'unknown', 'check_unable_to_verify', null, null];
        yield 'invalid result' => [array_replace($baseline, ['result' => 'pending']), '2027-02-14 00:00:00', 'unknown', 'check_result_invalid', null, null];
        yield 'future baseline' => [$baseline, '2026-08-30 00:00:00', 'unknown', 'check_date_invalid', null, null];
        yield 'invalid baseline date' => [array_replace($baseline, ['check_date' => '2026-02-30']), '2027-02-14 00:00:00', 'unknown', 'check_date_invalid', null, null];
        yield 'zero interval' => [$baseline, '2027-02-14 00:00:00', 'unknown', 'check_interval_invalid', null, null, ['check_interval_months' => 0]];
        yield 'interval string rejected' => [$baseline, '2027-02-14 00:00:00', 'unknown', 'check_interval_invalid', null, null, ['check_interval_months' => '6']];
        yield 'invalid warning' => [$baseline, '2027-02-14 00:00:00', 'unknown', 'check_warning_invalid', '2027-02-28', 14, ['check_warning_days' => 168]];
        yield 'warning cannot mask overdue' => [$baseline, '2027-02-28 17:00:00', 'overdue', 'check_due_passed', '2027-02-28', -1, ['check_warning_days' => 168]];
        yield 'target outside DATE range' => [['check_date' => '9999-01-01', 'result' => 'satisfactory'], '9999-02-01 00:00:00', 'unknown', 'check_target_out_of_range', null, null, ['check_interval_months' => 12]];
    }

    public function test_unknown_and_approved_exception_do_not_assume_validity(): void
    {
        $engine = new EvaluateDocumentValidity();
        $at = CarbonImmutable::parse('2026-12-11 00:00:00', 'UTC');
        foreach ([null, ['applicability' => 'unknown'], ['applicability' => 'invalid']] as $rule) {
            $result = $engine->evaluate($rule, self::DOC, null, $at);
            self::assertSame('unknown', $result['validity']['status']);
            self::assertSame('unknown', $result['check']['status']);
        }
        $result = $engine->evaluate(['applicability' => 'not_required'], self::DOC, null, $at);
        self::assertSame('not_required', $result['validity']['status']);
        self::assertSame('not_required', $result['check']['status']);
    }

    public function test_expired_document_and_normal_check_are_independent(): void
    {
        $engine = new EvaluateDocumentValidity();
        $result = $engine->evaluate(self::RULE, self::DOC,
            ['check_date' => '2026-12-31', 'result' => 'satisfactory'],
            CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'));
        self::assertSame('expired', $result['validity']['status']);
        self::assertSame('2026-12-31', $result['validity']['target_date']);
        self::assertSame('normal', $result['check']['status']);
        self::assertSame('2027-06-30', $result['check']['target_date']);
    }

    public function test_renewal_alone_does_not_reset_check_and_configurable_warning(): void
    {
        $engine = new EvaluateDocumentValidity();
        $rule = array_replace(self::RULE, ['expiry_warning_days' => 7]);
        $at = CarbonImmutable::parse('2026-12-11 00:00:00', 'UTC');
        $result = $engine->evaluate($rule, self::DOC, null, $at);
        self::assertSame('valid', $result['validity']['status']);
        self::assertSame('verified_check_missing', $result['check']['reason_code']);
        $check = ['check_date' => '2026-06-10', 'result' => 'issues_found'];
        $before = $engine->evaluate($rule, self::DOC, $check, $at);
        $after = $engine->evaluate($rule, ['valid_from' => '2026-12-11', 'expires_on' => '2027-12-11'], $check, $at);
        self::assertSame('overdue', $after['check']['status']);
        self::assertSame($before['check'], $after['check']);
        self::assertSame('2027-12-11', $after['validity']['target_date']);
    }
}
