<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendarVersion;
use App\Domain\Maintenance\Models\MaintenanceOperationalReminder;
use App\Domain\Maintenance\Models\MaintenanceVehiclePicAssignment;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceOperationalReminderSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $pic = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Reminder '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'REM-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Reminder';
        $asset->asset_type = 'vehicle';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $owner->id;
        $asset->registered_at = '2026-12-01 00:00:00';
        $asset->is_active = true;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = 'odometer_km';
        $profile->created_by = $owner->id;
        $profile->save();

        $calendar = new MaintenanceOperationalCalendar();
        $calendar->company_id = $company->id;
        $calendar->created_by = $owner->id;
        $calendar->created_at = '2026-12-01 00:00:00';
        $calendar->save();

        $version = new MaintenanceOperationalCalendarVersion();
        $version->calendar_id = $calendar->id;
        $version->effective_from = '2026-12-02';
        $version->working_days = [1, 2, 3, 4, 5, 6];
        $version->published_by = $owner->id;
        $version->published_at = '2026-12-01 00:00:00';
        $version->reason = 'Synthetic calendar fixture.';
        $version->save();

        $assignment = new MaintenanceVehiclePicAssignment();
        $assignment->vehicle_profile_id = $profile->id;
        $assignment->user_id = $pic->id;
        $assignment->effective_from = '2026-12-02';
        $assignment->changed_by = $owner->id;
        $assignment->reason = 'Synthetic PIC fixture.';
        $assignment->created_at = '2026-12-01 00:00:00';
        $assignment->save();

        return compact('profile', 'version', 'assignment', 'actor', 'pic');
    }

    private function reminder(array $fixture, array $changes = []): MaintenanceOperationalReminder
    {
        $row = new MaintenanceOperationalReminder();
        foreach (array_replace([
            'vehicle_profile_id' => $fixture['profile']->id,
            'obligation_date' => '2026-12-10',
            'calendar_version_id' => $fixture['version']->id,
            'pic_assignment_id' => $fixture['assignment']->id,
            'recipient_user_id' => $fixture['pic']->id,
            'actor_id' => $fixture['actor']->id,
            'channel' => 'phone',
            'note' => 'Synthetic manual reminder fixture.',
            'reminded_at' => '2026-12-10 09:30:00',
            'created_at' => '2026-12-10 09:30:00',
            'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', 'fixture'),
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

    public function test_table_and_guarded_model_without_automatic_reminder(): void
    {
        $model = new MaintenanceOperationalReminder();
        $this->assertTrue(Schema::hasTable($model->getTable()));
        $this->assertSame(['*'], $model->getGuarded());
        $this->assertCount(0, $this->fixture()['profile']->operationalReminders);
    }

    public function test_reminder_relations_and_snapshot_fields(): void
    {
        $fixture = $this->fixture();
        $row = $this->reminder($fixture);
        $this->assertSame('2026-12-10', $row->obligation_date->toDateString());
        $this->assertSame('2026-12-10 09:30:00', $row->reminded_at->format('Y-m-d H:i:s'));
        $this->assertSame($fixture['profile']->id, $row->vehicleProfile->id);
        $this->assertSame($fixture['version']->id, $row->calendarVersion->id);
        $this->assertSame($fixture['assignment']->id, $row->picAssignment->id);
        $this->assertSame($fixture['pic']->id, $row->recipient->id);
        $this->assertSame($fixture['actor']->id, $row->actor->id);
        $this->assertSame($row->id, $fixture['profile']->operationalReminders()->sole()->id);
        $this->assertArrayNotHasKey('idempotency_key', $row->toArray());
        $this->assertArrayNotHasKey('fingerprint', $row->toArray());
    }

    public function test_global_unique_key_and_multiple_manual_actions_with_distinct_keys(): void
    {
        $fixture = $this->fixture();
        $first = $this->reminder($fixture);
        $this->assertMysqlError([1062], fn () => $this->reminder($fixture, ['idempotency_key' => $first->idempotency_key]));
        $other = $this->fixture();
        $this->assertMysqlError([1062], fn () => $this->reminder($other, ['idempotency_key' => $first->idempotency_key]));
        $second = $this->reminder($fixture);
        $this->assertNotSame($first->idempotency_key, $second->idempotency_key);
        $this->assertSame([$second->id, $first->id], $fixture['profile']->operationalReminders()->pluck('id')->all());
    }

    public function test_check_constraints_reject_invalid_chronology_and_empty_text(): void
    {
        $fixture = $this->fixture();
        $this->assertMysqlError([3819, 4025], fn () => $this->reminder($fixture, ['reminded_at' => '2026-12-10 09:30:01']));
        $this->assertMysqlError([3819, 4025], fn () => $this->reminder($fixture, ['channel' => ' ']));
        $this->assertMysqlError([3819, 4025], fn () => $this->reminder($fixture, ['note' => ' ']));
        $this->assertCount(0, $fixture['profile']->operationalReminders);
    }

    public function test_foreign_keys_reject_missing_snapshot_references(): void
    {
        $fixture = $this->fixture();
        foreach ([
            'vehicle_profile_id' => $fixture['profile']->id,
            'calendar_version_id' => $fixture['version']->id,
            'pic_assignment_id' => $fixture['assignment']->id,
            'recipient_user_id' => $fixture['pic']->id,
            'actor_id' => $fixture['actor']->id,
        ] as $column => $id) {
            $this->assertMysqlError([1452], fn () => $this->reminder($fixture, [$column => $id + 1000000]));
        }
    }

    public function test_restrictive_foreign_keys_keep_snapshot_history(): void
    {
        $fixture = $this->fixture();
        $row = $this->reminder($fixture);
        foreach ([
            'maintenance_vehicle_profiles' => $fixture['profile']->id,
            'maintenance_operational_calendar_versions' => $fixture['version']->id,
            'maintenance_vehicle_pic_assignments' => $fixture['assignment']->id,
        ] as $table => $id) {
            $this->assertMysqlError([1451], fn () => DB::table($table)->where('id', $id)->delete());
        }
        foreach ([$fixture['actor'], $fixture['pic']] as $user) {
            $this->assertMysqlError([1451], fn () => DB::table('users')->where('id', $user->id)->delete());
        }
        $this->assertDatabaseHas('maintenance_operational_reminders', ['id' => $row->id]);
    }

    public function test_model_rejects_update_and_delete(): void
    {
        $row = $this->reminder($this->fixture());
        $original = $row->note;
        $row->note = 'Changed history.';
        try {
            $row->save();
            $this->fail('Expected update rejection.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('tidak dapat diubah', $exception->getMessage());
        }
        try {
            $row->delete();
            $this->fail('Expected delete rejection.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('tidak dapat dihapus', $exception->getMessage());
        }
        $this->assertDatabaseHas('maintenance_operational_reminders', ['id' => $row->id, 'note' => $original]);
    }

    public function test_rollback_refuses_existing_history_and_other_modules_unchanged(): void
    {
        $fixture = $this->fixture();
        $tables = ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances',
            'maintenance_meter_readings', 'maintenance_meter_reading_events',
            'maintenance_operational_enrollments', 'maintenance_vehicle_pic_assignments', 'maintenance_vehicle_exemptions'];
        $before = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $row = $this->reminder($fixture);
        $migration = require database_path('migrations/2026_12_10_090004_create_maintenance_operational_reminders_table.php');
        try {
            $migration->down();
            $this->fail('Rollback must reject existing history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('maintenance_operational_reminders'));
        $this->assertDatabaseHas('maintenance_operational_reminders', ['id' => $row->id]);
        $this->assertSame($before, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }
}
