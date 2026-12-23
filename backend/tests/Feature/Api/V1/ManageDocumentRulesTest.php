<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\ManageDocumentRules;
use App\Domain\Maintenance\Exceptions\DocumentWorkflowConflict;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use App\Domain\Maintenance\Queries\ResolveDocumentMonitoring;
use Carbon\CarbonImmutable;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ManageDocumentRulesTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCESS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.documents.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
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

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions = ['maintenance.documents.rules.propose', 'maintenance.documents.rules.decide'], bool $role = true, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        if ($role) {
            $user->assignRole(Role::findOrCreate('doc_rule_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        }
        $user->givePermissionTo(array_merge(self::ACCESS, $permissions));

        return $user;
    }

    private function data(array $changes = []): array
    {
        return array_replace([
            'effective_from' => '2027-03-01', 'applicability' => 'required',
            'check_interval_months' => 6, 'check_warning_days' => 14, 'expiry_warning_days' => 30,
            'reason' => 'Synthetic rule proposal.', 'idempotency_key' => (string) Str::uuid(),
        ], $changes);
    }

    private function propose(MaintenanceVehicleProfile $profile, User $actor, ?array $data = null, string $type = 'kir'): array
    {
        return app(ManageDocumentRules::class)->propose($profile->id, $type, $data ?? $this->data(), $actor);
    }

    private function decide(MaintenanceDocumentRuleVersion $rule, User $actor, bool $approve = true, string $reason = 'Synthetic independent decision.'): array
    {
        return app(ManageDocumentRules::class)->decide($rule->id, $approve, ['reason' => $reason], $actor);
    }

    private function monitor(MaintenanceVehicleProfile $profile, string $at, string $type = 'kir'): array
    {
        return app(ResolveDocumentMonitoring::class)->resolve($profile->fresh(), $type, CarbonImmutable::parse($at, 'UTC'));
    }

    private function conflict(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected workflow conflict.');
        } catch (DocumentWorkflowConflict $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function forbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function invalid(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    public function test_permissions_registered_without_automatic_role_grants(): void
    {
        foreach (['maintenance.documents.rules.propose', 'maintenance.documents.rules.decide'] as $name) {
            $this->assertTrue(Permission::query()->where('name', $name)->where('guard_name', 'web')->exists());
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090006_register_maintenance_document_rule_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_initial_proposal_creates_requirement_atomically_but_is_not_effective(): void
    {
        $profile = $this->profile();
        $actor = $this->actor(['maintenance.documents.rules.propose']);
        $result = $this->propose($profile, $actor);
        $row = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame($profile->id, $row->requirement->vehicle_profile_id);
        $this->assertSame($actor->id, $row->requirement->created_by);
        $this->assertSame($actor->id, $row->proposed_by);
        $this->assertNull($row->decision);
        $this->assertArrayNotHasKey('idempotency_key', $row->toArray());
        $this->assertArrayNotHasKey('fingerprint', $row->toArray());
        $this->assertSame('unknown', $this->monitor($profile, '2027-03-02 00:00:00')['applicability']);
        $this->assertDatabaseCount('maintenance_document_versions', 0);
        $this->assertDatabaseCount('maintenance_document_checks', 0);
    }

    public function test_proposal_replay_normalizes_payload_and_survives_effective_date(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $data = $this->data();
        $first = $this->propose($profile, $maker, $data)['row'];
        $this->decide($first, $this->actor());
        $this->travelTo(CarbonImmutable::parse('2027-03-02 01:00:00', 'UTC'));
        $again = $this->propose($profile, $maker, array_replace($data, [
            'idempotency_key' => strtoupper($data['idempotency_key']), 'check_interval_months' => '6',
            'reason' => '  '.$data['reason'].'  ', 'evidence_reference' => null,
        ]));
        $this->assertTrue($again['replayed']);
        $this->assertSame($first->id, $again['row']->id);
        $this->assertCount(1, $profile->documentRequirements()->get());
        $this->assertCount(1, $first->requirement->ruleVersions()->get());
    }

    public function test_global_key_cannot_be_reused_across_profile_type_actor_or_payload(): void
    {
        $profile = $this->profile();
        $other = $this->profile();
        $maker = $this->actor();
        $data = $this->data();
        $this->propose($profile, $maker, $data);
        $this->conflict(fn () => $this->propose($profile, $maker, array_replace($data, ['check_interval_months' => 7])));
        $this->conflict(fn () => $this->propose($profile, $this->actor(), $data));
        $this->conflict(fn () => $this->propose($profile, $maker, $data, 'insurance'));
        $this->conflict(fn () => $this->propose($other, $maker, $data));
        $this->assertCount(1, $profile->documentRequirements()->get());
        $this->assertCount(0, $other->documentRequirements()->get());
    }

    public function test_permission_separation_and_account_eligibility(): void
    {
        $profile = $this->profile();
        $maker = $this->actor(['maintenance.documents.rules.propose']);
        $reviewer = $this->actor(['maintenance.documents.rules.decide']);
        $this->forbidden(fn () => $this->propose($profile, $reviewer));
        $this->forbidden(fn () => $this->propose($profile, $this->actor(role: false)));
        $this->forbidden(fn () => $this->propose($profile, $this->actor(active: false)));
        $rule = $this->propose($profile, $maker)['row'];
        $this->forbidden(fn () => $this->decide($rule, $maker));
        $reviewer->revokePermissionTo('maintenance.vehicles.manage-all-companies');
        $this->forbidden(fn () => $this->decide($rule, $reviewer->fresh()));
        $this->assertNull($rule->fresh()->decision);
    }

    public function test_fresh_actor_is_reauthorized_on_replay(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $data = $this->data();
        $this->propose($profile, $maker, $data);
        $stale = $maker->fresh();
        DB::table('users')->where('id', $maker->id)->update(['is_active' => false]);
        $this->forbidden(fn () => $this->propose($profile, $stale, $data));
    }

    public function test_self_approval_and_self_rejection_forbidden_even_with_both_permissions(): void
    {
        $maker = $this->actor();
        $rule = $this->propose($this->profile(), $maker)['row'];
        $this->forbidden(fn () => $this->decide($rule, $maker));
        $this->forbidden(fn () => $this->decide($rule, $maker, false));
        $this->assertNull($rule->fresh()->decision);
    }

    public function test_approved_rule_effective_only_at_wib_boundary_and_decision_replay(): void
    {
        $profile = $this->profile();
        $rule = $this->propose($profile, $this->actor())['row'];
        $reviewer = $this->actor(['maintenance.documents.rules.decide']);
        $decision = $this->decide($rule, $reviewer);
        $this->assertFalse($decision['replayed']);
        $this->assertSame('approved', $decision['row']->decision);
        $this->assertSame(1, $decision['row']->approved_slot);
        $this->assertSame('unknown', $this->monitor($profile, '2027-02-28 16:59:59')['applicability']);
        $row = $this->monitor($profile, '2027-02-28 17:00:00');
        $this->assertSame('required', $row['applicability']);
        $this->assertSame($rule->id, $row['effective_rule_id']);
        $this->assertSame('missing', $row['validity']['status']);
        $replay = $this->decide($rule, $reviewer, true, '  Synthetic independent decision.  ');
        $this->assertTrue($replay['replayed']);
        $this->assertSame($decision['row']->id, $replay['row']->id);
        $this->conflict(fn () => $this->decide($rule, $reviewer, false));
        $this->conflict(fn () => $this->decide($rule, $this->actor()));
        $this->conflict(fn () => $this->decide($rule, $reviewer, true, 'Different independent decision.'));
    }

    public function test_exemption_requires_evidence_and_independent_effective_approval(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $data = $this->data(['applicability' => 'not_required']);
        $this->invalid(fn () => $this->propose($profile, $maker, $data), 'evidence_reference');
        $this->assertCount(0, $profile->documentRequirements()->get());
        $rule = $this->propose($profile, $maker, array_replace($data, ['evidence_reference' => '  Synthetic exemption proof.  ']))['row'];
        $this->assertSame('Synthetic exemption proof.', $rule->evidence_reference);
        $this->assertSame('unknown', $this->monitor($profile, '2027-03-02 00:00:00')['applicability']);
        $this->decide($rule, $this->actor());
        $result = $this->monitor($profile, '2027-03-02 00:00:00');
        $this->assertSame('not_required', $result['validity']['status']);
        $this->assertSame('not_required', $result['check']['status']);
    }

    public function test_strict_input_and_future_date_leave_no_requirement_on_failure(): void
    {
        $profile = $this->profile();
        $actor = $this->actor();
        foreach ([
            ['created_by' => 123], ['check_interval_months' => 0], ['check_warning_days' => 168],
            ['expiry_warning_days' => -1], ['applicability' => 'optional'], ['reason' => '   '],
            ['idempotency_key' => 'bad'], ['effective_from' => '2027-02-30'],
        ] as $change) {
            $this->invalid(fn () => $this->propose($profile, $actor, $this->data($change)), array_key_first($change));
        }
        $this->invalid(fn () => $this->propose($profile, $actor, type: 'other'), 'document_type');
        $this->conflict(fn () => $this->propose($profile, $actor, $this->data(['effective_from' => '2027-02-10'])));
        $this->assertCount(0, $profile->documentRequirements()->get());
    }

    public function test_competing_proposals_same_date_only_one_approval_and_rejection_allowed(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $reviewer = $this->actor();
        $one = $this->propose($profile, $maker)['row'];
        $two = $this->propose($profile, $maker)['row'];
        $this->decide($one, $reviewer);
        $this->conflict(fn () => $this->decide($two, $reviewer));
        $rejected = $this->decide($two, $reviewer, false);
        $this->assertSame('rejected', $rejected['row']->decision);
        $this->assertNull($rejected['row']->approved_slot);
        $this->assertTrue($this->decide($two, $reviewer, false)['replayed']);
        $this->assertSame($one->id, $this->monitor($profile, '2027-03-02 00:00:00')['effective_rule_id']);
        $this->assertCount(2, $one->requirement->ruleVersions()->get());
    }

    public function test_future_approved_rule_prevents_insertion_behind_accepted_history(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $reviewer = $this->actor();
        $old = $this->propose($profile, $maker)['row'];
        $future = $this->propose($profile, $maker, $this->data(['effective_from' => '2027-04-01']))['row'];
        $this->decide($future, $reviewer);
        $this->conflict(fn () => $this->decide($old, $reviewer));
        $this->conflict(fn () => $this->propose($profile, $maker, $this->data(['effective_from' => '2027-03-15'])));
        $next = $this->propose($profile, $maker, $this->data(['effective_from' => '2027-05-01', 'check_interval_months' => 12]))['row'];
        $this->decide($next, $reviewer);
        $this->assertSame($future->id, $this->monitor($profile, '2027-04-02 00:00:00')['effective_rule_id']);
        $this->assertSame($next->id, $this->monitor($profile, '2027-05-02 00:00:00')['effective_rule_id']);
    }

    public function test_late_approval_and_inactive_asset_block_new_approval_but_allow_rejection(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $reviewer = $this->actor();
        $old = $this->propose($profile, $maker)['row'];
        $future = $this->propose($profile, $maker, $this->data(['effective_from' => '2027-04-01']))['row'];
        $this->travelTo(CarbonImmutable::parse('2027-02-28 17:00:00', 'UTC'));
        $this->conflict(fn () => $this->decide($old, $reviewer));
        $this->assertSame('rejected', $this->decide($old, $reviewer, false)['row']->decision);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->conflict(fn () => $this->decide($future, $reviewer));
        $this->conflict(fn () => $this->propose($profile, $maker, $this->data(['effective_from' => '2027-05-01']), 'insurance'));
        $this->assertSame('rejected', $this->decide($future, $reviewer, false)['row']->decision);
    }

    public function test_failed_proposal_insert_rolls_back_new_requirement_and_retry(): void
    {
        $profile = $this->profile();
        $maker = $this->actor();
        $data = $this->data();
        $dispatcher = MaintenanceDocumentRuleVersion::getEventDispatcher();
        MaintenanceDocumentRuleVersion::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentRuleVersion::created(static function (): void {
            throw new \RuntimeException('Synthetic rule insert failure.');
        });
        try {
            try {
                $this->propose($profile, $maker, $data);
                $this->fail('Expected failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic rule insert failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentRuleVersion::setEventDispatcher($dispatcher);
        }
        $this->assertCount(0, $profile->documentRequirements()->get());
        $this->assertFalse($this->propose($profile, $maker, $data)['replayed']);
    }

    public function test_failed_decision_insert_rolls_back_and_retry_succeeds(): void
    {
        $rule = $this->propose($this->profile(), $this->actor())['row'];
        $reviewer = $this->actor();
        $dispatcher = MaintenanceDocumentRuleDecision::getEventDispatcher();
        MaintenanceDocumentRuleDecision::setEventDispatcher(clone $dispatcher);
        MaintenanceDocumentRuleDecision::created(static function (): void {
            throw new \RuntimeException('Synthetic decision insert failure.');
        });
        try {
            try {
                $this->decide($rule, $reviewer);
                $this->fail('Expected failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic decision insert failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceDocumentRuleDecision::setEventDispatcher($dispatcher);
        }
        $this->assertNull($rule->fresh()->decision);
        $this->assertFalse($this->decide($rule, $reviewer)['replayed']);
    }
}
