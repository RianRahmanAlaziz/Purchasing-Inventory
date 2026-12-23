<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SubmitServiceEvidence;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenanceServiceSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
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

final class SubmitServiceEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.view', 'maintenance.services.submit'];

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

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(bool $allowed = true, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        $this->maintenanceAllCompaniesFixture($user);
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

    public function test_submission_records_authenticated_maker_without_creating_verified_service_or_cycle(): void
    {
        [$plan, $version, , $data] = $this->fixture();
        $actor = $this->actor();
        $result = app(SubmitServiceEvidence::class)->submit($plan->id, $data, $actor);
        $row = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame($actor->id, $row->submitter->id);
        $this->assertSame($version->id, $row->expectedVersion->id);
        $this->assertNull($row->expectedCycle);
        $this->assertSame('50500.000', $row->odometer_km);
        $this->assertSame('2027-02-04', $row->service_date->toDateString());
        $this->assertSame($row->id, $plan->serviceSubmissions()->sole()->id);
        $this->assertArrayNotHasKey('idempotency_key', $row->toArray());
        $this->assertDatabaseCount('maintenance_service_records', 0);
        $this->assertDatabaseCount('maintenance_service_cycles', 0);
    }

    public function test_active_cycle_and_pinned_rule_are_unchanged_when_candidate_submitted(): void
    {
        [$plan, $version, $cycle, $data] = $this->fixture(true);
        $new = $this->version($plan, ['effective_from' => '2027-02-01', 'interval_km' => '5000.000']);
        $data['expected_version_id'] = $new->id;
        $row = app(SubmitServiceEvidence::class)->submit($plan->id, $data, $this->actor())['row'];
        $this->assertSame($cycle->id, $row->expectedCycle->id);
        $this->assertSame($new->id, $row->expectedVersion->id);
        $this->assertSame($version->id, $cycle->fresh()->version->id);
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
    }

    public function test_missing_permission_inactive_actor_and_missing_global_manage_are_forbidden(): void
    {
        [$plan, , , $data] = $this->fixture();
        $partial = $this->actor();
        $partial->revokePermissionTo('maintenance.vehicles.manage-all-companies');
        foreach ([$this->actor(false), $this->actor(true, false), $partial] as $actor) {
            $this->assertRejected(AuthorizationException::class, fn () => app(SubmitServiceEvidence::class)->submit($plan->id, $data, $actor));
        }
        $this->assertDatabaseCount('maintenance_service_submissions', 0);
    }

    public function test_client_cannot_spoof_verifier_maker_or_service_status(): void
    {
        [$plan, , , $data] = $this->fixture();
        $actor = $this->actor();
        foreach (['verified_by', 'submitted_by', 'status', 'created_at'] as $field) {
            $this->assertRejected(ValidationException::class, fn () => app(SubmitServiceEvidence::class)->submit($plan->id, array_replace($data, [$field => $actor->id]), $actor));
        }
        $this->assertDatabaseCount('maintenance_service_submissions', 0);
    }

    public function test_stale_version_or_cycle_and_inactive_asset_are_rejected(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $actor = $this->actor();
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => app(SubmitServiceEvidence::class)->submit($plan->id, array_replace($data, ['expected_cycle_id' => null]), $actor));
        $new = $this->version($plan, ['effective_from' => '2027-02-01']);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => app(SubmitServiceEvidence::class)->submit($plan->id, $data, $actor));
        DB::table('maintenance_assets')->where('id', $plan->vehicleProfile->asset_id)->update(['is_active' => false]);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => app(SubmitServiceEvidence::class)->submit($plan->id, array_replace($data, ['expected_version_id' => $new->id]), $actor));
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_submissions', 0);
    }

    public function test_future_date_same_day_baseline_reset_and_initial_source_on_open_cycle_are_rejected(): void
    {
        [$plan, , , $data] = $this->fixture(true);
        $actor = $this->actor();
        $action = app(SubmitServiceEvidence::class);
        $this->assertRejected(ValidationException::class, fn () => $action->submit($plan->id, array_replace($data, ['service_date' => '2027-02-11']), $actor));
        foreach ([['service_date' => '2027-01-05'], ['source' => 'commissioning'], ['source' => 'historical_service'], ['odometer_km' => '39999.999']] as $invalid) {
            $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->submit($plan->id, array_replace($data, $invalid), $actor));
        }
        $this->assertDatabaseCount('maintenance_service_submissions', 0);
    }

    public function test_meter_reference_must_match_profile_type_date_and_snapshot(): void
    {
        [$plan, , , $data] = $this->fixture();
        [$other] = $this->fixture();
        $wrong = $this->reading($other);
        $wrongType = $this->reading($plan, type: 'hourmeter_hours');
        $wrongDate = $this->reading($plan, '2027-02-03 01:00:00');
        $valid = $this->reading($plan);
        $actor = $this->actor();
        $action = app(SubmitServiceEvidence::class);
        foreach ([$wrong, $wrongType, $wrongDate] as $id) {
            $this->assertRejected(ValidationException::class, fn () => $action->submit($plan->id, array_replace($data, ['odometer_reading_id' => $id]), $actor));
        }
        $this->assertRejected(ValidationException::class, fn () => $action->submit($plan->id, array_replace($data, ['odometer_reading_id' => $valid, 'odometer_km' => '50500.001']), $actor));
        $row = $action->submit($plan->id, array_replace($data, ['odometer_reading_id' => $valid]), $actor)['row'];
        $this->assertSame($valid, $row->odometerReading->id);
        DB::table('maintenance_meter_readings')->where('id', $valid)->update(['reading_value' => '50501.000']);
        $this->assertSame('50500.000', $row->fresh()->odometer_km);
        $this->assertDatabaseCount('maintenance_service_records', 0);
    }

    public function test_missing_meter_is_explicit_and_unsupported_or_invalid_decimal_is_rejected(): void
    {
        [$plan, , , $data] = $this->fixture();
        $actor = $this->actor();
        $action = app(SubmitServiceEvidence::class);
        foreach ([['odometer_km' => '1.0001'], ['odometer_km' => '-1'], ['odometer_km' => 1.25], ['hourmeter_hours' => '12']] as $invalid) {
            $this->assertRejected(ValidationException::class, fn () => $action->submit($plan->id, array_replace($data, $invalid), $actor));
        }
        $row = $action->submit($plan->id, array_replace($data, ['odometer_km' => null]), $actor)['row'];
        $this->assertNull($row->odometer_km);
        $this->assertNull($row->hourmeter_hours);
        $this->assertDatabaseCount('maintenance_service_records', 0);
    }

    public function test_replay_is_canonical_and_reauthorized_with_global_key_conflicts(): void
    {
        [$plan, , , $data] = $this->fixture();
        [$other, $otherVersion] = $this->fixture();
        $actor = $this->actor();
        $action = app(SubmitServiceEvidence::class);
        $first = $action->submit($plan->id, $data, $actor);
        $this->version($plan, ['effective_from' => '2027-02-01']);
        $replay = $action->submit($plan->id, array_replace($data, ['odometer_km' => '50500']), $actor);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['row']->id, $replay['row']->id);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->submit($plan->id, array_replace($data, ['notes' => 'Different evidence']), $actor));
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->submit($plan->id, $data, $this->actor()));
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->submit($other->id, array_replace($data, ['expected_version_id' => $otherVersion->id]), $actor));
        $actor->revokePermissionTo('maintenance.services.submit');
        $this->assertRejected(AuthorizationException::class, fn () => $action->submit($plan->id, $data, $actor->fresh()));
        $this->assertDatabaseCount('maintenance_service_submissions', 1);
    }

    public function test_submission_history_guards_and_composite_fk(): void
    {
        [$plan, , , $data] = $this->fixture();
        [, $otherVersion, $otherCycle] = $this->fixture(true);
        $row = app(SubmitServiceEvidence::class)->submit($plan->id, $data, $this->actor())['row'];
        $this->assertRejected(\LogicException::class, fn () => $row->forceFill(['notes' => 'altered'])->save());
        $this->assertRejected(\LogicException::class, fn () => $row->delete());
        $this->assertMysqlError([1452], fn () => DB::table('maintenance_service_submissions')->where('id', $row->id)->update(['expected_version_id' => $otherVersion->id]));
        $this->assertMysqlError([1452], fn () => DB::table('maintenance_service_submissions')->where('id', $row->id)->update(['expected_cycle_id' => $otherCycle->id, 'source' => 'verified_service']));
        $migration = require database_path('migrations/2026_12_10_090008_create_maintenance_service_submissions_table.php');
        $this->assertRejected(\RuntimeException::class, fn () => $migration->down());
        $this->assertSame($data['notes'], $row->fresh()->notes);
        $this->assertTrue(Schema::hasTable('maintenance_service_submissions'));
    }
}
