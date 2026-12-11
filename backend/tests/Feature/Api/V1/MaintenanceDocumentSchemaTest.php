<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceDocumentSchemaTest extends TestCase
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

    public function test_schema_models_guarded_and_no_implicit_requirements_or_rules(): void
    {
        $profile = $this->profile();
        $this->assertCount(0, $profile->documentRequirements);
        foreach ([MaintenanceDocumentRequirement::class, MaintenanceDocumentRuleVersion::class,
            MaintenanceDocumentRuleDecision::class, MaintenanceDocumentVersion::class,
            MaintenanceDocumentDecision::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
            $this->assertDatabaseCount($model->getTable(), 0);
        }
        $req = $this->requirement($profile);
        $this->assertCount(0, $req->ruleVersions);
        $this->assertCount(0, $req->documentVersions);
    }

    public function test_distinct_stnk_types_and_primary_scope_unique_per_profile(): void
    {
        $profile = $this->profile();
        foreach (MaintenanceDocumentRequirement::TYPES as $type) {
            $req = $this->requirement($profile, $type);
            $rule = $this->rule($req);
            $this->assertSame($type === 'kir' ? 6 : 12, $rule->check_interval_months);
            $this->assertNull($rule->decision);
        }
        $this->assertCount(4, $profile->documentRequirements()->get());
        $this->assertMysqlError([1062], fn () => $this->requirement($profile, 'insurance'));
        $this->assertMysqlError([3819, 4025], fn () => $this->requirement($profile, 'other'));
        $this->assertSame('insurance', $this->requirement($this->profile(), 'insurance')->document_type);
    }

    public function test_rule_proposals_allow_unknown_and_require_evidence_for_exception(): void
    {
        $req = $this->requirement();
        $unknown = $this->rule($req, ['applicability' => 'unknown']);
        $this->assertSame('unknown', $unknown->applicability);
        $this->assertNull($unknown->decision);
        foreach ([
            ['applicability' => 'not_required'],
            ['applicability' => 'not_required', 'evidence_reference' => '   '],
            ['applicability' => 'optional'],
            ['check_interval_months' => 0],
            ['check_interval_months' => 1, 'check_warning_days' => 28],
            ['reason' => '   '],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->rule($req, $invalid));
        }
        $exception = $this->rule($req, ['applicability' => 'not_required', 'evidence_reference' => 'Synthetic authorized evidence.']);
        $decision = $this->ruleDecision($exception);
        $this->assertSame('approved', $exception->fresh()->decision->decision);
        $this->assertSame($exception->id, $decision->ruleVersion->id);
    }

    public function test_rule_decision_independent_actor_and_exact_proposal_identity(): void
    {
        $rule = $this->rule($this->requirement());
        $other = $this->requirement();
        $this->assertMysqlError([3819, 4025], fn () => $this->ruleDecision($rule, ['decided_by' => $rule->proposed_by]));
        $this->assertMysqlError([1452], fn () => $this->ruleDecision($rule, ['requirement_id' => $other->id]));
        $this->assertMysqlError([1452], fn () => $this->ruleDecision($rule, ['effective_from' => '2027-02-01']));
        $this->assertMysqlError([1452], fn () => $this->ruleDecision($rule, ['proposed_by' => $other->created_by]));
        $this->assertMysqlError([3819, 4025], fn () => $this->ruleDecision($rule, ['approved_slot' => null]));
        $this->assertMysqlError([3819, 4025], fn () => $this->ruleDecision($rule, ['decision' => 'rejected']));
        $this->ruleDecision($rule);
        $this->assertMysqlError([1062], fn () => $this->ruleDecision($rule));
    }

    public function test_one_approved_rule_per_effective_date_and_rejected_history_retained(): void
    {
        $req = $this->requirement();
        $first = $this->rule($req);
        $rejected = $this->rule($req);
        $third = $this->rule($req);
        $later = $this->rule($req, ['effective_from' => '2027-02-01', 'check_interval_months' => 3]);
        $this->ruleDecision($first);
        $this->ruleDecision($rejected, ['decision' => 'rejected', 'approved_slot' => null]);
        $this->assertMysqlError([1062], fn () => $this->ruleDecision($third));
        $this->ruleDecision($third, ['decision' => 'rejected', 'approved_slot' => null]);
        $this->ruleDecision($later);
        $this->assertSame([$later->id, $third->id, $rejected->id, $first->id], $req->ruleVersions()->pluck('id')->all());
        $this->assertSame(3, $later->fresh()->check_interval_months);
        $this->assertSame(6, $first->fresh()->check_interval_months);
        $this->assertSame(30, $later->expiry_warning_days);
    }

    public function test_actual_expiry_dates_not_derived_from_periodic_rule(): void
    {
        $req = $this->requirement(null, 'stnk_registration');
        $rule = $this->rule($req);
        $this->ruleDecision($rule);
        $doc = $this->document($req, ['expires_on' => '2031-12-01']);
        $this->assertSame(12, $rule->check_interval_months);
        $this->assertSame('2031-12-01', $doc->expires_on->toDateString());
        $this->assertSame($req->vehicleProfile->asset->company_id, $doc->ownerCompany->id);
        $this->assertNull($doc->decision);
        $this->assertSame('Synthetic holder', $doc->document_holder_name);
        $annual = $this->requirement($req->vehicleProfile, 'stnk_annual');
        $other = $this->document($annual, ['expires_on' => '2027-12-01']);
        $this->assertSame('2027-12-01', $other->expires_on->toDateString());
        $this->assertSame('2031-12-01', $doc->fresh()->expires_on->toDateString());
    }

    public function test_unknown_actual_dates_and_exact_instants_are_distinct(): void
    {
        $req = $this->requirement(null, 'insurance');
        $unknown = $this->document($req, ['issued_on' => null, 'valid_from' => null, 'expires_on' => null,
            'document_holder_name' => null, 'document_number' => null]);
        $this->assertNull($unknown->expires_on);
        $this->assertNull($unknown->valid_from);
        $this->assertNull($unknown->decision);
        $timed = $this->document($req, [
            'valid_from_at_utc' => '2026-12-01 01:00:00', 'valid_from_timezone' => 'Asia/Jakarta',
            'expires_at_utc' => '2027-06-01 05:00:00', 'expiry_timezone' => 'Asia/Jakarta',
        ]);
        $this->assertSame('2027-06-01 05:00:00', $timed->expires_at_utc->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Jakarta', $timed->expiry_timezone);
        $this->assertSame('2027-06-01', $timed->expires_on->toDateString());
    }

    public function test_date_pair_and_text_constraints_fail_closed(): void
    {
        $req = $this->requirement();
        foreach ([
            ['expires_on' => '2026-11-30'],
            ['expiry_timezone' => 'Asia/Jakarta'],
            ['expires_at_utc' => '2027-06-01 05:00:00'],
            ['expires_on' => null, 'expires_at_utc' => '2027-06-01 05:00:00', 'expiry_timezone' => 'Asia/Jakarta'],
            ['valid_from_at_utc' => '2026-12-01 01:00:00'],
            ['valid_from_at_utc' => '2027-06-01 05:00:00', 'valid_from_timezone' => 'Asia/Jakarta',
                'expires_at_utc' => '2027-06-01 05:00:00', 'expiry_timezone' => 'Asia/Jakarta'],
            ['evidence_reference' => '   '],
            ['notes' => '   '],
            ['document_number' => '   '],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->document($req, $invalid));
        }
        $this->assertCount(0, $req->documentVersions()->get());
    }

    public function test_renewal_and_correction_link_to_same_requirement_without_rewriting_history(): void
    {
        $req = $this->requirement();
        $first = $this->document($req);
        $this->decision($first);
        $renewal = $this->document($req, ['change_kind' => 'renewal', 'previous_version_id' => $first->id,
            'valid_from' => '2027-06-02', 'expires_on' => '2027-12-02']);
        $this->decision($renewal);
        $correction = $this->document($req, ['change_kind' => 'correction', 'previous_version_id' => $renewal->id,
            'valid_from' => '2027-06-02', 'expires_on' => '2027-12-01']);
        $this->assertSame($first->id, $renewal->previousVersion->id);
        $this->assertSame($renewal->id, $correction->previousVersion->id);
        $this->assertSame('2027-06-01', $first->fresh()->expires_on->toDateString());
        $this->assertNull($correction->decision);
        $this->assertMysqlError([3819, 4025], fn () => $this->document($req, ['change_kind' => 'renewal']));
        $this->assertMysqlError([3819, 4025], fn () => $this->document($req, ['previous_version_id' => $first->id]));
        $this->assertMysqlError([1452], fn () => $this->document($this->requirement(), ['change_kind' => 'correction', 'previous_version_id' => $first->id]));
    }

    public function test_document_decision_one_final_and_no_self_approval_or_actor_spoofing(): void
    {
        $doc = $this->document($this->requirement());
        $other = $this->requirement();
        foreach (['approved', 'rejected'] as $outcome) {
            $this->assertMysqlError([3819, 4025], fn () => $this->decision($doc, ['decision' => $outcome, 'decided_by' => $doc->submitted_by]));
        }
        $this->assertMysqlError([1452], fn () => $this->decision($doc, ['submitted_by' => $other->created_by]));
        $this->assertMysqlError([1452], fn () => $this->decision($doc, ['requirement_id' => $other->id]));
        $this->assertMysqlError([3819, 4025], fn () => $this->decision($doc, ['decision' => 'pending']));
        $this->assertMysqlError([3819, 4025], fn () => $this->decision($doc, ['reason' => '   ']));
        $rejected = $this->decision($doc, ['decision' => 'rejected']);
        $this->assertSame('rejected', $doc->fresh()->decision->decision);
        $this->assertSame($doc->id, $rejected->documentVersion->id);
        $this->assertMysqlError([1062], fn () => $this->decision($doc));
    }

    public function test_restrictive_foreign_keys_preserve_profiles_owners_actors_and_versions(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $ruleDecision = $this->ruleDecision($rule);
        $doc = $this->document($req);
        $this->decision($doc);
        foreach ([
            ['maintenance_vehicle_profiles', $req->vehicle_profile_id],
            ['maintenance_document_requirements', $req->id],
            ['maintenance_document_rule_versions', $rule->id],
            ['maintenance_document_versions', $doc->id],
            ['companies', $doc->owner_company_id],
            ['users', $ruleDecision->decided_by],
        ] as [$table, $id]) {
            $this->assertMysqlError([1451], fn () => DB::table($table)->where('id', $id)->delete());
        }
    }

    public function test_immutable_models_and_guarded_rollback_preserve_history(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $ruleDecision = $this->ruleDecision($rule);
        $doc = $this->document($req);
        $decision = $this->decision($doc);
        foreach ([
            [$req, 'document_type', 'insurance'],
            [$rule, 'check_interval_months', 2],
            [$ruleDecision, 'reason', 'Changed decision'],
            [$doc, 'expires_on', '2028-01-01'],
            [$decision, 'decision', 'rejected'],
        ] as [$model, $field, $value]) {
            foreach ([fn () => $model->forceFill([$field => $value])->save(), fn () => $model->delete()] as $operation) {
                try {
                    $operation();
                    $this->fail('Expected immutable model guard.');
                } catch (\LogicException $exception) {
                    $this->assertStringContainsString('tidak dapat', $exception->getMessage());
                }
            }
        }
        $migration = require database_path('migrations/2026_12_11_090001_create_maintenance_document_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        foreach ([$req, $rule, $ruleDecision, $doc, $decision] as $model) {
            $this->assertTrue(Schema::hasTable($model->getTable()));
        }
        $this->assertSame('2027-06-01', $doc->fresh()->expires_on->toDateString());
        $this->assertSame('approved', $decision->fresh()->decision);
    }
}
