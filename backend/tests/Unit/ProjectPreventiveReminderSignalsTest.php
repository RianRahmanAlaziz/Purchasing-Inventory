<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Maintenance\Queries\EvaluateDocumentValidity;
use App\Domain\Maintenance\Queries\EvaluateServiceDue;
use App\Domain\Maintenance\Queries\ProjectPreventiveReminderSignals;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectPreventiveReminderSignalsTest extends TestCase
{
    private function projector(): ProjectPreventiveReminderSignals
    {
        return new ProjectPreventiveReminderSignals();
    }

    private function scope(): array
    {
        return ['asset_active' => true, 'asset_id' => 3, 'vehicle_profile_id' => 4, 'owner_company_id' => 5];
    }

    private function service(?string $reading = '9500.000', string $at = '2027-02-10 09:00:00', array $rule = []): array
    {
        $result = (new EvaluateServiceDue())->evaluate(array_replace([
            'interval_km' => '10000.000', 'warning_km' => '1000.000',
        ], $rule), ['service_date' => '2027-01-01', 'odometer_km' => '0.000'], ['odometer_km' => $reading],
            CarbonImmutable::parse($at, 'UTC'));

        return $this->scope() + [
            'plan_id' => 11, 'cycle_id' => 21, 'pinned_version_id' => 31, 'baseline_service_id' => 41,
        ] + $result;
    }

    private function documents(string $at = '2027-02-10 09:00:00', array $doc = [], array $check = [], array $rule = []): array
    {
        $configuration = array_replace([
            'applicability' => 'required', 'check_interval_months' => 6,
            'check_warning_days' => 14, 'expiry_warning_days' => 30,
        ], $rule);
        $observation = array_replace(['check_date' => '2026-08-10', 'result' => 'issues_found'], $check);
        $result = (new EvaluateDocumentValidity())->evaluate(
            $configuration,
            array_replace(['valid_from' => '2026-01-01', 'expires_on' => '2027-02-10'], $doc),
            $observation, CarbonImmutable::parse($at, 'UTC')
        );

        return $this->scope() + [
            'document_type' => 'kir', 'requirement_id' => 11, 'effective_rule_id' => 31,
            'document_version_id' => 21, 'check_id' => 21, 'check_rule_id' => 32,
            'check_result' => $observation['result'], 'applicability' => $configuration['applicability'],
        ] + $result;
    }

    #[DataProvider('serviceStages')]
    public function test_service_signal_preserves_calculated_stage(?string $reading, ?string $stage): void
    {
        $signal = $this->projector()->service($this->service($reading));
        if ($stage === null) {
            self::assertNull($signal);

            return;
        }
        self::assertSame('service', $signal['kind']);
        self::assertSame($stage, $signal['stage']);
        self::assertSame(11, $signal['subject_id']);
        self::assertSame(21, $signal['baseline_id']);
        self::assertSame(['odometer_km' => ['target' => '10000.000', 'current' => $reading]], $signal['details']['triggers']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $signal['signal_key']);
    }

    public static function serviceStages(): array
    {
        return [
            'below warning' => ['8999.999', null],
            'warning boundary' => ['9000.000', 'due_soon'],
            'exact target' => ['10000.000', 'due'],
            'above target' => ['10000.001', 'overdue'],
            'missing current' => [null, null],
        ];
    }

    public function test_proven_calendar_overdue_survives_unknown_meter_but_warning_does_not(): void
    {
        $rule = ['interval_months' => 1, 'warning_days' => 14];
        $warning = $this->service(null, '2027-01-25 09:00:00', $rule);
        self::assertSame('unknown', $warning['status']);
        self::assertNull($this->projector()->service($warning));
        $overdue = $this->service(null, '2027-02-02 09:00:00', $rule);
        $signal = $this->projector()->service($overdue);
        self::assertSame('overdue', $signal['stage']);
        self::assertSame(['calendar' => ['target' => '2027-02-01', 'current' => '2027-02-02']], $signal['details']['triggers']);
    }

    public function test_multiple_proven_triggers_produce_one_signal(): void
    {
        $row = $this->service('11000.000', '2027-02-02 09:00:00', ['interval_months' => 1, 'warning_days' => 14]);
        $signal = $this->projector()->service($row);
        self::assertSame('overdue', $signal['stage']);
        self::assertSame(['odometer_km', 'calendar'], array_keys($signal['details']['triggers']));
    }

    public function test_key_is_stable_across_scans_and_meter_changes_but_not_stage_cycle_or_owner(): void
    {
        $p = $this->projector();
        $row = $this->service();
        $first = $p->service($row);
        $second = $p->service($this->service('9800.000', '2027-02-11 09:00:00'));
        self::assertSame($first['signal_key'], $second['signal_key']);
        self::assertNotSame($first['details'], $second['details']);
        self::assertNotSame($first['signal_key'], $p->service($this->service('10000.000'))['signal_key']);
        foreach (['cycle_id', 'plan_id', 'owner_company_id', 'asset_id', 'vehicle_profile_id'] as $key) {
            self::assertNotSame($first['signal_key'], $p->service(array_replace($row, [$key => 99]))['signal_key']);
        }
    }

    #[DataProvider('blockedService')]
    public function test_service_requires_active_asset_and_proven_cycle(array $changes): void
    {
        self::assertNull($this->projector()->service(array_replace($this->service(), $changes)));
    }

    public static function blockedService(): array
    {
        return [
            'inactive' => [['asset_active' => false]],
            'missing owner' => [['owner_company_id' => null]],
            'missing cycle' => [['cycle_id' => null]],
            'missing pinned rule' => [['pinned_version_id' => null]],
            'missing baseline' => [['baseline_service_id' => null]],
            'missing proof' => [['triggers' => []]],
            'unknown aggregate' => [['status' => 'unknown']],
            'invalid day' => [['as_of_date' => '2027-02-30']],
            'invalid target' => [['triggers' => ['odometer_km' => ['status' => 'due_soon', 'target' => 'nan', 'current' => '9500.000']]]],
        ];
    }

    public function test_document_expiry_and_check_are_independent_even_with_same_numeric_ids(): void
    {
        $signals = $this->projector()->documents($this->documents());
        self::assertCount(2, $signals);
        self::assertSame(['document_expiry', 'document_check'], array_column($signals, 'kind'));
        self::assertSame(['expires_today', 'due'], array_column($signals, 'stage'));
        self::assertNotSame($signals[0]['signal_key'], $signals[1]['signal_key']);
        self::assertSame('2027-02-10', $signals[0]['details']['target_date']);
        self::assertSame('issues_found', $signals[1]['details']['check_result']);
    }

    public function test_warning_due_and_expired_transitions_follow_evaluator(): void
    {
        $p = $this->projector();
        $warning = $p->documents($this->documents('2027-02-01 01:00:00'));
        $due = $p->documents($this->documents('2027-02-10 16:59:59'));
        $overdue = $p->documents($this->documents('2027-02-10 17:00:00'));
        self::assertSame(['expiring_soon', 'due_soon'], array_column($warning, 'stage'));
        self::assertSame(['expires_today', 'due'], array_column($due, 'stage'));
        self::assertSame(['expired', 'overdue'], array_column($overdue, 'stage'));
        self::assertCount(6, array_unique(array_merge(array_column($warning, 'signal_key'),
            array_column($due, 'signal_key'), array_column($overdue, 'signal_key'))));
    }

    public function test_exact_expiry_instant_does_not_wait_for_midnight(): void
    {
        $doc = ['expires_at_utc' => '2027-02-10 09:00:00', 'expiry_timezone' => 'Asia/Jakarta'];
        $p = $this->projector();
        self::assertSame('expires_today', $p->documents($this->documents('2027-02-10 08:59:59', $doc))[0]['stage']);
        self::assertSame('expired', $p->documents($this->documents('2027-02-10 09:00:00', $doc))[0]['stage']);
    }

    public function test_unknown_check_does_not_hide_expiry_and_missing_document_does_not_hide_check(): void
    {
        $p = $this->projector();
        $signals = $p->documents($this->documents(check: ['result' => 'unable_to_verify']));
        self::assertSame(['document_expiry'], array_column($signals, 'kind'));
        $row = array_replace($this->documents(), [
            'document_version_id' => null, 'validity' => ['status' => 'missing', 'target_date' => null],
        ]);
        self::assertSame(['document_check'], array_column($p->documents($row), 'kind'));
    }

    public function test_inactive_unknown_or_exempt_requirements_produce_no_signals(): void
    {
        $p = $this->projector();
        foreach ([
            ['asset_active' => false], ['applicability' => 'unknown'], ['applicability' => 'not_required'],
            ['requirement_id' => null], ['effective_rule_id' => null], ['document_type' => 'other'],
        ] as $changes) {
            self::assertSame([], $p->documents(array_replace($this->documents(), $changes)));
        }
    }

    public function test_known_stage_requires_matching_baseline_and_target(): void
    {
        $p = $this->projector();
        $row = $this->documents();
        self::assertSame(['document_check'], array_column($p->documents(array_replace($row, ['document_version_id' => null])), 'kind'));
        self::assertSame(['document_expiry'], array_column($p->documents(array_replace($row, ['check_rule_id' => null])), 'kind'));
        self::assertSame(['document_expiry'], array_column($p->documents(array_replace($row, ['check_result' => 'unable_to_verify'])), 'kind'));
        self::assertSame([], $p->documents(array_replace($row, [
            'validity' => ['status' => 'expired', 'target_date' => null],
            'check' => ['status' => 'overdue', 'target_date' => 'invalid'],
        ])));
    }

    public function test_new_accepted_document_changes_only_expiry_key_and_new_check_changes_only_check_key(): void
    {
        $p = $this->projector();
        $row = $this->documents('2027-02-11 09:00:00');
        $first = $p->documents($row);
        $renewal = $p->documents(array_replace($row, ['document_version_id' => 22]));
        $check = $p->documents(array_replace($row, ['check_id' => 23]));
        self::assertNotSame($first[0]['signal_key'], $renewal[0]['signal_key']);
        self::assertSame($first[1]['signal_key'], $renewal[1]['signal_key']);
        self::assertSame($first[0]['signal_key'], $check[0]['signal_key']);
        self::assertNotSame($first[1]['signal_key'], $check[1]['signal_key']);
        $later = $p->documents($this->documents('2027-02-12 09:00:00'));
        self::assertSame(array_column($first, 'signal_key'), array_column($later, 'signal_key'));
    }

    public function test_projection_does_not_copy_sensitive_or_transport_fields(): void
    {
        $row = $this->documents() + [
            'document_number' => 'PRIVATE-NUMBER', 'evidence_reference' => 'PRIVATE-REFERENCE',
            'storage_key' => 'PRIVATE-STORAGE', 'recipient_user_id' => 99, 'channel' => 'email',
        ];
        $signals = $this->projector()->documents($row);
        $json = json_encode($signals, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PRIVATE-', $json);
        self::assertStringNotContainsString('recipient_user_id', $json);
        self::assertStringNotContainsString('channel', $json);
        self::assertSame(['signal_key', 'kind', 'stage', 'owner_company_id', 'asset_id', 'vehicle_profile_id',
            'subject_id', 'baseline_id', 'as_of_date', 'details'], array_keys($signals[0]));
    }
}
