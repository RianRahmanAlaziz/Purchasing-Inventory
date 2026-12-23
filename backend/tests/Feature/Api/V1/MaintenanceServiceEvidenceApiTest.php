<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SubmitServiceEvidence;
use App\Domain\Maintenance\Actions\DecideServiceEvidence;
use App\Domain\Maintenance\Models\MaintenanceServiceDecision;
use Illuminate\Support\Facades\Event;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Laravel\Sanctum\Sanctum;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenancePlanVersion;
use App\Domain\Maintenance\Models\MaintenanceServiceRecord;
use App\Domain\Maintenance\Models\MaintenanceServiceCycle;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceServiceEvidenceApiTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.view', 'maintenance.services.submit', 'maintenance.services.decide', 'maintenance.services.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        app(ModulePermissionRegistrar::class)->register(self::PERMISSIONS);
    }

    private function profile(): MaintenanceVehicleProfile
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Cycle '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'CYCLE-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Cycle';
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

    private function plan(MaintenanceVehicleProfile $profile, string $code = 'routine_service'): MaintenancePlan
    {
        $row = new MaintenancePlan();
        $row->vehicle_profile_id = $profile->id;
        $row->service_code = $code;
        $row->created_by = $profile->created_by;
        $row->created_at = now();
        $row->save();

        return $row;
    }

    private function version(MaintenancePlan $plan, array $changes = []): MaintenancePlanVersion
    {
        $row = new MaintenancePlanVersion();
        foreach (array_replace([
            'plan_id' => $plan->id,
            'effective_from' => '2027-01-01',
            'service_name' => 'Synthetic routine service',
            'interval_km' => '10000.000',
            'interval_months' => null,
            'interval_hours' => null,
            'warning_km' => '1000.000',
            'warning_days' => null,
            'warning_hours' => null,
            'published_by' => $plan->created_by,
            'published_at' => '2026-12-10 07:00:00',
            'reason' => 'Synthetic version fixture.',
        ], $changes) as $key => $value) {
            $row->setAttribute($key, $value);
        }
        $row->save();

        return $row->refresh();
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

    private function service(MaintenancePlan $plan, array $changes = []): MaintenanceServiceRecord
    {
        $row = new MaintenanceServiceRecord();
        foreach (array_replace([
            'plan_id' => $plan->id,
            'service_date' => '2027-01-05',
            'source' => 'historical_service',
            'odometer_km' => '40000.125',
            'evidence_reference' => 'Synthetic evidence only.',
            'notes' => 'Synthetic verified baseline fixture.',
            'recorded_by' => $plan->created_by,
            'verified_by' => User::factory()->create(['is_active' => true])->id,
            'verified_at' => '2027-01-06 01:00:00',
            'created_at' => '2027-01-06 01:00:00',
        ], $changes) as $key => $value) {
            $row->setAttribute($key, $value);
        }
        $row->save();

        return $row->refresh();
    }

    private function cycle(MaintenancePlanVersion $version, MaintenanceServiceRecord $baseline, array $changes = []): MaintenanceServiceCycle
    {
        $row = new MaintenanceServiceCycle();
        foreach (array_replace([
            'plan_id' => $version->plan_id,
            'plan_version_id' => $version->id,
            'baseline_service_id' => $baseline->id,
            'open_slot' => 1,
            'opened_at' => '2027-01-06 01:00:00',
        ], $changes) as $key => $value) {
            $row->setAttribute($key, $value);
        }
        $row->save();

        return $row->refresh();
    }

    private function close(MaintenanceServiceCycle $cycle, MaintenanceServiceRecord $service): void
    {
        $cycle->forceFill([
            'open_slot' => null,
            'closing_service_id' => $service->id,
            'closed_at' => '2027-02-05 01:00:00',
        ])->save();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(bool $allowed = true, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        if ($allowed) {
            $user->givePermissionTo(self::PERMISSIONS);
        }

        return $user;
    }

    private function fixture(bool $withCycle = false): array
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        $cycle = $withCycle ? $this->cycle($version, $this->service($plan)) : null;
        $data = [
            'expected_version_id' => $version->id,
            'expected_cycle_id' => $cycle?->id,
            'service_date' => '2027-02-04',
            'source' => $withCycle ? 'verified_service' : 'historical_service',
            'odometer_km' => '50500.000',
            'evidence_reference' => 'Synthetic invoice reference.',
            'notes' => 'Synthetic actual service candidate.',
            'idempotency_key' => (string) Str::uuid(),
        ];

        return [$plan, $version, $cycle, $data];
    }

    private function reading(MaintenancePlan $plan, string $measured = '2027-02-04 01:00:00', string $type = 'odometer_km'): int
    {
        return DB::table('maintenance_meter_readings')->insertGetId([
            'vehicle_profile_id' => $plan->vehicle_profile_id, 'meter_type' => $type,
            'reading_value' => '50500.000', 'source' => 'manual', 'recorded_by' => $plan->created_by,
            'measured_at' => $measured, 'created_at' => '2027-02-05 01:00:00', 'updated_at' => '2027-02-05 01:00:00',
        ]);
    }

    private function assertRejected(string $exception, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected '.$exception);
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
        }
    }

    private const REASON = ['reason' => 'Evidence reviewed by independent officer.'];

    private const BASE = '/api/v1/maintenance';

    private function signIn(?array $permissions = null, bool $active = true, bool $role = true): User
    {
        $actor = User::factory()->create(['is_active' => $active]);
        if ($role) {
            $actor->assignRole(Role::findOrCreate('evidence_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        }
        $actor->givePermissionTo($permissions ?? self::PERMISSIONS);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function without(string ...$permissions): array
    {
        return array_values(array_diff(self::PERMISSIONS, $permissions));
    }

    private function submissions(MaintenancePlan $plan): string
    {
        return self::BASE.'/maintenance-plans/'.$plan->id.'/service-submissions';
    }

    private function detail(int $id): string
    {
        return self::BASE.'/service-submissions/'.$id;
    }

    private function records(MaintenancePlan $plan): string
    {
        return self::BASE.'/maintenance-plans/'.$plan->id.'/service-records';
    }

    private function cycles(MaintenancePlan $plan): string
    {
        return self::BASE.'/maintenance-plans/'.$plan->id.'/service-cycles';
    }

    private function createSubmission(MaintenancePlan $plan, array $data): int
    {
        return $this->postJson($this->submissions($plan), $data)->assertCreated()->json('data.id');
    }

    public function test_guest_no_role_inactive_and_missing_global_scope_are_forbidden(): void
    {
        [$plan, , , $data] = $this->fixture();
        $this->getJson(self::BASE.'/service-submissions')->assertUnauthorized();
        $this->postJson($this->submissions($plan), $data)->assertUnauthorized();
        $this->signIn(role: false);
        $this->getJson($this->submissions($plan))->assertForbidden()->assertJsonPath('message', 'Akun tidak memiliki akses.');
        $this->signIn(active: false);
        $this->getJson($this->records($plan))->assertForbidden();
        $this->signIn($this->without('maintenance.vehicles.view-all-companies'));
        $this->getJson($this->cycles($plan))->assertForbidden();
        $this->postJson($this->submissions($plan), $data)->assertForbidden();
    }

    public function test_schedule_view_does_not_grant_service_history_and_read_only_cannot_mutate(): void
    {
        [$plan, , , $data] = $this->fixture();
        $this->signIn();
        $id = $this->createSubmission($plan, $data);
        $this->signIn($this->without('maintenance.services.view'));
        $this->getJson($this->detail($id))->assertForbidden();
        $this->postJson($this->submissions($plan), $data)->assertForbidden();
        $this->postJson($this->detail($id).'/approve', self::REASON)->assertForbidden();
        $this->signIn($this->without('maintenance.services.submit', 'maintenance.services.decide',
            'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies'));
        $this->getJson($this->detail($id))->assertOk();
        $this->getJson($this->records($plan))->assertOk();
        $this->postJson($this->submissions($plan), $data)->assertForbidden();
        $this->postJson($this->detail($id).'/reject', self::REASON)->assertForbidden();
    }

    public function test_maker_submission_replay_and_conflict_without_cycle_reset(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $maker = $this->signIn($this->without('maintenance.services.decide'));
        $response = $this->postJson($this->submissions($plan), $data)->assertCreated()
            ->assertJsonPath('data.submitted_by', $maker->id)
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.decision', null)
            ->assertJsonPath('meta.replayed', false);
        $id = $response->json('data.id');
        $this->assertArrayNotHasKey('fingerprint', $response->json('data'));
        $this->assertArrayNotHasKey('idempotency_key', $response->json('data'));
        $this->postJson($this->submissions($plan), array_replace($data, ['odometer_km' => '50500']))
            ->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('meta.replayed', true);
        $this->postJson($this->submissions($plan), array_replace($data, ['notes' => 'Changed notes']))
            ->assertStatus(409);
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_submissions', 1);
    }

    public function test_approval_independent_verifier_atomic_reset_and_history(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $maker = $this->signIn();
        $id = $this->createSubmission($plan, $data);
        $this->postJson($this->detail($id).'/approve', self::REASON)->assertForbidden();
        $this->postJson($this->detail($id).'/reject', self::REASON)->assertForbidden();
        $verifier = $this->signIn($this->without('maintenance.services.submit'));
        $decision = $this->postJson($this->detail($id).'/approve', self::REASON)->assertCreated()
            ->assertJsonPath('data.decision', 'approved')->assertJsonPath('data.decided_by', $verifier->id)
            ->assertJsonPath('data.previous_due.assessment.status', 'overdue')
            ->assertJsonPath('meta.replayed', false)->json('data');
        $this->assertNull($cycle->fresh()->open_slot);
        $this->getJson($this->detail($id))->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decision.id', $decision['id']);
        $this->getJson($this->records($plan))->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $decision['service_record_id'])
            ->assertJsonPath('data.0.recorded_by', $maker->id)
            ->assertJsonPath('data.0.verified_by', $verifier->id)
            ->assertJsonPath('data.0.decision.previous_due.assessment.status', 'overdue');
        $this->getJson($this->cycles($plan).'?status=open')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $decision['successor_cycle_id']);
        $this->getJson($this->cycles($plan).'?status=closed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cycle->id)
            ->assertJsonPath('data.0.closing_service_id', $decision['service_record_id']);
    }

    public function test_initial_approval_and_identical_decision_replay(): void
    {
        [$plan, , , $data] = $this->fixture();
        $this->signIn();
        $id = $this->createSubmission($plan, $data);
        $this->signIn();
        $first = $this->postJson($this->detail($id).'/approve', self::REASON)->assertCreated()->json('data');
        $this->postJson($this->detail($id).'/approve', self::REASON)->assertOk()
            ->assertJsonPath('data.id', $first['id'])->assertJsonPath('meta.replayed', true);
        $this->postJson($this->detail($id).'/reject', self::REASON)->assertStatus(409);
        $this->postJson($this->detail($id).'/approve', ['reason' => 'Different audit reason.'])->assertStatus(409);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
    }

    public function test_rejection_keeps_cycle_open_and_is_replayable(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $this->signIn();
        $id = $this->createSubmission($plan, $data);
        $this->signIn();
        $first = $this->postJson($this->detail($id).'/reject', self::REASON)->assertCreated()
            ->assertJsonPath('data.decision', 'rejected')->assertJsonPath('data.service_record_id', null)
            ->assertJsonPath('data.successor_cycle_id', null)->json('data');
        $this->postJson($this->detail($id).'/reject', self::REASON)->assertOk()
            ->assertJsonPath('data.id', $first['id'])->assertJsonPath('meta.replayed', true);
        $this->getJson($this->submissions($plan).'?status=rejected')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_records', 1);
    }

    public function test_competing_submissions_and_stale_approval_return_conflict(): void
    {
        [$plan, , , $data] = $this->fixture(true);
        $this->signIn();
        $one = $this->createSubmission($plan, $data);
        $two = $this->createSubmission($plan, array_replace($data, ['idempotency_key' => (string) Str::uuid()]));
        $this->signIn();
        $this->postJson($this->detail($one).'/approve', self::REASON)->assertCreated();
        $this->postJson($this->detail($two).'/approve', self::REASON)->assertStatus(409);
        $this->getJson($this->detail($two))->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 2);
    }

    public function test_strict_payload_validation_and_read_only_history(): void
    {
        [$plan, , , $data] = $this->fixture();
        $this->signIn();
        foreach (['verified_by', 'submitted_by', 'status', 'plan_id'] as $field) {
            $this->postJson($this->submissions($plan), [...$data, $field => 1])->assertUnprocessable();
        }
        $invalid = $data;
        unset($invalid['expected_cycle_id']);
        $this->postJson($this->submissions($plan), $invalid)->assertUnprocessable();
        $id = $this->createSubmission($plan, $data);
        $this->signIn();
        $this->postJson($this->detail($id).'/approve', [...self::REASON, 'verified_by' => 1])->assertUnprocessable();
        $this->postJson($this->detail($id).'/approve', ['reason' => 'short'])->assertUnprocessable();
        $this->patchJson($this->detail($id), ['status' => 'approved'])->assertStatus(405);
        $this->deleteJson($this->detail($id))->assertStatus(405);
        $this->postJson($this->records($plan), [])->assertStatus(405);
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
    }

    public function test_queue_filters_before_pagination_and_plan_isolation(): void
    {
        [$a, , , $one] = $this->fixture();
        [$b, , , $two] = $this->fixture();
        $this->signIn();
        $first = $this->createSubmission($a, $one);
        $second = $this->createSubmission($b, $two);
        $third = $this->createSubmission($a, array_replace($one, ['idempotency_key' => (string) Str::uuid()]));
        $this->signIn();
        $this->postJson($this->detail($second).'/reject', self::REASON)->assertCreated();
        $this->getJson(self::BASE.'/service-submissions?status=pending&per_page=1')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.id', $third);
        $this->getJson(self::BASE.'/service-submissions?status=pending&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.id', $first);
        $this->getJson(self::BASE.'/service-submissions?company_id='.$b->vehicleProfile->asset->company_id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->getJson($this->submissions($a))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->submissions($a).'?plan_id='.$b->id)->assertUnprocessable();
        $this->getJson(self::BASE.'/service-submissions?status=overdue')->assertUnprocessable();
        $this->getJson($this->cycles($a).'?status=approved')->assertUnprocessable();
    }

    public function test_action_validation_and_missing_ids_are_mapped_to_http_errors(): void
    {
        [$plan, , , $data] = $this->fixture();
        $this->signIn();
        $this->postJson($this->submissions($plan), array_replace($data, ['odometer_km' => '5.0001']))->assertUnprocessable();
        $this->postJson($this->submissions($plan), array_replace($data, ['service_date' => '2027-02-11']))->assertUnprocessable();
        $this->postJson($this->submissions($plan), array_replace($data, ['expected_version_id' => 999999999]))->assertStatus(409);
        $this->getJson($this->detail(999999999))->assertNotFound();
        $this->postJson($this->detail(999999999).'/approve', self::REASON)->assertNotFound();
        $this->getJson(self::BASE.'/maintenance-plans/999999999/service-records')->assertNotFound();
        $this->assertDatabaseCount('maintenance_service_submissions', 0);
    }

    public function test_submit_replay_after_approval_returns_latest_status_without_duplicate(): void
    {
        [$plan, , , $data] = $this->fixture();
        $maker = $this->signIn();
        $id = $this->createSubmission($plan, $data);
        $this->signIn();
        $this->postJson($this->detail($id).'/approve', self::REASON)->assertCreated();
        Sanctum::actingAs($maker->fresh(), ['*']);
        $this->postJson($this->submissions($plan), $data)->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('meta.replayed', true);
        $this->assertDatabaseCount('maintenance_service_submissions', 1);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
    }

    public function test_permissions_registered_without_role_grants_and_legacy_record_has_no_decision(): void
    {
        [$plan, , , $data] = $this->fixture(true);
        $role = Role::findOrCreate('evidence_no_grants_'.Str::lower(Str::random(12)), 'web');
        app(ModulePermissionRegistrar::class)->register(['maintenance.services.view']);
        $this->assertFalse($role->fresh()->hasPermissionTo('maintenance.services.view'));
        $this->signIn();
        $this->getJson($this->records($plan))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.decision', null);
        $this->getJson($this->submissions($plan))->assertOk()->assertJsonCount(0, 'data');
    }
}
