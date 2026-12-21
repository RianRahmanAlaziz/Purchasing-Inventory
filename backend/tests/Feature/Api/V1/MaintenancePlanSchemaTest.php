<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenancePlanVersion;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenancePlanSchemaTest extends TestCase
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
        $company = Company::query()->create(['name' => 'PT Plan '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'PLAN-'.Str::upper(Str::random(16));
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

    public function test_schema_and_guarded_models_do_not_automatically_create_plans(): void
    {
        foreach ([MaintenancePlan::class, MaintenancePlanVersion::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
        }
        $this->assertCount(0, $this->profile()->maintenancePlans);
        $this->assertDatabaseCount('maintenance_plans', 0);
        $this->assertDatabaseCount('maintenance_plan_versions', 0);
    }

    public function test_plan_versions_preserve_decimal_rules_and_effective_order(): void
    {
        $profile = $this->profile();
        $plan = $this->plan($profile);
        $first = $this->version($plan);
        $second = $this->version($plan, [
            'effective_from' => '2027-02-01', 'interval_km' => '5000.125', 'warning_km' => '500.250',
            'interval_months' => 3, 'warning_days' => 14,
        ]);
        $this->assertSame('10000.000', $first->fresh()->interval_km);
        $this->assertSame('5000.125', $second->interval_km);
        $this->assertSame('500.250', $second->warning_km);
        $this->assertSame(3, $second->interval_months);
        $this->assertSame(14, $second->warning_days);
        $this->assertSame('2027-02-01', $second->effective_from->toDateString());
        $this->assertSame([$second->id, $first->id], $plan->versions()->pluck('id')->all());
        $this->assertSame($profile->id, $plan->vehicleProfile->id);
        $this->assertSame($plan->id, $profile->maintenancePlans()->sole()->id);
        $this->assertSame($profile->created_by, $second->publisher->id);
        $this->assertSame($plan->id, $second->plan->id);
    }

    public function test_service_code_and_effective_date_uniqueness(): void
    {
        $profile = $this->profile();
        $plan = $this->plan($profile);
        $this->version($plan);
        $this->assertMysqlError([1062], fn () => $this->plan($profile));
        $this->assertMysqlError([1062], fn () => $this->version($plan));
        $other = $this->plan($profile, 'brake_inspection');
        $this->version($other);
        $this->version($this->plan($this->profile()));
        $this->assertDatabaseCount('maintenance_plans', 3);
        $this->assertDatabaseCount('maintenance_plan_versions', 3);
    }

    public function test_trigger_constraints_allow_calendar_hour_and_combined_but_reject_invalid(): void
    {
        $plan = $this->plan($this->profile());
        foreach ([
            ['interval_km' => '10000.001'],
            ['interval_km' => 0, 'warning_km' => null],
            ['interval_km' => null, 'warning_km' => null],
            ['interval_hours' => -1],
            ['interval_months' => 0],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->version($plan, $invalid));
        }
        $calendar = $this->version($plan, ['interval_km' => null, 'warning_km' => null, 'interval_months' => 2, 'warning_days' => 14]);
        $hour = $this->version($plan, ['effective_from' => '2027-02-01', 'interval_km' => null, 'warning_km' => null, 'interval_hours' => '250.500', 'warning_hours' => '25.000']);
        $both = $this->version($plan, ['effective_from' => '2027-03-01', 'interval_km' => null, 'warning_km' => null, 'interval_months' => 2, 'interval_hours' => '250.000']);
        $this->assertSame(2, $calendar->interval_months);
        $this->assertSame('250.500', $hour->interval_hours);
        $this->assertSame('250.000', $both->interval_hours);
        $this->assertSame(2, $both->interval_months);
        // Schema only: vehicle vs heavy equipment profile compatibility is future Action validation.
    }

    public function test_warning_and_nonblank_constraints(): void
    {
        $plan = $this->plan($this->profile());
        foreach ([
            ['warning_km' => '10000.000'],
            ['warning_km' => '-1'],
            ['warning_days' => 14],
            ['warning_hours' => 25],
            ['interval_hours' => 250, 'warning_hours' => 250],
            ['service_name' => '   '],
            ['reason' => '   '],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->version($plan, $invalid));
        }
        $this->assertMysqlError([3819, 4025], fn () => $this->plan($plan->vehicleProfile, '   '));
        $this->assertDatabaseCount('maintenance_plan_versions', 0);
    }

    public function test_foreign_keys_preserve_plan_profile_and_actor_history(): void
    {
        $profile = $this->profile();
        $plan = $this->plan($profile);
        $this->assertMysqlError([1452], fn () => $this->version($plan, ['plan_id' => $plan->id + 1000000]));
        $publisher = User::factory()->create(['is_active' => true]);
        $this->version($plan, ['published_by' => $publisher->id]);
        $this->assertMysqlError([1451], fn () => $profile->delete());
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_plans')->where('id', $plan->id)->delete());
        $this->assertMysqlError([1451], fn () => DB::table('users')->where('id', $publisher->id)->delete());
    }

    public function test_model_history_is_immutable_and_migration_refuses_destructive_rollback(): void
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        foreach ([
            fn () => $plan->forceFill(['service_code' => 'changed'])->save(),
            fn () => $plan->delete(),
            fn () => $version->forceFill(['interval_km' => '5000.000'])->save(),
            fn () => $version->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected model guard.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('tidak dapat', $exception->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_12_10_090006_create_maintenance_plan_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_plans'));
        $this->assertTrue(Schema::hasTable('maintenance_plan_versions'));
        $this->assertSame('10000.000', $version->fresh()->interval_km);
    }
}
