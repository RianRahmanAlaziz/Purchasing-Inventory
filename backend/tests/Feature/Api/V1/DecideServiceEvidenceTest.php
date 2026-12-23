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

final class DecideServiceEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies', 'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies', 'maintenance.meters.view', 'maintenance.services.submit', 'maintenance.services.decide'];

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

    private const REASON = ['reason' => 'Evidence reviewed by independent officer.'];

    private function submit(MaintenancePlan $plan, array $data, ?User $maker = null): MaintenanceServiceSubmission
    {
        return app(SubmitServiceEvidence::class)->submit($plan->id, $data, $maker ?? $this->actor())['row'];
    }

    public function test_initial_approval_creates_verified_record_and_first_cycle(): void
    {
        [$plan, $version, , $data] = $this->fixture();
        $submission = $this->submit($plan, $data);
        $verifier = $this->actor();
        $verifier->revokePermissionTo('maintenance.services.submit');
        $result = app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $verifier);
        $row = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame('approved', $row->decision);
        $this->assertSame($verifier->id, $row->verifier->id);
        $this->assertSame($submission->submitted_by, $row->serviceRecord->recorded_by);
        $this->assertSame($verifier->id, $row->serviceRecord->verified_by);
        $this->assertSame('50500.000', $row->serviceRecord->odometer_km);
        $this->assertSame($version->id, $row->successorCycle->plan_version_id);
        $this->assertSame($row->service_record_id, $row->successorCycle->baseline_service_id);
        $this->assertSame($row->id, $submission->decision()->sole()->id);
        $this->assertNull($row->previous_due);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
    }

    public function test_approval_atomically_closes_old_cycle_and_pins_new_version_with_previous_due(): void
    {
        [$plan, $version, $cycle, $data] = $this->fixture(true);
        $new = $this->version($plan, ['effective_from' => '2027-02-01', 'interval_km' => '5000.000']);
        $submission = $this->submit($plan, array_replace($data, ['expected_version_id' => $new->id]));
        $row = app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $this->actor())['row'];
        $old = $cycle->fresh();
        $this->assertNull($old->open_slot);
        $this->assertSame($version->id, $old->plan_version_id);
        $this->assertSame($row->service_record_id, $old->closing_service_id);
        $this->assertSame($row->service_record_id, $row->successorCycle->baseline_service_id);
        $this->assertSame($new->id, $row->successorCycle->plan_version_id);
        $this->assertSame($row->successor_cycle_id, $plan->openCycle()->sole()->id);
        $this->assertSame('overdue', $row->previous_due['assessment']['status']);
        $this->assertSame('50000.125', $row->previous_due['assessment']['triggers']['odometer_km']['target']);
        $this->assertSame('-499.875', $row->previous_due['assessment']['triggers']['odometer_km']['remaining_meter']);
        $this->assertSame('2027-02-04', $row->previous_due['assessment']['as_of_date']);
        $this->assertDatabaseCount('maintenance_service_records', 2);
        $this->assertDatabaseCount('maintenance_service_cycles', 2);
    }

    public function test_rejection_is_final_and_preserves_old_cycle_even_if_stale(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $submission = $this->submit($plan, $data);
        $this->version($plan, ['effective_from' => '2027-02-01']);
        $verifier = $this->actor();
        $action = app(DecideServiceEvidence::class);
        $row = $action->decide($submission->id, false, self::REASON, $verifier)['row'];
        $this->assertSame('rejected', $row->decision);
        $this->assertNull($row->service_record_id);
        $this->assertNull($row->successor_cycle_id);
        $this->assertNull($row->previous_due);
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertTrue($action->decide($submission->id, false, self::REASON, $verifier)['replayed']);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, self::REASON, $verifier));
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
    }

    public function test_self_verification_inactive_and_missing_permissions_are_forbidden(): void
    {
        [$plan, , , $data] = $this->fixture();
        $maker = $this->actor();
        $submission = $this->submit($plan, $data, $maker);
        $partial = $this->actor();
        $partial->revokePermissionTo('maintenance.services.decide');
        $scope = $this->actor();
        $scope->revokePermissionTo('maintenance.vehicles.manage-all-companies');
        foreach ([$maker, $this->actor(false), $this->actor(true, false), $partial, $scope] as $actor) {
            $this->assertRejected(AuthorizationException::class, fn () => app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $actor));
        }
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
    }

    public function test_replay_returns_same_final_record_and_reauthorizes(): void
    {
        [$plan, , , $data] = $this->fixture();
        $submission = $this->submit($plan, $data);
        $actor = $this->actor();
        $action = app(DecideServiceEvidence::class);
        $first = $action->decide($submission->id, true, self::REASON, $actor)['row'];
        $repeat = $action->decide($submission->id, true, ['reason' => ' '.self::REASON['reason'].' '], $actor);
        $this->assertTrue($repeat['replayed']);
        $this->assertSame($first->id, $repeat['row']->id);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, ['reason' => 'Different decision reason.'], $actor));
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, self::REASON, $this->actor()));
        $actor->revokePermissionTo('maintenance.services.decide');
        $this->assertRejected(AuthorizationException::class, fn () => $action->decide($submission->id, true, self::REASON, $actor->fresh()));
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
    }

    public function test_competing_submissions_cannot_reset_the_same_cycle_twice(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $first = $this->submit($plan, $data);
        $second = $this->submit($plan, array_replace($data, ['idempotency_key' => (string) Str::uuid()]));
        $verifier = $this->actor();
        $action = app(DecideServiceEvidence::class);
        $row = $action->decide($first->id, true, self::REASON, $verifier)['row'];
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($second->id, true, self::REASON, $verifier));
        $this->assertSame($row->successor_cycle_id, $plan->openCycle()->sole()->id);
        $this->assertNull($cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
        $this->assertDatabaseCount('maintenance_service_records', 2);
        $this->assertDatabaseCount('maintenance_service_cycles', 2);
    }

    public function test_stale_version_and_inactive_asset_block_approval(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $submission = $this->submit($plan, $data);
        $new = $this->version($plan, ['effective_from' => '2027-02-01']);
        $actor = $this->actor();
        $action = app(DecideServiceEvidence::class);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, self::REASON, $actor));
        $second = $this->submit($plan, array_replace($data, ['expected_version_id' => $new->id, 'idempotency_key' => (string) Str::uuid()]));
        DB::table('maintenance_assets')->where('id', $plan->vehicleProfile->asset_id)->update(['is_active' => false]);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($second->id, true, self::REASON, $actor));
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
    }

    public function test_missing_meter_may_initialize_unknown_but_cannot_erase_active_obligation(): void
    {
        [$plan, , , $data] = $this->fixture();
        $submission = $this->submit($plan, array_replace($data, ['odometer_km' => null]));
        $row = app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $this->actor())['row'];
        $this->assertNull($row->serviceRecord->odometer_km);
        $this->assertSame(1, $row->successorCycle->open_slot);
        [$other, , $cycle, $otherData] = $this->fixture(true);
        $pending = $this->submit($other, array_replace($otherData, ['odometer_km' => null]));
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => app(DecideServiceEvidence::class)->decide($pending->id, true, self::REASON, $this->actor()));
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
    }

    public function test_correction_after_submission_and_inconsistent_manual_snapshot_block_approval(): void
    {
        [$plan, , , $data] = $this->fixture();
        $reading = $this->reading($plan);
        $submission = $this->submit($plan, array_replace($data, ['odometer_reading_id' => $reading]));
        DB::table('maintenance_meter_readings')->where('id', $reading)->update(['reading_value' => '50501.000']);
        $action = app(DecideServiceEvidence::class);
        $verifier = $this->actor();
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, self::REASON, $verifier));

        [$other, , , $otherData] = $this->fixture();
        $pending = $this->submit($other, $otherData);
        $before = $this->reading($other, '2027-02-03 01:00:00');
        DB::table('maintenance_meter_readings')->where('id', $before)->update(['reading_value' => '51000.000']);
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($pending->id, true, self::REASON, $verifier));
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
        $this->assertDatabaseCount('maintenance_service_records', 0);
    }

    public function test_commissioning_and_client_supplied_verification_fields_are_rejected(): void
    {
        [$plan, , , $data] = $this->fixture();
        $submission = $this->submit($plan, array_replace($data, ['source' => 'commissioning']));
        $action = app(DecideServiceEvidence::class);
        $verifier = $this->actor();
        $this->assertRejected(ValidationException::class, fn () => $action->decide($submission->id, true, [...self::REASON, 'verified_by' => $verifier->id], $verifier));
        $this->assertRejected(ServiceEvidenceConflict::class, fn () => $action->decide($submission->id, true, self::REASON, $verifier));
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
    }

    public function test_failure_after_cycle_close_rolls_back_everything_and_retry_succeeds(): void
    {
        [$plan, , $cycle, $data] = $this->fixture(true);
        $submission = $this->submit($plan, $data);
        $actor = $this->actor();
        $event = 'eloquent.creating: '.MaintenanceServiceDecision::class;
        Event::listen($event, static function (): void {
            throw new \RuntimeException('Injected decision insert failure.');
        });
        try {
            app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $actor);
            $this->fail('Expected injected failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected decision insert failure.', $exception->getMessage());
        } finally {
            Event::forget($event);
        }
        $this->assertSame(1, $cycle->fresh()->open_slot);
        $this->assertNull($cycle->fresh()->closing_service_id);
        $this->assertDatabaseCount('maintenance_service_records', 1);
        $this->assertDatabaseCount('maintenance_service_cycles', 1);
        $this->assertDatabaseCount('maintenance_service_decisions', 0);
        $this->assertFalse(app(DecideServiceEvidence::class)->decide($submission->id, true, self::REASON, $actor)['replayed']);
        $this->assertDatabaseCount('maintenance_service_decisions', 1);
    }

    public function test_decision_guards_and_same_plan_fk_protect_audit_history(): void
    {
        [$plan, , , $data] = $this->fixture();
        $row = app(DecideServiceEvidence::class)->decide($this->submit($plan, $data)->id, true, self::REASON, $this->actor())['row'];
        [$other, , , $otherData] = $this->fixture();
        $otherSubmission = $this->submit($other, $otherData);
        $this->assertRejected(\LogicException::class, fn () => $row->forceFill(['reason' => 'Changed reason'])->save());
        $this->assertRejected(\LogicException::class, fn () => $row->delete());
        $this->assertMysqlError([1452], fn () => DB::table('maintenance_service_decisions')->where('id', $row->id)->update(['submission_id' => $otherSubmission->id]));
        $this->assertMysqlError([3819, 4025], fn () => DB::table('maintenance_service_decisions')->where('id', $row->id)->update(['decision' => 'rejected']));
        $migration = require database_path('migrations/2026_12_10_090010_create_maintenance_service_decisions_table.php');
        $this->assertRejected(\RuntimeException::class, fn () => $migration->down());
        $this->assertTrue(Schema::hasTable('maintenance_service_decisions'));
        $this->assertSame(self::REASON['reason'], $row->fresh()->reason);
    }
}
