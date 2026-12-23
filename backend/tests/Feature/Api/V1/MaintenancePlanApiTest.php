<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\PublishMaintenancePlan;
use Laravel\Sanctum\Sanctum;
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

final class MaintenancePlanApiTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.view', 'maintenance.plans.view', 'maintenance.plans.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'));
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
            'verified_by' => $plan->created_by,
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

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(?array $permissions = null): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        // An empty web role is required by EnsureActiveAccount; permissions remain explicit.
        $actor->assignRole(Role::findOrCreate('plan_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? self::PERMISSIONS);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function url(MaintenanceVehicleProfile $profile): string
    {
        return '/api/v1/maintenance/vehicle-profiles/'.$profile->id.'/maintenance-plans';
    }

    private function versionsUrl(int $id): string
    {
        return '/api/v1/maintenance/maintenance-plans/'.$id.'/versions';
    }

    private function payload(array $override = []): array
    {
        return array_replace([
            'service_code' => 'routine_service', 'service_name' => 'Servis rutin',
            'effective_from' => '2027-01-01', 'reason' => 'Konfigurasi plan untuk pengujian.',
        ], $override);
    }

    private function revision(array $override = []): array
    {
        return array_replace([
            'service_name' => 'Servis rutin revisi', 'effective_from' => '2027-02-01',
            'interval_km' => '10000', 'interval_months' => null, 'interval_hours' => null,
            'reason' => 'Perubahan aturan servis untuk pengujian.',
        ], $override);
    }

    public function test_guest_and_forbidden_scope(): void
    {
        $profile = $this->profile();
        $this->getJson($this->url($profile))->assertUnauthorized();
        $this->postJson($this->url($profile), $this->payload())->assertUnauthorized();
        $noRole = User::factory()->create(['is_active' => true]);
        $noRole->givePermissionTo(self::PERMISSIONS);
        Sanctum::actingAs($noRole, ['*']);
        $this->getJson($this->url($profile))->assertForbidden()
            ->assertJsonPath('message', 'Akun tidak memiliki akses.');
        $this->postJson($this->url($profile), $this->payload())->assertForbidden();
        $this->signIn(['maintenance.plans.view']);
        $this->getJson($this->url($profile))->assertForbidden();
        $this->signIn(array_values(array_diff(self::PERMISSIONS, ['maintenance.vehicles.manage-all-companies'])));
        $this->getJson($this->url($profile))->assertOk();
        $this->postJson($this->url($profile), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('maintenance_plans', 0);
    }

    public function test_vehicle_creation_defaults_and_audit_without_cycle(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile();
        $data = $this->postJson($this->url($profile), $this->payload())->assertCreated()
            ->assertJsonPath('data.interval_km', '10000.000')
            ->assertJsonPath('data.warning_km', '1000.000')
            ->assertJsonPath('data.interval_months', null)
            ->assertJsonPath('data.trigger_logic', 'OR')
            ->assertJsonPath('data.published_by', $actor->id)
            ->json('data');
        $this->assertDatabaseHas('maintenance_plans', ['id' => $data['plan_id'], 'vehicle_profile_id' => $profile->id, 'created_by' => $actor->id]);
        $this->assertDatabaseCount('maintenance_service_cycles', 0);
        $this->assertDatabaseCount('maintenance_service_records', 0);
        $this->getJson($this->url($profile))->assertOk()
            ->assertJsonPath('data.0.effective_version', null)->assertJsonPath('data.0.open_cycle_id', null);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 17:00:00', 'UTC'));
        $this->getJson($this->url($profile))->assertOk()
            ->assertJsonPath('data.0.effective_version.id', $data['id']);
    }

    public function test_vehicle_short_interval_calendar_and_validation(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $this->postJson($this->url($profile), $this->payload(['interval_km' => '5000.125', 'interval_months' => 6]))
            ->assertCreated()->assertJsonPath('data.interval_km', '5000.125')->assertJsonPath('data.warning_days', 14);
        foreach ([
            ['interval_km' => '10000.001'],
            ['interval_km' => '0'],
            ['interval_km' => '1000'],
            ['interval_km' => null],
            ['interval_km' => 5000.5],
            ['interval_hours' => '250'],
            ['warning_days' => 14],
            ['warning_km' => '10000'],
            ['interval_months' => 1, 'warning_days' => 28],
            ['published_by' => 1],
        ] as $invalid) {
            $this->postJson($this->url($profile), $this->payload(['service_code' => 'other_service', ...$invalid]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('maintenance_plans', 1);
    }

    public function test_heavy_equipment_calendar_default_and_optional_hours(): void
    {
        $this->signIn();
        $profile = $this->profile();
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['asset_type' => 'heavy_equipment']);
        DB::table('maintenance_vehicle_profiles')->where('id', $profile->id)->update(['meter_mode' => 'hourmeter_hours']);
        $this->postJson($this->url($profile), $this->payload(['interval_hours' => '250.500', 'warning_hours' => '25']))
            ->assertCreated()->assertJsonPath('data.interval_months', 2)
            ->assertJsonPath('data.warning_days', 14)->assertJsonPath('data.interval_hours', '250.500')
            ->assertJsonPath('data.warning_hours', '25.000')->assertJsonPath('data.interval_km', null);
        $this->postJson($this->url($profile), $this->payload(['service_code' => 'other_service', 'interval_months' => null, 'interval_hours' => '250']))
            ->assertUnprocessable();
    }

    public function test_duplicate_code_and_effective_dates_conflict(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $id = $this->postJson($this->url($profile), $this->payload())->assertCreated()->json('data.plan_id');
        $this->postJson($this->url($profile), $this->payload())->assertStatus(409);
        $this->postJson($this->versionsUrl($id), $this->revision())->assertCreated();
        foreach (['2027-02-01', '2027-01-15', '2026-12-10'] as $date) {
            $this->postJson($this->versionsUrl($id), $this->revision(['effective_from' => $date]))->assertStatus(409);
        }
        $this->assertDatabaseCount('maintenance_plan_versions', 2);
    }

    public function test_pinned_cycle_and_version_history_are_not_rewritten(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $plan = $this->plan($profile);
        $version = $this->version($plan, ['interval_km' => '5000.000']);
        $cycle = $this->cycle($version, $this->service($plan));
        $data = $this->postJson($this->versionsUrl($plan->id), $this->revision())->assertCreated()
            ->assertJsonPath('data.cycle_application', 'next_cycle_only')->json('data');
        $this->assertSame($version->id, $cycle->fresh()->plan_version_id);
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->getJson($this->versionsUrl($plan->id).'?per_page=1')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.id', $data['id']);
        $this->getJson($this->versionsUrl($plan->id).'?per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.id', $version->id)->assertJsonPath('data.0.interval_km', '5000.000');
        $this->getJson($this->url($profile))->assertOk()->assertJsonPath('data.0.pinned_version_id', $version->id);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
    }

    public function test_tightening_and_new_trigger_blocked_even_before_activation(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $id = $this->postJson($this->url($profile), $this->payload())->assertCreated()->json('data.plan_id');
        $this->postJson($this->versionsUrl($id), $this->revision(['interval_km' => '5000']))->assertStatus(409);
        $this->postJson($this->versionsUrl($id), $this->revision(['interval_months' => 6]))->assertStatus(409);
        $this->assertDatabaseCount('maintenance_plan_versions', 1);
    }

    public function test_effective_date_wib_and_inactive_asset(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 17:00:00', 'UTC'));
        $this->postJson($this->url($profile), $this->payload(['effective_from' => '2026-12-11']))->assertStatus(409);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->postJson($this->url($profile), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('maintenance_plans', 0);
    }

    public function test_profiles_have_independent_codes_and_no_update_or_delete_route(): void
    {
        $this->signIn();
        $a = $this->profile();
        $b = $this->profile();
        $one = $this->postJson($this->url($a), $this->payload())->assertCreated()->json('data.plan_id');
        $two = $this->postJson($this->url($b), $this->payload())->assertCreated()->json('data.plan_id');
        $this->assertNotSame($one, $two);
        $this->getJson($this->url($b))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $two);
        $this->patchJson($this->versionsUrl($one), [])->assertStatus(405);
        $this->deleteJson($this->versionsUrl($one))->assertStatus(405);
    }

    public function test_publish_requires_full_trigger_payload_and_no_spoofed_fields(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $id = $this->postJson($this->url($profile), $this->payload())->assertCreated()->json('data.plan_id');
        $data = $this->revision();
        unset($data['interval_hours']);
        $this->postJson($this->versionsUrl($id), $data)->assertUnprocessable();
        $this->postJson($this->versionsUrl($id), $this->revision(['plan_id' => $id]))->assertUnprocessable();
        $this->assertDatabaseCount('maintenance_plan_versions', 1);
    }
}
