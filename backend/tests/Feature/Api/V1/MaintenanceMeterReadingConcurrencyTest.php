<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SaveMaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed fixture for independent MySQL sessions; run serially. */
final class MaintenanceMeterReadingConcurrencyTest extends TestCase
{
    private array $fixture = [];
    private array $rolesBefore = [];
    private array $permissionsBefore = [];
    private array $inventoryBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());

        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();
        $this->inventoryBefore = $this->inventoryCounts();

        $this->fixture = DB::transaction(function (): array {
            $permissions = [
                'maintenance.vehicles.manage',
                'maintenance.vehicles.manage-all-companies',
                'maintenance.meters.record',
                'maintenance.meters.correct',
            ];
            $createdPermissions = [];
            foreach ($permissions as $name) {
                $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissions[] = (int) $permission->id;
                }
            }

            // Unique fixture role; no changes to existing role grants.
            $role = Role::query()->create(['name' => 'meter_race_'.Str::lower(Str::random(16)), 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $actor = User::factory()->create(['is_active' => true]);
            $actor->assignRole($role);
        $this->maintenanceAllCompaniesFixture($actor);
            $actor->givePermissionTo($permissions);

            $company = Company::query()->create(['name' => 'PT Meter Race '.Str::random(12)]);
            $asset = new MaintenanceAsset();
            $asset->company_id = $company->id;
            $asset->sequence_number = 1;
            $asset->asset_code = 'MRACE-'.Str::upper(Str::random(16));
            $asset->asset_name = 'Concurrent meter test';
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

            return [
                'actor' => (int) $actor->id, 'company' => (int) $company->id,
                'asset' => (int) $asset->id, 'profile' => (int) $profile->id,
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
                    $readingIds = DB::table('maintenance_meter_readings')->where('vehicle_profile_id', $f['profile'])->pluck('id');
                    DB::table('maintenance_meter_reading_events')->whereIn('meter_reading_id', $readingIds)->delete();
                    DB::table('maintenance_meter_readings')->where('vehicle_profile_id', $f['profile'])->delete();
                    DB::table('maintenance_vehicle_profile_events')->where('vehicle_profile_id', $f['profile'])->delete();
                    DB::table('maintenance_vehicle_profiles')->where('id', $f['profile'])->delete();
                    DB::table('maintenance_assets')->where('id', $f['asset'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    $actor = User::query()->findOrFail($f['actor']);
                    $actor->syncRoles([]);
                    $actor->syncPermissions([]);
                    $this->forgetMaintenanceScopeFixture((int) $f['actor']);
                    DB::table('users')->where('id', $f['actor'])->delete();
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
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function inventoryCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(),
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances']);
    }

    private function recordPayload(string $value, string $at): array
    {
        return ['operation' => 'record', 'data' => [
            'meter_type' => 'odometer_km', 'reading_value' => $value, 'measured_at' => $at,
        ]];
    }

    private function readings(): \Illuminate\Support\Collection
    {
        return DB::table('maintenance_meter_readings')->where('vehicle_profile_id', $this->fixture['profile'])
            ->orderBy('measured_at')->get();
    }

    private function auditEvents(): \Illuminate\Support\Collection
    {
        return DB::table('maintenance_meter_reading_events')
            ->whereIn('meter_reading_id', $this->readings()->pluck('id'))->orderBy('id')->get();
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
        // shared start signal. The parent never holds an open fixture transaction.
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-meter-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_meter.php'),
                    (string) $this->fixture['actor'],
                    (string) $this->fixture['profile'],
                    $barrier, (string) $index,
                ], base_path(), $environment, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 120);
                $processes[] = $process;
                $process->start();
            }

            // Bound startup independently of the transaction assertions. Refresh
            // filesystem metadata because readiness files are written by other processes.
            $started = hrtime(true);
            $deadline = $started + 60_000_000_000;
            do {
                $ready = true;
                $workerStates = [];
                foreach ($processes as $index => $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Meter worker '.$index.' exited early: '.$process->getErrorOutput());
                    }
                    $path = $barrier.'.ready.'.$index;
                    clearstatcache(true, $path);
                    $workerReady = is_file($path);
                    $workerStates[] = 'worker '.$index.': '.($workerReady ? 'ready' : 'not ready');
                    $ready = $ready && $workerReady;
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);

            $this->assertTrue($ready, sprintf(
                'Meter workers did not reach the barrier after %.2f seconds (%s).',
                (hrtime(true) - $started) / 1_000_000_000,
                implode(', ', $workerStates)
            ));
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

    public function test_parallel_equivalent_timestamp_creates_only_one_reading(): void
    {
        $results = $this->runTogether([
            $this->recordPayload('100.125', '2026-11-25T08:00:00+07:00'),
            $this->recordPayload('100.125', '2026-11-25T01:00:00Z'),
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $this->assertCount(1, $this->readings());
        $event = $this->auditEvents()->sole();
        $this->assertSame('recorded', $event->action);
        $this->assertSame('100.125', (string) $event->after_value);
        $this->assertSame((int) $this->readings()->sole()->id, (int) $event->meter_reading_id);
    }

    public function test_parallel_inconsistent_chronology_cannot_commit_both_readings(): void
    {
        $results = $this->runTogether([
            $this->recordPayload('200', '2026-11-25T08:00:00+07:00'),
            $this->recordPayload('100', '2026-11-25T09:00:00+07:00'),
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 422], $statuses);
        $this->assertCount(1, $this->readings());
        $this->assertCount(1, $this->auditEvents());
        $loser = collect($results)->firstWhere('status', 422);
        $this->assertArrayHasKey('reading_value', $loser['errors']);
    }

    public function test_parallel_corrections_with_same_expected_value_allow_only_one_write(): void
    {
        $actor = User::query()->findOrFail($this->fixture['actor']);
        $reading = app(SaveMaintenanceMeterReading::class)->record(
            $this->fixture['profile'],
            $this->recordPayload('100', '2026-11-25T08:00:00+07:00')['data'],
            $actor
        );
        $correction = fn (string $value): array => ['operation' => 'correct', 'reading_id' => (int) $reading->id, 'data' => [
            'reading_value' => $value, 'expected_reading_value' => '100',
            'reason' => 'Koreksi berdasarkan pemeriksaan meter.',
        ]];
        $results = $this->runTogether([$correction('110'), $correction('120')]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses);
        $events = $this->auditEvents();
        $this->assertCount(2, $events);
        $this->assertSame('recorded', $events[0]->action);
        $this->assertSame('100.000', (string) $events[0]->after_value);
        $this->assertSame('corrected', $events[1]->action);
        $this->assertSame('100.000', (string) $events[1]->before_value);
        $this->assertContains((string) $events[1]->after_value, ['110.000', '120.000']);
        $this->assertSame((string) $events[1]->after_value, (string) $this->readings()->sole()->reading_value);
    }

    public function test_parallel_first_reading_and_mode_change_preserve_compatible_state(): void
    {
        $results = $this->runTogether([
            $this->recordPayload('100', '2026-11-25T08:00:00+07:00'),
            ['operation' => 'mode', 'data' => [
                'meter_mode' => 'hourmeter_hours', 'reason' => 'Perubahan mode meter kendaraan.',
            ]],
        ]);

        $profile = MaintenanceVehicleProfile::query()->findOrFail($this->fixture['profile']);
        $statuses = array_column($results, 'status');
        $profileEvents = DB::table('maintenance_vehicle_profile_events')->where('vehicle_profile_id', $profile->id)->count();
        if ($statuses === [201, 409]) {
            $this->assertSame('odometer_km', $profile->meter_mode);
            $this->assertCount(1, $this->readings());
            $this->assertCount(1, $this->auditEvents());
            $this->assertSame(0, $profileEvents);
        } else {
            $this->assertSame([422, 200], $statuses);
            $this->assertArrayHasKey('meter_type', $results[0]['errors']);
            $this->assertSame('hourmeter_hours', $profile->meter_mode);
            $this->assertCount(0, $this->readings());
            $this->assertCount(0, $this->auditEvents());
            $this->assertSame(1, $profileEvents);
        }
    }
}
