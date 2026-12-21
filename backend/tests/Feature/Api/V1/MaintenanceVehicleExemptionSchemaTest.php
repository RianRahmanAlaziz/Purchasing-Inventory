<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemptionEvent;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceVehicleExemptionSchemaTest extends TestCase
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
        $company = Company::query()->create(['name' => 'PT Exemption '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'EXEMPT-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Exemption';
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

    private function exemption(MaintenanceVehicleProfile $profile, array $overrides = []): MaintenanceVehicleExemption
    {
        $row = new MaintenanceVehicleExemption();
        foreach (array_replace([
            'vehicle_profile_id' => $profile->id,
            'from_date' => '2027-01-04',
            'to_date' => '2027-01-06',
            'reason' => 'Kendaraan sedang servis; fixture schema.',
            'requested_by' => $profile->created_by,
            'requested_at' => now(),
        ], $overrides) as $key => $value) {
            $row->setAttribute($key, $value);
        }
        $row->save();

        return $row->refresh();
    }

    private function event(MaintenanceVehicleExemption $row, string $action = 'requested', ?int $actor = null, ?array $before = null): MaintenanceVehicleExemptionEvent
    {
        $event = new MaintenanceVehicleExemptionEvent();
        $event->exemption_id = $row->id;
        $event->actor_id = $actor ?? $row->requested_by;
        $event->action = $action;
        $event->before_payload = $before;
        $event->after_payload = ['status' => $row->status];
        $event->reason = 'Fixture audit pengecualian.';
        $event->created_at = now();
        $event->save();

        return $event;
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

    public function test_tables_and_guarded_models_exist_without_auto_exemption(): void
    {
        foreach ([MaintenanceVehicleExemption::class, MaintenanceVehicleExemptionEvent::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()), $class);
            $this->assertSame(['*'], $model->getGuarded());
        }
        $this->assertCount(0, $this->profile()->exemptions);
    }

    public function test_request_defaults_and_profile_requester_relations(): void
    {
        $profile = $this->profile();
        $request = $this->exemption($profile);
        $this->assertSame(MaintenanceVehicleExemption::STATUS_REQUESTED, $request->status);
        $this->assertSame('2027-01-04', $request->from_date->toDateString());
        $this->assertSame('2027-01-06', $request->to_date->toDateString());
        $this->assertNotNull($request->requested_at);
        $this->assertNull($request->decided_at);
        $this->assertNull($request->decider);
        $this->assertNull($request->decision_reason);
        $this->assertSame($profile->id, $request->vehicleProfile->id);
        $this->assertSame($profile->created_by, $request->requester->id);
        $this->assertSame($request->id, $profile->exemptions()->sole()->id);
    }

    public function test_decision_and_audit_relations_preserve_request_snapshot(): void
    {
        $request = $this->exemption($this->profile());
        $first = $this->event($request);
        $decider = User::factory()->create(['is_active' => true]);
        // Direct fixture write only; C2 will enforce authorized transitions.
        $request->status = MaintenanceVehicleExemption::STATUS_APPROVED;
        $request->decided_by = $decider->id;
        $request->decided_at = now();
        $request->decision_reason = 'Fixture keputusan oleh petugas berbeda.';
        $request->save();
        $second = $this->event($request, 'approved', $decider->id, ['status' => 'requested']);

        $this->assertSame($decider->id, $request->fresh()->decider->id);
        $this->assertNotNull($request->fresh()->decided_at);
        $this->assertSame(['status' => 'requested'], $first->fresh()->after_payload);
        $this->assertNull($first->fresh()->before_payload);
        $this->assertSame(['status' => 'requested'], $second->fresh()->before_payload);
        $this->assertSame(['status' => 'approved'], $second->fresh()->after_payload);
        $this->assertSame($decider->id, $second->actor->id);
        $this->assertSame($request->id, $second->exemption->id);
        $this->assertSame([$first->id, $second->id], $request->events()->pluck('id')->all());
    }

    public function test_date_range_check_allows_one_day_and_rejects_inverted_range(): void
    {
        $profile = $this->profile();
        $sameDay = $this->exemption($profile, ['to_date' => '2027-01-04']);
        $this->assertSame($sameDay->from_date->toDateString(), $sameDay->to_date->toDateString());
        // MySQL 8 check violation 3819; MariaDB check violation 4025.
        $this->assertMysqlError([3819, 4025], fn () => $this->exemption($profile, ['to_date' => '2027-01-03']));
    }

    public function test_status_check_accepts_defined_statuses_and_rejects_unknown_status(): void
    {
        $profile = $this->profile();
        $decider = User::factory()->create();
        $rejected = $this->exemption($profile, [
            'status' => MaintenanceVehicleExemption::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => 'Fixture penolakan permohonan.',
        ]);
        $this->assertSame('rejected', $rejected->status);
        $this->assertMysqlError([3819, 4025], fn () => $this->exemption($profile, ['status' => 'cancelled']));
    }

    public function test_foreign_keys_reject_missing_profile_and_actors(): void
    {
        $profile = $this->profile();
        $this->assertMysqlError([1452], fn () => $this->exemption($profile, ['vehicle_profile_id' => $profile->id + 1000000]));
        $this->assertMysqlError([1452], fn () => $this->exemption($profile, ['requested_by' => $profile->created_by + 1000000]));
        $this->assertMysqlError([1452], fn () => $this->exemption($profile, ['decided_by' => $profile->created_by + 1000000]));
        $request = $this->exemption($profile);
        $this->assertMysqlError([1452], fn () => $this->event($request, actor: $profile->created_by + 1000000));
    }

    public function test_restrictive_foreign_keys_preserve_request_and_audit_history(): void
    {
        $profile = $this->profile();
        $requester = User::factory()->create();
        $decider = User::factory()->create();
        $auditor = User::factory()->create();
        $request = $this->exemption($profile, [
            'requested_by' => $requester->id,
            'status' => 'approved',
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => 'Fixture persetujuan.',
        ]);
        $audit = $this->event($request, 'approved', $auditor->id, ['status' => 'requested']);
        $this->assertMysqlError([1451], fn () => $profile->delete());
        $this->assertMysqlError([1451], fn () => $request->delete());
        foreach ([$requester, $decider, $auditor] as $user) {
            $this->assertMysqlError([1451], fn () => DB::table('users')->where('id', $user->id)->delete());
        }
        $this->assertDatabaseHas('maintenance_vehicle_exemption_events', ['id' => $audit->id]);
    }

    public function test_rollback_refuses_history_and_does_not_mutate_other_modules(): void
    {
        $tables = ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances',
            'maintenance_meter_readings', 'maintenance_meter_reading_events',
            'maintenance_operational_enrollments', 'maintenance_vehicle_pic_assignments'];
        $before = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $request = $this->exemption($this->profile());
        $audit = $this->event($request);

        $migration = require database_path('migrations/2026_12_10_090003_create_maintenance_vehicle_exemption_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must reject existing history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_vehicle_exemptions'));
        $this->assertTrue(Schema::hasTable('maintenance_vehicle_exemption_events'));
        $this->assertDatabaseHas('maintenance_vehicle_exemptions', ['id' => $request->id]);
        $this->assertDatabaseHas('maintenance_vehicle_exemption_events', ['id' => $audit->id]);
        $this->assertSame($before, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }
}
