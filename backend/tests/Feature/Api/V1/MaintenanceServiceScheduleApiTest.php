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

final class MaintenanceServiceScheduleApiTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.view', 'maintenance.plans.view', 'maintenance.plans.manage'];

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
        $actor->assignRole(Role::findOrCreate('schedule_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions ?? self::PERMISSIONS);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private const URL = '/api/v1/maintenance/service-schedules';

    private function fixture(array $rule = [], array $baseline = []): array
    {
        $profile = $this->profile();
        $plan = $this->plan($profile);
        $version = $this->version($plan, $rule);
        $record = $this->service($plan, $baseline);
        $cycle = $this->cycle($version, $record);

        return [$plan, $version, $record, $cycle, $profile];
    }

    private function reading(MaintenanceVehicleProfile $profile, string $value, string $measured = '2027-02-09 01:00:00', array $override = []): int
    {
        return DB::table('maintenance_meter_readings')->insertGetId(array_replace([
            'vehicle_profile_id' => $profile->id, 'meter_type' => 'odometer_km',
            'reading_value' => $value, 'source' => 'manual', 'recorded_by' => $profile->created_by,
            'measured_at' => $measured, 'created_at' => $measured, 'updated_at' => $measured,
        ], $override));
    }

    private function row(MaintenancePlan $plan): array
    {
        return $this->getJson(self::URL.'?plan_id='.$plan->id)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    }

    public function test_authentication_and_scope_and_account_middleware(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->signIn(['maintenance.plans.view']);
        $this->getJson(self::URL)->assertForbidden();
        $this->signIn(array_values(array_diff(self::PERMISSIONS, ['maintenance.vehicles.view-all-companies'])));
        $this->getJson(self::URL)->assertForbidden();
        $this->signIn(array_values(array_diff(self::PERMISSIONS, ['maintenance.plans.manage', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies'])));
        $this->getJson(self::URL)->assertOk();
    }

    public function test_exact_meter_boundaries_and_pinned_rule_after_new_version_effective(): void
    {
        $this->signIn();
        [$plan, $version, , $cycle, $profile] = $this->fixture();
        $new = $this->version($plan, ['effective_from' => '2027-02-01']);
        $this->reading($profile, '48999.999', '2027-02-01 01:00:00');
        $this->assertSame('normal', $this->row($plan)['status']);
        $this->reading($profile, '49000.125', '2027-02-02 01:00:00');
        $this->assertSame('due_soon', $this->row($plan)['status']);
        $this->reading($profile, '50000.125', '2027-02-03 01:00:00');
        $this->assertSame('due', $this->row($plan)['status']);
        $id = $this->reading($profile, '50000.126', '2027-02-04 01:00:00');
        $row = $this->row($plan);
        $this->assertSame('overdue', $row['status']);
        $this->assertSame($version->id, $row['pinned_version_id']);
        $this->assertSame($new->id, $row['effective_version_id']);
        $this->assertSame($cycle->id, $row['cycle_id']);
        $this->assertSame('-0.001', $row['triggers']['odometer_km']['remaining_meter']);
        $this->assertSame($id, $row['meter_evidence']['odometer_km']['reading_id']);
    }

    public function test_missing_baseline_and_future_version_are_unknown(): void
    {
        $this->signIn();
        $plan = $this->plan($this->profile());
        $this->version($plan, ['effective_from' => '2027-03-01']);
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('no_effective_version', $row['reason_code']);
        $this->travelTo(CarbonImmutable::parse('2027-03-01 01:00:00', 'UTC'));
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('baseline_missing', $row['reason_code']);
        $this->assertNull($row['triggers']['odometer_km']['target']);
    }

    public function test_missing_and_earlier_meter_do_not_imply_normal(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture();
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('current_meter_missing', $row['meter_evidence']['odometer_km']['reason_code']);
        $this->reading($profile, '40000.125', '2027-01-04 01:00:00');
        $this->assertSame('meter_not_proven_after_service', $this->row($plan)['meter_evidence']['odometer_km']['reason_code']);
        $this->reading($profile, '40000.125', '2027-01-05 01:00:00');
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('meter_not_proven_after_service', $row['meter_evidence']['odometer_km']['reason_code']);
    }

    public function test_unreliable_latest_reading_never_falls_back_to_older_normal(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture();
        $this->reading($profile, '42000', '2027-02-08 01:00:00');
        $id = $this->reading($profile, '51000', '2027-02-09 01:00:00', ['created_at' => '2027-02-11 01:00:00']);
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame($id, $row['meter_evidence']['odometer_km']['reading_id']);
        $this->assertFalse($row['meter_evidence']['odometer_km']['usable']);
        $this->assertSame('current_meter_timestamp_unreliable', $row['meter_evidence']['odometer_km']['reason_code']);
    }

    public function test_future_measurement_excluded_and_wrong_profile_not_used(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture();
        $this->reading($this->profile(), '55000');
        $this->reading($profile, '55000', '2027-02-11 01:00:00');
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertNull($row['meter_evidence']['odometer_km']['reading_id']);
    }

    public function test_calendar_overdue_beats_unknown_meter(): void
    {
        $this->signIn();
        [$plan] = $this->fixture(['interval_months' => 1, 'warning_days' => 14]);
        $row = $this->row($plan);
        $this->assertSame('overdue', $row['status']);
        $this->assertSame('unknown', $row['triggers']['odometer_km']['status']);
        $this->assertSame('overdue', $row['triggers']['calendar']['status']);
        $this->assertSame('2027-02-05', $row['triggers']['calendar']['target']);
    }

    public function test_corrected_linked_baseline_requires_reconciliation(): void
    {
        $this->signIn();
        $profile = $this->profile();
        $id = $this->reading($profile, '40000.125', '2027-01-05 01:00:00');
        $plan = $this->plan($profile);
        $version = $this->version($plan);
        $baseline = $this->service($plan, ['odometer_reading_id' => $id]);
        $this->cycle($version, $baseline);
        $this->reading($profile, '45000');
        $this->assertSame('normal', $this->row($plan)['status']);
        DB::table('maintenance_meter_readings')->where('id', $id)->update(['reading_value' => '40001.125']);
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('baseline_meter_reconciliation_required', $row['meter_evidence']['odometer_km']['reason_code']);
        $this->assertSame('40000.125', $baseline->fresh()->odometer_km);
    }

    public function test_meter_reversal_and_mode_change_fail_closed(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture();
        $this->reading($profile, '48000', '2027-02-08 01:00:00');
        $this->reading($profile, '45000');
        $row = $this->row($plan);
        $this->assertSame('unknown', $row['status']);
        $this->assertSame('meter_history_inconsistent', $row['meter_evidence']['odometer_km']['reason_code']);
        DB::table('maintenance_vehicle_profiles')->where('id', $profile->id)->update(['meter_mode' => 'hourmeter_hours']);
        $this->assertSame('meter_mode_unsupported', $this->row($plan)['meter_evidence']['odometer_km']['reason_code']);
    }

    public function test_filter_before_pagination_and_company_and_inactive_assets(): void
    {
        $this->signIn();
        [$normal, , , , $a] = $this->fixture();
        [$late1, , , , $b] = $this->fixture();
        [$late2, , , , $c] = $this->fixture();
        $this->reading($a, '42000');
        $this->reading($b, '51000');
        $this->reading($c, '52000');
        DB::table('maintenance_assets')->where('id', $b->asset_id)->update(['is_active' => false]);
        $this->getJson(self::URL.'?status=overdue&per_page=1')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.plan_id', $late1->id)
            ->assertJsonPath('data.0.asset_active', false);
        $this->getJson(self::URL.'?status=overdue&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.plan_id', $late2->id);
        $this->getJson(self::URL.'?company_id='.$a->asset->company_id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.plan_id', $normal->id);
    }

    public function test_hourmeter_and_calendar_combined(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture([
            'interval_km' => null, 'warning_km' => null, 'interval_months' => 2, 'warning_days' => 14,
            'interval_hours' => '250.000', 'warning_hours' => '25.000',
        ], ['odometer_km' => null, 'hourmeter_hours' => '1200.000']);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['asset_type' => 'heavy_equipment']);
        DB::table('maintenance_vehicle_profiles')->where('id', $profile->id)->update(['meter_mode' => 'hourmeter_hours']);
        $this->reading($profile, '1450.001', override: ['meter_type' => 'hourmeter_hours']);
        $this->getJson(self::URL.'?asset_type=heavy_equipment')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.plan_id', $plan->id)->assertJsonPath('data.0.status', 'overdue')
            ->assertJsonPath('data.0.triggers.hourmeter_hours.status', 'overdue')
            ->assertJsonPath('data.0.triggers.calendar.status', 'normal');
    }

    public function test_invalid_filters_and_read_only_contract(): void
    {
        $this->signIn();
        [$plan, , , , $profile] = $this->fixture();
        $this->reading($profile, '42000');
        foreach (['status=paid', 'date=2027-01-05', 'per_page=101', 'page=0', 'asset_type=office'] as $filter) {
            $this->getJson(self::URL.'?'.$filter)->assertUnprocessable();
        }
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('meta.evaluation_basis', 'current_snapshot_not_historical_reconstruction')
            ->assertJsonPath('meta.timezone', 'Asia/Jakarta');
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
        $this->postJson(self::URL, [])->assertStatus(405);
    }

    public function test_schedule_query_budget_across_two_batches_with_exact_filtered_total(): void
    {
        $profile = $this->profile();
        $verifier = User::factory()->create(['is_active' => true]);
        $last = null;
        // 120 plans on one profile: shared current meter, distinct task and baseline.
        // 60 normal, 60 overdue, ordered by plan ID; no production data.
        for ($i = 1; $i <= 120; $i++) {
            $plan = $this->plan($profile, 'synthetic_service_'.$i);
            $version = $this->version($plan);
            $record = $this->service($plan, [
                'verified_by' => $verifier->id,
                'odometer_km' => $i % 2 === 0 ? '40000.000' : '45000.000',
            ]);
            $this->cycle($version, $record);
            $last = $plan;
        }
        $this->reading($profile, '51000.000');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $page = app(\App\Domain\Maintenance\Queries\ListServiceSchedules::class)->paginate([
                'vehicle_profile_id' => $profile->id, 'status' => 'overdue', 'per_page' => 20, 'page' => 3,
            ], CarbonImmutable::now('UTC'));
            $elapsed = (hrtime(true) - $start) / 1_000_000;
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame(60, $page->total());
        $this->assertCount(20, $page->items());
        $this->assertSame($last->id, $page->items()[19]['plan_id']);
        foreach ($page->items() as $row) {
            $this->assertSame('overdue', $row['status']);
        }
        // Budget for current per-plan version and meter queries, not latency SLA.
        $this->assertLessThanOrEqual(400, count($queries));
        fwrite(STDERR, sprintf("\nService schedule benchmark: 120 plans, %d queries, %.2f ms total (%.2f ms SQL)\n",
            count($queries), $elapsed, array_sum(array_column($queries, 'time'))));
    }
}
