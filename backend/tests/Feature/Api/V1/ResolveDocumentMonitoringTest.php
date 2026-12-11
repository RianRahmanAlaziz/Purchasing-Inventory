<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use Carbon\CarbonImmutable;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheckDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ResolveDocumentMonitoringTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function profile(): MaintenanceVehicleProfile
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Document '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'DOC-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Plan';
        $asset->asset_type = 'vehicle';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = true;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = 'odometer_km';
        $profile->created_by = $actor->id;
        $profile->save();

        return $profile;
    }

    private function row(string $class, array $attributes): mixed
    {
        $row = new $class();
        $row->forceFill($attributes)->save();
        return $row->refresh();
    }

    private function requirement(?MaintenanceVehicleProfile $profile = null, string $type = 'kir'): MaintenanceDocumentRequirement
    {
        $profile ??= $this->profile();
        return $this->row(MaintenanceDocumentRequirement::class, [
            'vehicle_profile_id' => $profile->id, 'document_type' => $type,
            'created_by' => $profile->created_by, 'created_at' => '2026-12-11 01:00:00',
        ]);
    }

    private function rule(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentRuleVersion
    {
        return $this->row(MaintenanceDocumentRuleVersion::class, array_replace([
            'requirement_id' => $req->id, 'effective_from' => '2027-01-01', 'applicability' => 'required',
            'check_interval_months' => MaintenanceDocumentRequirement::DEFAULT_CHECK_MONTHS[$req->document_type],
            'check_warning_days' => 14, 'expiry_warning_days' => 30, 'reason' => 'Synthetic rule proposal.',
            'proposed_by' => $req->created_by, 'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function ruleDecision(MaintenanceDocumentRuleVersion $rule, array $changes = []): MaintenanceDocumentRuleDecision
    {
        return $this->row(MaintenanceDocumentRuleDecision::class, array_replace([
            'requirement_id' => $rule->requirement_id, 'rule_version_id' => $rule->id,
            'proposed_by' => $rule->proposed_by, 'effective_from' => $rule->effective_from->toDateString(),
            'decision' => 'approved', 'approved_slot' => 1,
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic independent rule decision.',
        ], $changes));
    }

    private function document(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentVersion
    {
        return $this->row(MaintenanceDocumentVersion::class, array_replace([
            'requirement_id' => $req->id, 'change_kind' => 'initial',
            'owner_company_id' => $req->vehicleProfile->asset->company_id,
            'document_holder_name' => 'Synthetic holder', 'document_number' => 'TEST-001',
            'issued_on' => '2026-12-01', 'valid_from' => '2026-12-01', 'expires_on' => '2027-06-01',
            'evidence_reference' => 'Synthetic reference, not uploaded evidence.',
            'notes' => 'Synthetic document candidate.', 'submitted_by' => $req->created_by,
            'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function decision(MaintenanceDocumentVersion $doc, array $changes = []): MaintenanceDocumentDecision
    {
        return $this->row(MaintenanceDocumentDecision::class, array_replace([
            'requirement_id' => $doc->requirement_id, 'document_version_id' => $doc->id,
            'submitted_by' => $doc->submitted_by, 'decision' => 'approved',
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic document decision.',
        ], $changes));
    }

    private function assertMysqlError(array $codes, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $codes);
        }
    }

    private function check(MaintenanceDocumentRequirement $req, MaintenanceDocumentRuleVersion $rule, ?MaintenanceDocumentVersion $doc = null, array $changes = []): MaintenanceDocumentCheck
    {
        return $this->row(MaintenanceDocumentCheck::class, array_replace([
            'requirement_id' => $req->id, 'rule_version_id' => $rule->id,
            'document_version_id' => $doc?->id, 'check_date' => '2027-01-15',
            'result' => 'issues_found', 'evidence_reference' => 'Synthetic check evidence.',
            'notes' => 'Synthetic observation.', 'checked_by' => $req->created_by,
            'created_at' => '2027-01-15 02:00:00',
        ], $changes));
    }

    private function checkDecision(MaintenanceDocumentCheck $check, array $changes = []): MaintenanceDocumentCheckDecision
    {
        return $this->row(MaintenanceDocumentCheckDecision::class, array_replace([
            'requirement_id' => $check->requirement_id, 'check_id' => $check->id,
            'checked_by' => $check->checked_by, 'decision' => 'approved',
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2027-01-15 03:00:00', 'reason' => 'Synthetic independent review.',
        ], $changes));
    }

    private function resolve(MaintenanceDocumentRequirement $req, string $at = '2027-02-10 09:00:00'): array
    {
        $profile = $req->vehicleProfile()->firstOrFail();
        $asOf = CarbonImmutable::parse($at, 'UTC');
        $resolver = app(ResolveDocumentMonitoring::class);
        $direct = $resolver->resolve($profile, $req->document_type, $asOf);
        $batch = iterator_to_array($resolver->resolveBatch(
            new \Illuminate\Database\Eloquent\Collection([$profile->fresh()]), [$req->document_type], $asOf
        ));
        $this->assertCount(1, $batch);
        $this->assertSame($direct + [
            'asset_code' => $profile->asset->asset_code,
            'asset_name' => $profile->asset->asset_name,
            'asset_type' => $profile->asset->asset_type,
        ], $batch[0]);

        return $direct;
    }

    private function required(?MaintenanceDocumentRequirement $req = null): array
    {
        $req ??= $this->requirement();
        $rule = $this->rule($req);
        $this->ruleDecision($rule);

        return [$req, $rule];
    }

    private function accepted(MaintenanceDocumentRequirement $req, array $changes = [], array $decision = []): MaintenanceDocumentVersion
    {
        $doc = $this->document($req, $changes);
        $this->decision($doc, $decision);

        return $doc;
    }

    private function renewal(MaintenanceDocumentRequirement $req, MaintenanceDocumentVersion $previous, array $changes = [], array $decision = []): MaintenanceDocumentVersion
    {
        return $this->accepted($req, array_replace([
            'change_kind' => 'renewal', 'previous_version_id' => $previous->id,
            'valid_from' => '2027-06-10', 'expires_on' => '2027-12-10',
            'issued_on' => '2027-01-20', 'created_at' => '2027-01-20 01:00:00',
        ], $changes), array_replace(['decided_at' => '2027-01-20 02:00:00'], $decision));
    }

    public function test_missing_requirement_and_unapproved_rule_are_unknown(): void
    {
        $profile = $this->profile();
        $row = app(ResolveDocumentMonitoring::class)->resolve($profile, 'kir', CarbonImmutable::parse('2027-02-10', 'UTC'));
        $this->assertSame('requirement_missing', $row['validity']['reason_code']);
        $this->assertSame('unknown', $row['check']['status']);
        $req = $this->requirement($profile);
        $this->rule($req);
        $row = $this->resolve($req);
        $this->assertSame('effective_rule_missing', $row['validity']['reason_code']);
        $this->assertNull($row['effective_rule_id']);
        $this->assertDatabaseCount('maintenance_document_requirements', 1);
    }

    public function test_future_and_rejected_rules_do_not_replace_effective_approved_rule(): void
    {
        [$req, $rule] = $this->required();
        $future = $this->rule($req, ['effective_from' => '2027-03-01', 'applicability' => 'not_required',
            'evidence_reference' => 'Synthetic exception evidence.']);
        $this->ruleDecision($future);
        $rejected = $this->rule($req, ['effective_from' => '2027-02-01', 'applicability' => 'unknown']);
        $this->ruleDecision($rejected, ['decision' => 'rejected', 'approved_slot' => null]);
        $this->assertSame($rule->id, $this->resolve($req)['effective_rule_id']);
        $row = $this->resolve($req, '2027-03-01 00:00:00');
        $this->assertSame($future->id, $row['effective_rule_id']);
        $this->assertSame('not_required', $row['validity']['status']);
        $this->assertSame('not_required', $row['check']['status']);
    }

    public function test_retroactively_approved_rule_fails_closed(): void
    {
        [$req] = $this->required();
        $rule = $this->rule($req, ['effective_from' => '2027-02-01']);
        $this->ruleDecision($rule, ['decided_at' => '2027-02-01 01:00:00']);
        $row = $this->resolve($req);
        $this->assertSame('rule_history_unreliable', $row['validity']['reason_code']);
        $this->assertSame('unknown', $row['check']['status']);
    }

    public function test_pending_and_rejected_documents_not_counted_valid(): void
    {
        [$req] = $this->required();
        $doc = $this->document($req);
        $row = $this->resolve($req);
        $this->assertSame('missing', $row['validity']['status']);
        $this->assertSame('document_awaiting_verification', $row['validity']['reason_code']);
        $this->decision($doc, ['decision' => 'rejected']);
        $this->assertSame('no_approved_document', $this->resolve($req)['validity']['reason_code']);
        $this->assertNull($this->resolve($req)['document_version_id']);
    }

    public function test_future_renewal_keeps_old_expiry_and_coverage_gap_visible(): void
    {
        [$req] = $this->required();
        $first = $this->accepted($req);
        $renewal = $this->renewal($req, $first);
        $row = $this->resolve($req);
        $this->assertSame($first->id, $row['document_version_id']);
        $this->assertSame($renewal->id, $row['future_document_version_id']);
        $this->assertSame('valid', $row['validity']['status']);
        $row = $this->resolve($req, '2027-06-05 01:00:00');
        $this->assertSame('expired', $row['validity']['status']);
        $this->assertSame('2027-06-01', $row['validity']['target_date']);
        $row = $this->resolve($req, '2027-06-09 17:00:00');
        $this->assertSame($renewal->id, $row['document_version_id']);
        $this->assertSame('valid', $row['validity']['status']);
        $this->assertSame('unknown', $row['check']['status']);
    }

    public function test_future_initial_and_exact_renewal_start(): void
    {
        [$req] = $this->required($this->requirement(null, 'insurance'));
        $first = $this->accepted($req, ['valid_from' => '2027-02-11', 'expires_on' => '2027-06-01',
            'valid_from_at_utc' => '2027-02-11 05:00:00', 'valid_from_timezone' => 'Asia/Jakarta']);
        $row = $this->resolve($req, '2027-02-11 04:59:59');
        $this->assertSame('not_yet_valid', $row['validity']['status']);
        $this->assertSame($first->id, $row['future_document_version_id']);
        $this->assertSame('valid', $this->resolve($req, '2027-02-11 05:00:00')['validity']['status']);
    }

    public function test_approval_after_as_of_is_not_used(): void
    {
        [$req] = $this->required();
        $first = $this->accepted($req);
        $renewal = $this->renewal($req, $first, ['valid_from' => '2027-02-01'],
            ['decided_at' => '2027-02-15 01:00:00']);
        $this->assertSame($first->id, $this->resolve($req)['document_version_id']);
        $this->assertSame($renewal->id, $this->resolve($req, '2027-02-16 01:00:00')['document_version_id']);
    }

    public function test_correction_same_start_replaces_expiry_without_mutating_old_version(): void
    {
        [$req] = $this->required();
        $first = $this->accepted($req);
        $corrected = $this->renewal($req, $first, ['change_kind' => 'correction',
            'valid_from' => '2026-12-01', 'expires_on' => '2027-02-01']);
        $row = $this->resolve($req);
        $this->assertSame($corrected->id, $row['document_version_id']);
        $this->assertSame('expired', $row['validity']['status']);
        $this->assertSame('2027-06-01', $first->fresh()->expires_on->toDateString());
    }

    public function test_forked_approved_lineage_does_not_pick_arbitrary_version(): void
    {
        [$req] = $this->required();
        $first = $this->accepted($req);
        $this->renewal($req, $first);
        $this->renewal($req, $first, ['valid_from' => '2027-07-01', 'expires_on' => '2028-01-01']);
        $row = $this->resolve($req);
        $this->assertSame('unknown', $row['validity']['status']);
        $this->assertSame('document_lineage_unreliable', $row['validity']['reason_code']);
    }

    public function test_incomplete_newer_approved_version_and_changed_start_correction_require_reconciliation(): void
    {
        [$req] = $this->required();
        $first = $this->accepted($req);
        $this->renewal($req, $first, ['expires_on' => null]);
        $this->assertSame('actual_validity_dates_missing_or_invalid', $this->resolve($req)['validity']['reason_code']);
        [$other] = $this->required();
        $first = $this->accepted($other);
        $this->renewal($other, $first, ['change_kind' => 'correction', 'valid_from' => '2026-12-02']);
        $this->assertSame('document_effective_order_unreliable', $this->resolve($other)['validity']['reason_code']);
    }

    public function test_owner_mismatch_does_not_imply_valid_document(): void
    {
        [$req] = $this->required();
        $company = Company::query()->create(['name' => 'PT Other '.Str::random(12)]);
        $this->accepted($req, ['owner_company_id' => $company->id]);
        $this->assertSame('document_owner_reconciliation_required', $this->resolve($req)['validity']['reason_code']);
    }

    public function test_verified_check_pins_rule_and_extension_cannot_hide_overdue(): void
    {
        [$req, $rule] = $this->required();
        $doc = $this->accepted($req);
        $check = $this->check($req, $rule, $doc);
        $this->checkDecision($check);
        $later = $this->rule($req, ['effective_from' => '2027-07-01', 'check_interval_months' => 12]);
        $this->ruleDecision($later);
        $row = $this->resolve($req, '2027-08-01 01:00:00');
        $this->assertSame($later->id, $row['effective_rule_id']);
        $this->assertSame($rule->id, $row['check_rule_id']);
        $this->assertSame($check->id, $row['check_id']);
        $this->assertSame('2027-07-15', $row['check']['target_date']);
        $this->assertSame('overdue', $row['check']['status']);
        $this->assertSame('expired', $row['validity']['status']);
        $next = $this->check($req, $later, $doc, ['check_date' => '2027-08-01', 'created_at' => '2027-08-01 01:00:00']);
        $this->checkDecision($next, ['decided_at' => '2027-08-01 02:00:00']);
        $row = $this->resolve($req, '2027-08-02 01:00:00');
        $this->assertSame($later->id, $row['check_rule_id']);
        $this->assertSame('2028-08-01', $row['check']['target_date']);
        $this->assertSame('normal', $row['check']['status']);
        $this->assertSame('expired', $row['validity']['status']);
    }

    public function test_pending_rejected_and_incomplete_checks_are_distinguished(): void
    {
        [$req, $rule] = $this->required();
        $check = $this->check($req, $rule);
        $this->checkDecision($check);
        $pending = $this->check($req, $rule, null, ['check_date' => '2027-02-01', 'created_at' => '2027-02-01 01:00:00']);
        $this->assertSame($check->id, $this->resolve($req)['check_id']);
        $this->checkDecision($pending, ['decision' => 'rejected', 'decided_at' => '2027-02-01 02:00:00']);
        $this->assertSame($check->id, $this->resolve($req)['check_id']);
        $incomplete = $this->check($req, $rule, null, ['check_date' => '2027-02-02', 'created_at' => '2027-02-02 01:00:00', 'result' => 'unable_to_verify']);
        $this->checkDecision($incomplete, ['decided_at' => '2027-02-02 02:00:00']);
        $row = $this->resolve($req);
        $this->assertSame($incomplete->id, $row['check_id']);
        $this->assertSame('check_unable_to_verify', $row['check']['reason_code']);
    }

    public function test_same_day_conflicting_checks_fail_closed(): void
    {
        [$req, $rule] = $this->required();
        $this->checkDecision($this->check($req, $rule));
        $this->checkDecision($this->check($req, $rule, null, ['result' => 'unable_to_verify']));
        $this->assertSame('conflicting_same_day_checks', $this->resolve($req)['check']['reason_code']);
    }

    public function test_check_with_wrong_effective_rule_or_unapproved_document_is_unknown(): void
    {
        [$req, $rule] = $this->required();
        $wrong = $this->rule($req, ['effective_from' => '2027-03-01']);
        $this->ruleDecision($wrong);
        $this->checkDecision($this->check($req, $wrong));
        $this->assertSame('check_history_unreliable', $this->resolve($req)['check']['reason_code']);
        [$other, $otherRule] = $this->required();
        $doc = $this->document($other);
        $this->checkDecision($this->check($other, $otherRule, $doc, ['result' => 'satisfactory']));
        $this->assertSame('check_document_evidence_unreliable', $this->resolve($other)['check']['reason_code']);
    }

    public function test_reinstatement_after_exemption_requires_new_check_baseline(): void
    {
        [$req, $rule] = $this->required();
        $this->checkDecision($this->check($req, $rule));
        $exception = $this->rule($req, ['effective_from' => '2027-03-01', 'applicability' => 'not_required',
            'evidence_reference' => 'Synthetic exemption.']);
        $this->ruleDecision($exception);
        $reinstated = $this->rule($req, ['effective_from' => '2027-04-01']);
        $this->ruleDecision($reinstated);
        $row = $this->resolve($req, '2027-04-02 01:00:00');
        $this->assertSame('required', $row['applicability']);
        $this->assertSame('check_baseline_before_applicability_change', $row['check']['reason_code']);
    }

    public function test_monitoring_is_read_only_and_does_not_expose_evidence_text(): void
    {
        [$req, $rule] = $this->required();
        $doc = $this->accepted($req);
        $this->checkDecision($this->check($req, $rule, $doc));
        $row = $this->resolve($req);
        $this->assertArrayNotHasKey('evidence_reference', $row);
        $this->assertArrayNotHasKey('document_number', $row);
        $this->assertSame('normal', $row['check']['status']);
        $this->assertDatabaseCount('maintenance_document_versions', 1);
        $this->assertDatabaseCount('maintenance_document_decisions', 1);
        $this->assertDatabaseCount('maintenance_document_checks', 1);
        $this->assertDatabaseCount('maintenance_document_check_decisions', 1);
    }

    public function test_batch_does_not_hide_impossible_approved_creation_chronology(): void
    {
        [$req] = $this->required();
        $this->accepted($req, ['created_at' => '2027-02-11 01:00:00'],
            ['decided_at' => '2027-02-10 08:00:00']);
        $this->assertSame('document_lineage_unreliable', $this->resolve($req)['validity']['reason_code']);
    }

    public function test_batch_pending_existence_uses_decision_as_of_not_current_status(): void
    {
        [$req] = $this->required();
        $doc = $this->document($req);
        $this->decision($doc, ['decision' => 'rejected', 'decided_at' => '2027-02-11 01:00:00']);
        $this->assertSame('document_awaiting_verification', $this->resolve($req)['validity']['reason_code']);
        $this->assertSame('no_approved_document', $this->resolve($req, '2027-02-11 01:00:00')['validity']['reason_code']);
        $other = $this->document($req, ['created_at' => '2027-02-12 01:00:00']);
        $this->assertSame('no_approved_document', $this->resolve($req, '2027-02-11 01:00:00')['validity']['reason_code']);
        $this->assertSame('document_awaiting_verification', $this->resolve($req, '2027-02-12 01:00:00')['validity']['reason_code']);
    }
}
