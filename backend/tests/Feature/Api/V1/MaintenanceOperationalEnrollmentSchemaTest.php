<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalEnrollment;
use App\Domain\Maintenance\Models\MaintenanceVehiclePicAssignment;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceOperationalEnrollmentSchemaTest extends TestCase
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
        $company = Company::query()->create(['name' => 'PT Enrollment '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'ENROLL-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Enrollment';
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

    private function calendar(MaintenanceVehicleProfile $profile): MaintenanceOperationalCalendar
    {
        $calendar = new MaintenanceOperationalCalendar();
        $calendar->company_id = $profile->asset->company_id;
        $calendar->created_by = $profile->created_by;
        $calendar->created_at = now();
        $calendar->save();

        return $calendar;
    }

    private function enroll(MaintenanceVehicleProfile $profile, MaintenanceOperationalCalendar $calendar, string $date = '2027-01-01', bool $eligible = true): MaintenanceOperationalEnrollment
    {
        $row = new MaintenanceOperationalEnrollment();
        $row->vehicle_profile_id = $profile->id;
        $row->calendar_id = $calendar->id;
        $row->effective_from = $date;
        $row->eligible = $eligible;
        $row->changed_by = $profile->created_by;
        $row->reason = 'Fixture enrollment, bukan aktivasi resmi.';
        $row->created_at = now();
        $row->save();

        return $row;
    }

    private function assign(MaintenanceVehicleProfile $profile, ?int $userId, string $date = '2027-01-01'): MaintenanceVehiclePicAssignment
    {
        $row = new MaintenanceVehiclePicAssignment();
        $row->vehicle_profile_id = $profile->id;
        $row->user_id = $userId;
        $row->effective_from = $date;
        $row->changed_by = $profile->created_by;
        $row->reason = 'Fixture histori penugasan PIC.';
        $row->created_at = now();
        $row->save();

        return $row;
    }

    private function assertMysqlError(int $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertSame($code, (int) ($exception->errorInfo[1] ?? 0));
        }
    }

    public function test_tables_and_guarded_models_exist_without_automatic_enrollment(): void
    {
        foreach ([MaintenanceOperationalEnrollment::class, MaintenanceVehiclePicAssignment::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
        }
        $profile = $this->profile();
        $this->assertCount(0, $profile->operationalEnrollments);
        $this->assertCount(0, $profile->picAssignments);
    }

    public function test_enrollment_history_relations_and_effective_dates(): void
    {
        $profile = $this->profile();
        $calendar = $this->calendar($profile);
        $first = $this->enroll($profile, $calendar);
        $next = $this->enroll($profile, $calendar, '2027-02-01', false);

        $this->assertTrue($first->fresh()->eligible);
        $this->assertFalse($next->fresh()->eligible);
        $this->assertSame('2027-02-01', $next->fresh()->effective_from->toDateString());
        $this->assertSame([$next->id, $first->id], $profile->operationalEnrollments()->pluck('id')->all());
        $this->assertSame($first->id, $calendar->enrollments()->whereDate('effective_from', '2027-01-01')->sole()->id);
        $this->assertSame($calendar->id, $first->calendar->id);
        $this->assertSame($profile->id, $first->vehicleProfile->id);
        $this->assertSame($profile->created_by, $first->actor->id);
    }

    public function test_pic_reassignment_and_explicit_unassignment_preserve_history(): void
    {
        $profile = $this->profile();
        $firstPic = User::factory()->create(['is_active' => true]);
        $secondPic = User::factory()->create(['is_active' => true]);
        $first = $this->assign($profile, $firstPic->id);
        $second = $this->assign($profile, $secondPic->id, '2027-02-01');
        $third = $this->assign($profile, null, '2027-03-01');

        $this->assertSame($firstPic->id, $first->fresh()->pic->id);
        $this->assertSame($secondPic->id, $second->fresh()->pic->id);
        $this->assertNull($third->fresh()->pic);
        $this->assertNull($third->fresh()->user_id);
        $this->assertSame([$third->id, $second->id, $first->id], $profile->picAssignments()->pluck('id')->all());
        $this->assertSame($profile->id, $third->vehicleProfile->id);
        $this->assertSame($profile->created_by, $third->actor->id);
        $this->assertSame('2027-03-01', $third->effective_from->toDateString());
        $this->assertCount(0, $firstPic->roles);
        $this->assertCount(0, $firstPic->permissions);
    }

    public function test_enrollment_date_is_unique_per_profile(): void
    {
        $profile = $this->profile();
        $calendar = $this->calendar($profile);
        $this->enroll($profile, $calendar);
        $this->assertMysqlError(1062, fn () => $this->enroll($profile, $calendar, eligible: false));
        $other = $this->profile();
        $this->enroll($other, $this->calendar($other));
        $this->assertDatabaseCount('maintenance_operational_enrollments', 2);
    }

    public function test_pic_effective_date_is_unique_even_when_unassigned(): void
    {
        $profile = $this->profile();
        $this->assign($profile, null);
        $this->assertMysqlError(1062, fn () => $this->assign($profile, null));
        $this->assertMysqlError(1062, fn () => $this->assign($profile, $profile->created_by));
        $this->assign($this->profile(), null);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 2);
    }

    public function test_foreign_keys_reject_missing_calendar_and_pic(): void
    {
        $profile = $this->profile();
        $calendar = $this->calendar($profile);
        $missingCalendar = new MaintenanceOperationalCalendar();
        $missingCalendar->id = $calendar->id + 1000000;
        $this->assertMysqlError(1452, fn () => $this->enroll($profile, $missingCalendar));
        $this->assertMysqlError(1452, fn () => $this->assign($profile, $profile->created_by + 1000000));
        $this->assertDatabaseCount('maintenance_operational_enrollments', 0);
        $this->assertDatabaseCount('maintenance_vehicle_pic_assignments', 0);
    }

    public function test_foreign_keys_preserve_profile_calendar_and_pic_actor_history(): void
    {
        $profile = $this->profile();
        $calendar = $this->calendar($profile);
        $enrollment = $this->enroll($profile, $calendar);
        $pic = User::factory()->create(['is_active' => true]);
        $assignment = $this->assign($profile, $pic->id);

        $this->assertMysqlError(1451, fn () => $profile->delete());
        $this->assertMysqlError(1451, fn () => $calendar->delete());
        $this->assertMysqlError(1451, fn () => DB::table('users')->where('id', $pic->id)->delete());
        $actor = User::factory()->create();
        $enrollment->changed_by = $actor->id;
        $enrollment->save();
        $this->assertMysqlError(1451, fn () => DB::table('users')->where('id', $actor->id)->delete());

        $pic->is_active = false;
        $pic->save();
        $this->assertFalse($assignment->fresh()->pic->is_active);
        $this->assertSame($pic->id, $assignment->fresh()->user_id);
    }

    public function test_rollback_refuses_history_before_any_ddl_and_inventory_is_unchanged(): void
    {
        $tables = ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances'];
        $before = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $profile = $this->profile();
        $enrollment = $this->enroll($profile, $this->calendar($profile));
        $assignment = $this->assign($profile, null);

        $migration = require database_path('migrations/2026_12_10_090002_create_maintenance_operational_enrollment_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must reject existing history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_operational_enrollments'));
        $this->assertTrue(Schema::hasTable('maintenance_vehicle_pic_assignments'));
        $this->assertDatabaseHas('maintenance_operational_enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseHas('maintenance_vehicle_pic_assignments', ['id' => $assignment->id]);
        $this->assertSame($before, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }
}
