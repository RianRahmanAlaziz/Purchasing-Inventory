<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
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

final class MaintenanceServiceCycleSchemaTest extends TestCase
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

    private function close(MaintenanceServiceCycle $cycle, MaintenanceServiceRecord $service): void
    {
        $cycle->forceFill([
            'open_slot' => null,
            'closing_service_id' => $service->id,
            'closed_at' => '2027-02-05 01:00:00',
        ])->save();
    }

    public function test_schema_without_automatic_service_or_cycle(): void
    {
        foreach ([MaintenanceServiceRecord::class, MaintenanceServiceCycle::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
        }
        $plan = $this->plan($this->profile());
        $this->version($plan);
        $this->assertCount(0, $plan->serviceRecords);
        $this->assertCount(0, $plan->serviceCycles);
        $this->assertNull($plan->openCycle);
    }

    public function test_verified_record_relations_and_missing_meter_evidence_are_preserved(): void
    {
        $plan = $this->plan($this->profile());
        $verifier = User::factory()->create(['is_active' => true]);
        $service = $this->service($plan, ['verified_by' => $verifier->id, 'hourmeter_hours' => null]);
        $this->assertSame('40000.125', $service->odometer_km);
        $this->assertSame('2027-01-05', $service->service_date->toDateString());
        $this->assertSame($verifier->id, $service->verifier->id);
        $this->assertSame($plan->created_by, $service->recorder->id);
        $this->assertSame($plan->id, $service->plan->id);
        $unknown = $this->service($plan, ['odometer_km' => null, 'hourmeter_hours' => null]);
        $this->assertNull($unknown->odometer_km);
        $this->assertNull($unknown->hourmeter_hours);
        $this->assertCount(2, $plan->serviceRecords()->get());
    }

    public function test_new_plan_version_does_not_replace_pinned_cycle_rule(): void
    {
        $plan = $this->plan($this->profile());
        $first = $this->version($plan, ['interval_km' => '5000.000']);
        $baseline = $this->service($plan);
        $cycle = $this->cycle($first, $baseline);
        $next = $this->version($plan, ['effective_from' => '2027-02-01', 'interval_km' => '10000.000']);
        $this->assertSame($next->id, $plan->versions()->firstOrFail()->id);
        $this->assertSame($first->id, $cycle->fresh()->version->id);
        $this->assertSame('5000.000', $cycle->fresh()->version->interval_km);
        $this->assertSame($baseline->id, $cycle->baseline->id);
        $this->assertSame($cycle->id, $plan->openCycle()->sole()->id);
        $this->assertSame($cycle->id, $first->cycles()->sole()->id);
    }

    public function test_single_open_cycle_and_successor_can_use_closing_record(): void
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        $first = $this->service($plan);
        $cycle = $this->cycle($version, $first);
        $next = $this->service($plan, ['service_date' => '2027-02-04', 'odometer_km' => '50500.000', 'verified_at' => '2027-02-05 01:00:00', 'created_at' => '2027-02-05 01:00:00']);
        $this->assertMysqlError([1062], fn () => $this->cycle($version, $next));
        $this->close($cycle, $next);
        $successor = $this->cycle($version, $next, ['opened_at' => '2027-02-05 01:00:00']);
        $this->assertNull($cycle->fresh()->open_slot);
        $this->assertSame($next->id, $cycle->fresh()->closingService->id);
        $this->assertSame($successor->id, $plan->openCycle()->sole()->id);
        $this->assertSame($next->id, $successor->baseline->id);
        $this->assertMysqlError([1062], fn () => $this->cycle($version, $first, [
            'open_slot' => null, 'closing_service_id' => $this->service($plan)->id, 'closed_at' => '2027-02-05 01:00:00',
        ]));
        $other = $this->plan($plan->vehicleProfile, 'brake_inspection');
        $this->cycle($this->version($other), $this->service($other));
        $this->assertDatabaseCount('maintenance_service_cycles', 3);
    }

    public function test_composite_foreign_keys_reject_cross_plan_evidence_and_version(): void
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        $baseline = $this->service($plan);
        $other = $this->plan($plan->vehicleProfile, 'other_service');
        $otherVersion = $this->version($other);
        $otherService = $this->service($other);
        $this->assertMysqlError([1452], fn () => $this->cycle($version, $otherService));
        $this->assertMysqlError([1452], fn () => $this->cycle($version, $baseline, ['plan_version_id' => $otherVersion->id]));
        $this->assertMysqlError([1452], fn () => $this->cycle($version, $baseline, [
            'open_slot' => null, 'closing_service_id' => $otherService->id, 'closed_at' => '2027-02-05 01:00:00',
        ]));
        $this->assertDatabaseCount('maintenance_service_cycles', 0);
    }

    public function test_cycle_state_and_verification_constraints(): void
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        $first = $this->service($plan);
        $next = $this->service($plan);
        foreach ([
            ['open_slot' => null],
            ['open_slot' => 0],
            ['closing_service_id' => $next->id],
            ['closed_at' => '2027-02-05 01:00:00'],
            ['open_slot' => null, 'closing_service_id' => $first->id, 'closed_at' => '2027-02-05 01:00:00'],
            ['open_slot' => null, 'closing_service_id' => $next->id, 'closed_at' => '2027-01-01 01:00:00'],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->cycle($version, $first, $invalid));
        }
        foreach ([
            ['source' => 'unverified'],
            ['odometer_km' => -1],
            ['hourmeter_hours' => -1],
            ['notes' => '   '],
            ['evidence_reference' => '   '],
            ['verified_at' => '2027-02-06 01:00:00'],
        ] as $invalid) {
            $this->assertMysqlError([3819, 4025], fn () => $this->service($plan, $invalid));
        }
    }

    public function test_meter_reference_requires_snapshot_and_preserves_record_link(): void
    {
        $plan = $this->plan($this->profile());
        $reading = DB::table('maintenance_meter_readings')->insertGetId([
            'vehicle_profile_id' => $plan->vehicle_profile_id,
            'meter_type' => 'odometer_km', 'reading_value' => '40000.125',
            'measured_at' => '2027-01-05 00:00:00', 'recorded_by' => $plan->created_by,
            'source' => 'manual', 'created_at' => '2027-01-05 00:01:00', 'updated_at' => '2027-01-05 00:01:00',
        ]);
        $this->assertMysqlError([3819, 4025], fn () => $this->service($plan, ['odometer_reading_id' => $reading, 'odometer_km' => null]));
        $row = $this->service($plan, ['odometer_reading_id' => $reading]);
        $this->assertSame($reading, $row->odometerReading->id);
        // Simulate correction at schema level; service snapshot must remain unchanged.
        DB::table('maintenance_meter_readings')->where('id', $reading)->update(['reading_value' => '40001.000']);
        $this->assertSame('40000.125', $row->fresh()->odometer_km);
        $this->assertSame('40001.000', $row->fresh()->odometerReading->reading_value);
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_meter_readings')->where('id', $reading)->delete());
    }

    public function test_model_guards_foreign_keys_and_rollback_protect_history(): void
    {
        $plan = $this->plan($this->profile());
        $version = $this->version($plan);
        $first = $this->service($plan);
        $cycle = $this->cycle($version, $first);
        $next = $this->service($plan);
        foreach ([
            fn () => $first->forceFill(['odometer_km' => '1.000'])->save(),
            fn () => $first->delete(),
            fn () => $cycle->forceFill(['plan_version_id' => $version->id + 1])->save(),
            fn () => $cycle->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected history guard.');
            } catch (\LogicException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $cycle = $cycle->fresh();
        $this->close($cycle, $next);
        try {
            $cycle->forceFill(['open_slot' => 1, 'closing_service_id' => null, 'closed_at' => null])->save();
            $this->fail('Expected reopen refusal.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('ditutup sekali', $exception->getMessage());
        }
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_service_records')->where('id', $first->id)->delete());
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_plan_versions')->where('id', $version->id)->delete());
        $migration = require database_path('migrations/2026_12_10_090007_create_maintenance_service_cycle_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_service_cycles'));
        $this->assertTrue(Schema::hasTable('maintenance_service_records'));
        $this->assertNull($cycle->fresh()->open_slot);
    }
}
