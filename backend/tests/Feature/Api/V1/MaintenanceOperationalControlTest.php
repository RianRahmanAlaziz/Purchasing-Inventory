<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceOperationalControlTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance/operational-control';
    private const VIEW = [
        'maintenance.vehicles.view',
        'maintenance.vehicles.view-all-companies',
        'maintenance.meters.view',
    ];
    private const FILTERS = ['date' => '2026-12-09', 'timezone' => 'Asia/Jakarta'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(self::VIEW);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function signIn(array $permissions = self::VIEW): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('coverage_test_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($actor);
        $actor->givePermissionTo($permissions);
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function profile(
        User $actor,
        string $mode = 'odometer_km',
        string $type = 'vehicle',
        bool $active = true,
        ?Company $company = null
    ): MaintenanceVehicleProfile {
        $company ??= Company::query()->create(['name' => 'PT Coverage '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = (int) MaintenanceAsset::query()->where('company_id', $company->id)->max('sequence_number') + 1;
        $asset->asset_code = 'COV-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Coverage';
        $asset->asset_type = $type;
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = $active;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = $mode;
        $profile->created_by = $actor->id;
        $profile->save();

        return $profile;
    }

    private function reading(MaintenanceVehicleProfile $profile, User $actor, string $at, string $value = '100.000', string $type = 'odometer_km'): MaintenanceMeterReading
    {
        // Direct fixture deliberately includes old/future timestamps for query-boundary tests.
        $reading = new MaintenanceMeterReading();
        $reading->vehicle_profile_id = $profile->id;
        $reading->meter_type = $type;
        $reading->reading_value = $value;
        $reading->measured_at = $at;
        $reading->source = 'manual';
        $reading->recorded_by = $actor->id;
        $reading->save();

        return $reading;
    }

    private function report(array $filters = []): TestResponse
    {
        return $this->getJson(self::BASE.'?'.http_build_query(array_replace(self::FILTERS, $filters)));
    }

    public function test_guest_cannot_read_report(): void
    {
        $this->report()->assertUnauthorized();
    }

    public function test_report_requires_meter_view_vehicle_view_and_global_scope(): void
    {
        foreach (self::VIEW as $missing) {
            $this->signIn(array_values(array_diff(self::VIEW, [$missing])));
            $this->report()->assertForbidden();
        }
    }

    public function test_explicit_valid_date_and_timezone_are_required(): void
    {
        $this->signIn();
        $this->getJson(self::BASE)->assertUnprocessable()->assertJsonValidationErrors(['date', 'timezone']);
        $this->report(['date' => '2026-02-30'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->report(['timezone' => 'Unknown/Zone'])->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->report(['date' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->report(['coverage_status' => 'overdue'])->assertUnprocessable()->assertJsonValidationErrors('coverage_status');
    }

    public function test_missing_reading_is_preview_not_overdue(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $this->report()->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.vehicle_profile_id', $profile->id)
            ->assertJsonPath('data.0.coverage_status', 'not_recorded')
            ->assertJsonPath('data.0.manual_follow_up_candidate', true)
            ->assertJsonPath('data.0.last_reading', null)
            ->assertJsonPath('meta.overdue_policy', 'not_approved')
            ->assertJsonPath('meta.roster_basis', 'current_active_odometer_vehicles')
            ->assertJsonPath('meta.window_start_utc', '2026-12-08T17:00:00+00:00')
            ->assertJsonPath('meta.window_end_exclusive_utc', '2026-12-09T17:00:00+00:00');
    }

    public function test_local_midnight_is_inclusive_and_future_readings_are_ignored(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $this->reading($profile, $actor, '2026-12-08 16:59:59', '99.000');
        $this->report()->assertOk()->assertJsonPath('data.0.coverage_status', 'not_recorded');
        $id = $this->reading($profile, $actor, '2026-12-08 17:00:00')->id;
        $this->reading($profile, $actor, '2026-12-09 09:00:01', '110.000');
        $this->report()->assertOk()->assertJsonPath('data.0.coverage_status', 'recorded')
            ->assertJsonPath('data.0.last_reading.id', $id)
            ->assertJsonPath('data.0.last_reading.reading_value', '100.000')
            ->assertJsonPath('data.0.manual_follow_up_candidate', false);
    }

    public function test_historical_day_end_is_exclusive_and_latest_is_bounded(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $id = $this->reading($profile, $actor, '2026-12-08 16:59:59')->id;
        $this->reading($profile, $actor, '2026-12-08 17:00:00', '110.000');
        $this->report(['date' => '2026-12-08'])->assertOk()
            ->assertJsonPath('data.0.coverage_status', 'recorded')
            ->assertJsonPath('data.0.last_reading.id', $id)
            ->assertJsonPath('meta.evidence_basis', 'measurement_time');
    }

    public function test_hourmeter_does_not_satisfy_odometer_coverage_and_prior_value_is_shown(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor, 'both');
        $last = $this->reading($profile, $actor, '2026-12-08 16:00:00', '99.125');
        $this->reading($profile, $actor, '2026-12-09 05:00:00', '20.500', 'hourmeter_hours');
        $this->report()->assertOk()->assertJsonPath('data.0.coverage_status', 'not_recorded')
            ->assertJsonPath('data.0.last_reading.id', $last->id)
            ->assertJsonPath('data.0.last_reading.reading_value', '99.125');
    }

    public function test_only_current_active_odometer_vehicles_with_existing_owner_are_listed(): void
    {
        $actor = $this->signIn();
        $eligible = $this->profile($actor);
        $this->profile($actor, type: 'heavy_equipment');
        $this->profile($actor, mode: 'hourmeter_hours');
        $this->profile($actor, active: false);
        $deletedOwner = Company::query()->create(['name' => 'Deleted owner '.Str::random(10)]);
        $this->profile($actor, company: $deletedOwner);
        $deletedOwner->delete(); // simulate historical data; bypass delete action only in fixture.
        $this->report()->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.vehicle_profile_id', $eligible->id);
    }

    public function test_status_owner_filters_pagination_and_latest_do_not_duplicate_units(): void
    {
        $actor = $this->signIn();
        $first = $this->profile($actor);
        $company = $first->asset->company;
        $second = $this->profile($actor, company: $company);
        $other = $this->profile($actor);
        $this->reading($first, $actor, '2026-12-09 01:00:00');
        $last = $this->reading($first, $actor, '2026-12-09 02:00:00', '101.000');
        $this->reading($other, $actor, '2026-12-09 01:00:00');

        $this->report(['company_id' => $company->id, 'per_page' => 1])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.vehicle_profile_id', $first->id)
            ->assertJsonPath('data.0.last_reading.id', $last->id);
        $this->report(['company_id' => $company->id, 'coverage_status' => 'recorded'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.vehicle_profile_id', $first->id);
        $this->report(['company_id' => $company->id, 'coverage_status' => 'not_recorded'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.vehicle_profile_id', $second->id);
    }

    public function test_report_is_read_only_and_uses_explicit_timezone(): void
    {
        $actor = $this->signIn();
        $profile = $this->profile($actor);
        $this->reading($profile, $actor, '2026-12-08 17:00:00');
        $tables = ['maintenance_assets', 'maintenance_vehicle_profiles', 'maintenance_meter_readings',
            'maintenance_meter_reading_events', 'notifications', 'stock_movements', 'inventory_balances'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $this->report()->assertOk()->assertJsonPath('data.0.coverage_status', 'recorded');
        $this->report(['timezone' => 'UTC'])->assertOk()
            ->assertJsonPath('data.0.coverage_status', 'not_recorded')
            ->assertJsonPath('meta.window_start_utc', '2026-12-09T00:00:00+00:00');
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), $table);
        }
    }
}
