<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\RecordOperationalReminder;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceOperationalReminder;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveDailyVehicleCompliance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Independent committed fixtures in purchasing_test only; run serially. */
final class MaintenanceReminderConcurrencyTest extends TestCase
{
    private array $fixture = [];
    private array $rolesBefore = [];
    private array $permissionsBefore = [];
    private array $inventoryBefore = [];
    private string $date;
    private string $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());

        // Use an unused synthetic year within MySQL TIMESTAMP range.
        $year = null;
        for ($candidate = 2030; $candidate <= 2036; $candidate++) {
            if (! DB::table('maintenance_national_holiday_years')->where('year', $candidate)->exists()) {
                $year = $candidate;
                break;
            }
        }
        $this->assertNotNull($year, 'No unused synthetic holiday year available.');
        $this->date = $year.'-01-05';
        $this->clock = $this->date.' 09:15:00';
        $this->travelTo(CarbonImmutable::parse($this->clock, 'UTC'));
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();
        $this->inventoryBefore = $this->inventoryCounts();

        $this->fixture = DB::transaction(function () use ($year): array {
            $names = [
                'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
                'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
                'maintenance.meters.view', 'maintenance.meters.record',
                'maintenance.operational.view', 'maintenance.reminders.record',
            ];
            $createdPermissions = [];
            foreach ($names as $name) {
                $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissions[] = (int) $permission->id;
                }
            }
            $role = Role::query()->create(['name' => 'rem_race_'.Str::lower(Str::random(16)), 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $actor = User::factory()->create(['is_active' => true]);
            $actor->assignRole($role);
        $this->maintenanceAllCompaniesFixture($actor);
            $actor->givePermissionTo($names);
            $pic = User::factory()->create(['is_active' => true]);
            $company = Company::query()->create(['name' => 'PT Reminder Race '.Str::random(12)]);
            $old = $year.'-01-01 00:00:00';
            $effective = $year.'-01-02';
            $calendar = DB::table('maintenance_operational_calendars')->insertGetId([
                'company_id' => $company->id, 'created_by' => $actor->id, 'created_at' => $old,
            ]);
            $version = DB::table('maintenance_operational_calendar_versions')->insertGetId([
                'calendar_id' => $calendar, 'effective_from' => $effective,
                'working_days' => '[1,2,3,4,5,6,7]', 'published_by' => $actor->id,
                'published_at' => $old, 'reason' => 'Synthetic race fixture.',
            ]);
            DB::table('maintenance_national_holiday_years')->insert(['year' => $year]);
            $holidaySet = DB::table('maintenance_national_holiday_sets')->insertGetId([
                'year' => $year, 'effective_from' => $effective, 'source_reference' => 'Synthetic fixture, not official holidays.',
                'verified_complete' => true, 'published_by' => $actor->id, 'published_at' => $old, 'reason' => 'Synthetic race fixture.',
            ]);
            $assets = [];
            $profiles = [];
            $assignments = [];
            foreach ([1, 2] as $sequence) {
                $asset = DB::table('maintenance_assets')->insertGetId([
                    'company_id' => $company->id, 'sequence_number' => $sequence, 'asset_code' => 'RRACE-'.Str::upper(Str::random(16)),
                    'asset_name' => 'Synthetic reminder vehicle', 'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                    'registered_by' => $actor->id, 'registered_at' => $old, 'is_active' => true, 'created_at' => $old, 'updated_at' => $old,
                ]);
                $profile = DB::table('maintenance_vehicle_profiles')->insertGetId([
                    'asset_id' => $asset, 'meter_mode' => 'odometer_km', 'created_by' => $actor->id, 'created_at' => $old, 'updated_at' => $old,
                ]);
                DB::table('maintenance_operational_enrollments')->insert([
                    'vehicle_profile_id' => $profile, 'calendar_id' => $calendar, 'effective_from' => $effective,
                    'eligible' => true, 'changed_by' => $actor->id, 'reason' => 'Synthetic enrollment.', 'created_at' => $old,
                ]);
                $assignments[] = DB::table('maintenance_vehicle_pic_assignments')->insertGetId([
                    'vehicle_profile_id' => $profile, 'user_id' => $pic->id, 'effective_from' => $effective,
                    'changed_by' => $actor->id, 'reason' => 'Synthetic assignment.', 'created_at' => $old,
                ]);
                $assets[] = $asset;
                $profiles[] = $profile;
            }

            return [
                'actor' => (int) $actor->id, 'pic' => (int) $pic->id, 'company' => (int) $company->id,
                'calendar' => $calendar, 'version' => $version, 'holiday_set' => $holidaySet, 'year' => $year,
                'assets' => $assets, 'profiles' => $profiles, 'assignments' => $assignments,
                'role' => (int) $role->id, 'created_permissions' => $createdPermissions,
            ];
        });
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixture !== []) {
                $f = $this->fixture;
                DB::transaction(function () use ($f): void {
                    DB::table('maintenance_operational_reminders')->whereIn('vehicle_profile_id', $f['profiles'])->delete();
                    $readings = DB::table('maintenance_meter_readings')->whereIn('vehicle_profile_id', $f['profiles'])->pluck('id');
                    DB::table('maintenance_meter_reading_events')->whereIn('meter_reading_id', $readings)->delete();
                    DB::table('maintenance_meter_readings')->whereIn('vehicle_profile_id', $f['profiles'])->delete();
                    DB::table('maintenance_vehicle_pic_assignments')->whereIn('vehicle_profile_id', $f['profiles'])->delete();
                    DB::table('maintenance_operational_enrollments')->whereIn('vehicle_profile_id', $f['profiles'])->delete();
                    DB::table('maintenance_vehicle_profiles')->whereIn('id', $f['profiles'])->delete();
                    DB::table('maintenance_assets')->whereIn('id', $f['assets'])->delete();
                    DB::table('maintenance_operational_calendar_versions')->where('id', $f['version'])->delete();
                    DB::table('maintenance_operational_calendars')->where('id', $f['calendar'])->delete();
                    DB::table('maintenance_national_holidays')->where('holiday_set_id', $f['holiday_set'])->delete();
                    DB::table('maintenance_national_holiday_sets')->where('id', $f['holiday_set'])->delete();
                    DB::table('maintenance_national_holiday_years')->where('year', $f['year'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    foreach ([$f['actor'], $f['pic']] as $id) {
                        $actor = User::query()->findOrFail($id);
                        $actor->syncRoles([]);
                        $actor->syncPermissions([]);
                        $this->forgetMaintenanceScopeFixture((int) $id);
                        DB::table('users')->where('id', $id)->delete();
                    }
                    Role::query()->findOrFail($f['role'])->delete();
                    foreach ($f['created_permissions'] as $id) {
                        Permission::query()->findOrFail($id)->delete();
                    }
                });
                $this->assertSame($this->rolesBefore, Role::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame($this->permissionsBefore, Permission::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame($this->inventoryBefore, $this->inventoryCounts());
            }
        } finally {
            $this->travelBack();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function inventoryCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(),
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances']);
    }

    private function runTogether(array $payloads): array
    {
        $connection = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => $connection['password'],
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
        ];

        // Both workers announce readiness after bootstrapping and wait for a
        // shared start signal. Fixtures are committed; a read-only parent snapshot is allowed.
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-rem-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_reminder_race.php'),
                    (string) ($payload['actor_id'] ?? $this->fixture['actor']),
                    (string) ($payload['profile_id'] ?? $this->fixture['profiles'][0]),
                    $barrier, (string) $index, $this->clock,
                ], base_path(), $environment, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 35);
                $processes[] = $process;
                $process->start();
            }

            $deadline = microtime(true) + 20;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Reminder worker exited early: '.$process->getErrorOutput());
                    }
                    $ready = $ready && is_file($barrier.'.ready.'.$index);
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
                clearstatcache();
            } while (microtime(true) < $deadline);

            $this->assertTrue($ready, 'Reminder workers did not reach the barrier.');
            $this->assertNotFalse(file_put_contents($barrier.'.go', 'go'));

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $index => $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                if (is_file($barrier.'.ready.'.$index)) {
                    unlink($barrier.'.ready.'.$index);
                }
            }
            if (is_file($barrier.'.go')) {
                unlink($barrier.'.go');
            }
        }
    }

    private function payload(?string $key = null): array
    {
        return [
            'operation' => 'reminder', 'data' => [
                'obligation_date' => $this->date, 'recipient_user_id' => $this->fixture['pic'],
                'channel' => 'phone', 'note' => 'Synthetic manual reminder.', 'idempotency_key' => $key ?? (string) Str::uuid(),
            ],
        ];
    }

    private function meterPayload(): array
    {
        return ['operation' => 'meter', 'data' => [
            'meter_type' => 'odometer_km', 'reading_value' => '100.125',
            'measured_at' => $this->date.'T08:00:00Z',
        ]];
    }

    private function reminders(): \Illuminate\Support\Collection
    {
        return DB::table('maintenance_operational_reminders')->whereIn('vehicle_profile_id', $this->fixture['profiles'])->get();
    }

    private function readings(): \Illuminate\Support\Collection
    {
        return DB::table('maintenance_meter_readings')->whereIn('vehicle_profile_id', $this->fixture['profiles'])->get();
    }

    private function state(): array
    {
        return app(ResolveDailyVehicleCompliance::class)->resolve(
            MaintenanceVehicleProfile::query()->findOrFail($this->fixture['profiles'][0]),
            $this->date, CarbonImmutable::parse($this->clock, 'UTC')
        );
    }

    private function record(array $data): array
    {
        return app(RecordOperationalReminder::class)->record(
            MaintenanceVehicleProfile::query()->findOrFail($this->fixture['profiles'][0]), $data,
            User::query()->findOrFail($this->fixture['actor'])
        );
    }

    public function test_concurrent_identical_key_replays_one_reminder(): void
    {
        $payload = $this->payload();
        $results = $this->runTogether([$payload, $payload]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 201], $statuses);
        $row = $this->reminders()->sole();
        $this->assertSame([(int) $row->id, (int) $row->id], array_column($results, 'id'));
        $this->assertSame($this->fixture['actor'], (int) $row->actor_id);
        $this->assertSame($this->fixture['pic'], (int) $row->recipient_user_id);
        $this->assertSame(1, $this->state()['reminder_count']);
    }

    public function test_concurrent_global_key_across_profiles_rejects_conflicting_payload(): void
    {
        $payload = $this->payload();
        $results = $this->runTogether([
            $payload, $payload + ['profile_id' => $this->fixture['profiles'][1]],
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $row = $this->reminders()->sole();
        $winnerIndex = $results[0]['status'] === 201 ? 0 : 1;
        $this->assertSame((int) $this->fixture['profiles'][$winnerIndex], (int) $row->vehicle_profile_id);
        $this->assertSame((int) $this->fixture['assignments'][$winnerIndex], (int) $row->pic_assignment_id);
    }

    public function test_concurrent_reminder_and_reading_allow_only_serializable_outcome(): void
    {
        $results = $this->runTogether([$this->payload(), $this->meterPayload()]);
        $this->assertSame(201, $results[1]['status']);
        $reading = $this->readings()->sole();
        $this->assertSame('100.125', (string) $reading->reading_value);
        $event = DB::table('maintenance_meter_reading_events')->where('meter_reading_id', $reading->id)->sole();
        $this->assertSame('recorded', $event->action);
        $this->assertContains($results[0]['status'], [201, 409]);
        $this->assertCount($results[0]['status'] === 201 ? 1 : 0, $this->reminders());
        $state = $this->state();
        $this->assertSame('late', $state['obligation_status']);
        $this->assertFalse($state['manual_follow_up_candidate']);
        $this->assertSame($this->reminders()->count(), $state['reminder_count']);
    }

    public function test_committed_reading_blocks_reminder_even_after_earlier_parent_read(): void
    {
        // Establish a non-locking read before a separate worker commits a reading.
        // Under repeatable read the earlier snapshot can remain stale; the Action
        // must use current locking reads regardless of configured isolation.
        DB::beginTransaction();
        try {
            $this->assertSame('overdue', $this->state()['obligation_status']);
            $results = $this->runTogether([$this->meterPayload()]);
            $this->assertSame(201, $results[0]['status']);
            try {
                $this->record($this->payload()['data']);
                $this->fail('Reminder must reject a committed reading.');
            } catch (OperationalCalendarConflict $exception) {
                $this->assertStringContainsString('overdue', $exception->getMessage());
            }
        } finally {
            DB::rollBack();
        }
        $this->assertCount(1, $this->readings());
        $this->assertCount(0, $this->reminders());
        $this->assertSame('late', $this->state()['obligation_status']);
    }

    public function test_post_insert_failure_rolls_back_and_same_key_can_be_retried(): void
    {
        $data = $this->payload()['data'];
        $original = MaintenanceOperationalReminder::getEventDispatcher();
        MaintenanceOperationalReminder::setEventDispatcher(clone $original);
        MaintenanceOperationalReminder::created(static function (): void {
            throw new \RuntimeException('Synthetic failure after reminder insert.');
        });
        try {
            try {
                $this->record($data);
                $this->fail('Expected injected failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic failure after reminder insert.', $exception->getMessage());
            }
        } finally {
            MaintenanceOperationalReminder::setEventDispatcher($original);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertCount(0, $this->reminders());
        $this->assertSame(0, $this->state()['reminder_count']);
        $first = $this->record($data);
        $this->assertFalse($first['replayed']);
        $replay = $this->record($data);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['row']->id, $replay['row']->id);
        $this->assertCount(1, $this->reminders());
    }
}
