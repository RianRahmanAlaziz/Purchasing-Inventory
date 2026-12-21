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

final class MaintenanceDocumentCheckSchemaTest extends TestCase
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

    public function test_no_implicit_check_and_models_are_guarded(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $this->ruleDecision($rule);
        $doc = $this->document($req);
        $this->decision($doc);
        $this->assertCount(0, $req->checks);
        foreach ([MaintenanceDocumentCheck::class, MaintenanceDocumentCheckDecision::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
            $this->assertDatabaseCount($model->getTable(), 0);
        }
    }

    public function test_check_observations_and_verification_are_independent_of_document_approval(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $this->ruleDecision($rule);
        $doc = $this->document($req);
        $docDecision = $this->decision($doc);
        $check = $this->check($req, $rule, $doc, ['result' => 'satisfactory']);
        $this->assertNull($check->decision);
        $decision = $this->checkDecision($check);
        $this->assertSame($check->id, $decision->check->id);
        $this->assertSame($rule->id, $check->ruleVersion->id);
        $this->assertSame($doc->id, $check->documentVersion->id);
        $this->assertSame($req->id, $check->requirement->id);
        $this->assertSame($req->created_by, $check->checker->id);
        $this->assertSame($decision->decided_by, $decision->verifier->id);
        $this->assertSame('2027-01-15', $check->check_date->toDateString());
        $this->assertSame('2027-06-01', $doc->fresh()->expires_on->toDateString());
        $this->assertSame($docDecision->id, $doc->fresh()->decision->id);
    }

    public function test_check_missing_document_and_result_constraints(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        foreach (['issues_found', 'unable_to_verify'] as $result) {
            $check = $this->check($req, $rule, null, ['result' => $result]);
            $this->assertNull($check->document_version_id);
            $this->assertSame($result, $check->result);
        }
        foreach ([
            ['result' => 'satisfactory'], ['result' => 'pending'],
            ['evidence_reference' => '   '], ['notes' => '   '],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->check($req, $rule, null, $invalid));
        }
        $this->assertCount(2, $req->checks()->get());
    }

    public function test_check_rule_and_document_must_belong_to_same_requirement(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $other = $this->requirement();
        $otherRule = $this->rule($other);
        $otherDoc = $this->document($other);
        $this->assertMysqlError([1452], fn () => $this->check($req, $otherRule));
        $this->assertMysqlError([1452], fn () => $this->check($req, $rule, $otherDoc));
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_check_decision_independent_actor_exact_identity_and_one_final_decision(): void
    {
        $req = $this->requirement();
        $check = $this->check($req, $this->rule($req));
        $other = $this->requirement();
        foreach (['approved', 'rejected'] as $outcome) {
            $this->assertMysqlError([3819, 4025], fn () => $this->checkDecision($check, [
                'decision' => $outcome, 'decided_by' => $check->checked_by,
            ]));
        }
        $this->assertMysqlError([1452], fn () => $this->checkDecision($check, ['checked_by' => $other->created_by]));
        $this->assertMysqlError([1452], fn () => $this->checkDecision($check, ['requirement_id' => $other->id]));
        $this->assertMysqlError([3819, 4025], fn () => $this->checkDecision($check, ['decision' => 'pending']));
        $this->assertMysqlError([3819, 4025], fn () => $this->checkDecision($check, ['reason' => '   ']));
        $decision = $this->checkDecision($check, ['decision' => 'rejected']);
        $this->assertSame('rejected', $check->fresh()->decision->decision);
        $this->assertSame($decision->id, $check->fresh()->decision->id);
        $this->assertMysqlError([1062], fn () => $this->checkDecision($check));
    }

    public function test_history_order_uses_actual_check_date_not_entry_date(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $one = $this->check($req, $rule, null, ['check_date' => '2027-01-14']);
        $two = $this->check($req, $rule, null, ['check_date' => '2027-01-13', 'created_at' => '2027-01-16 01:00:00']);
        $three = $this->check($req, $rule, null, ['check_date' => '2027-01-14']);
        $this->assertSame([$three->id, $one->id, $two->id], $req->checks()->pluck('id')->all());
        $this->assertNull($one->decision);
        $this->assertNull($two->decision);
        $this->assertNull($three->decision);
    }

    public function test_restrictive_foreign_keys_and_immutable_history_and_rollback(): void
    {
        $req = $this->requirement();
        $rule = $this->rule($req);
        $doc = $this->document($req);
        $check = $this->check($req, $rule, $doc);
        $decision = $this->checkDecision($check);
        foreach ([
            ['maintenance_document_requirements', $req->id],
            ['maintenance_document_rule_versions', $rule->id],
            ['maintenance_document_versions', $doc->id],
            ['maintenance_document_checks', $check->id],
            ['users', $decision->decided_by],
        ] as [$table, $id]) {
            $this->assertMysqlError([1451], fn () => DB::table($table)->where('id', $id)->delete());
        }
        foreach ([
            fn () => $check->forceFill(['result' => 'satisfactory'])->save(),
            fn () => $check->delete(),
            fn () => $decision->forceFill(['decision' => 'rejected'])->save(),
            fn () => $decision->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected immutable model guard.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('tidak dapat', $exception->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_12_11_090002_create_maintenance_document_check_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_document_checks'));
        $this->assertTrue(Schema::hasTable('maintenance_document_check_decisions'));
        $this->assertSame('issues_found', $check->fresh()->result);
        $this->assertSame('approved', $decision->fresh()->decision);
    }
}
