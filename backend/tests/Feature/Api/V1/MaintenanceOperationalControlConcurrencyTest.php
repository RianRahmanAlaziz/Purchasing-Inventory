<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\PublishOperationalCalendar;
use App\Domain\Maintenance\Actions\SaveVehicleExemption;
use Carbon\CarbonImmutable;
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
final class MaintenanceOperationalControlConcurrencyTest extends TestCase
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

        $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'));
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();
        $this->inventoryBefore = $this->inventoryCounts();

        $this->fixture = DB::transaction(function (): array {
            $permissions = [
                'maintenance.vehicles.manage',
                'maintenance.vehicles.manage-all-companies',
                'maintenance.calendars.manage',
                'maintenance.operational.manage-pic',
                'maintenance.exemptions.request',
                'maintenance.exemptions.decide',
            ];
            $createdPermissions = [];
            foreach ($permissions as $name) {
                $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissions[] = (int) $permission->id;
                }
            }

            // Unique fixture role; no changes to existing role grants.
            $role = Role::query()->create(['name' => 'ops_race_'.Str::lower(Str::random(16)), 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $actor = User::factory()->create(['is_active' => true]);
            $actor->assignRole($role);
        $this->maintenanceAllCompaniesFixture($actor);
            $actor->givePermissionTo($permissions);

            $decider = User::factory()->create(['is_active' => true]);
            $decider->assignRole($role);
        $this->maintenanceAllCompaniesFixture($decider);
            $decider->givePermissionTo($permissions);

            $company = Company::query()->create(['name' => 'PT Ops Race '.Str::random(12)]);
            $asset = new MaintenanceAsset();
            $asset->company_id = $company->id;
            $asset->sequence_number = 1;
            $asset->asset_code = 'ORACE-'.Str::upper(Str::random(16));
            $asset->asset_name = 'Concurrent operational control test';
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

            // Reserve an unused synthetic holiday year; never modify pre-existing datasets.
            $year = null;
            for ($candidate = 2090; $candidate <= 2099; $candidate++) {
                if (! DB::table('maintenance_national_holiday_years')->where('year', $candidate)->exists()) {
                    $year = $candidate;
                    break;
                }
            }
            if ($year === null) {
                throw new \RuntimeException('No unused synthetic holiday year available.');
            }

            return [
                'decider' => (int) $decider->id, 'year' => $year,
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
                    $exemptions = DB::table('maintenance_vehicle_exemptions')->where('vehicle_profile_id', $f['profile'])->pluck('id');
                    DB::table('maintenance_vehicle_exemption_events')->whereIn('exemption_id', $exemptions)->delete();
                    DB::table('maintenance_vehicle_exemptions')->where('vehicle_profile_id', $f['profile'])->delete();
                    DB::table('maintenance_vehicle_pic_assignments')->where('vehicle_profile_id', $f['profile'])->delete();
                    DB::table('maintenance_operational_enrollments')->where('vehicle_profile_id', $f['profile'])->delete();
                    $calendars = DB::table('maintenance_operational_calendars')->where('company_id', $f['company'])->pluck('id');
                    DB::table('maintenance_operational_calendar_events')->whereIn('calendar_id', $calendars)->delete();
                    DB::table('maintenance_operational_calendar_versions')->whereIn('calendar_id', $calendars)->delete();
                    DB::table('maintenance_operational_calendars')->whereIn('id', $calendars)->delete();
                    $sets = DB::table('maintenance_national_holiday_sets')->where('year', $f['year'])->where('published_by', $f['actor'])->pluck('id');
                    DB::table('maintenance_national_holidays')->whereIn('holiday_set_id', $sets)->delete();
                    DB::table('maintenance_national_holiday_sets')->whereIn('id', $sets)->delete();
                    if (! DB::table('maintenance_national_holiday_sets')->where('year', $f['year'])->exists()) {
                        DB::table('maintenance_national_holiday_years')->where('year', $f['year'])->delete();
                    }
                    DB::table('maintenance_vehicle_profile_events')->where('vehicle_profile_id', $f['profile'])->delete();
                    DB::table('maintenance_vehicle_profiles')->where('id', $f['profile'])->delete();
                    DB::table('maintenance_assets')->where('id', $f['asset'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    foreach ([$f['actor'], $f['decider']] as $id) {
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
        // shared start signal. The parent never holds an open fixture transaction.
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-ops-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_operational_control.php'),
                    (string) ($payload['actor_id'] ?? $this->fixture['actor']),
                    (string) $this->fixture['profile'],
                    $barrier, (string) $index,
                ], base_path(), $environment, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 35);
                $processes[] = $process;
                $process->start();
            }

            $deadline = microtime(true) + 20;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Operational worker exited early: '.$process->getErrorOutput());
                    }
                    $ready = $ready && is_file($barrier.'.ready.'.$index);
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
                clearstatcache();
            } while (microtime(true) < $deadline);

            $this->assertTrue($ready, 'Operational workers did not reach the barrier.');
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

    private function assertSingleWinner(array $results): void
    {
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
    }

    private function calendarPayload(string $date = '2026-12-11'): array
    {
        return [
            'company_id' => $this->fixture['company'], 'effective_from' => $date,
            'working_days' => [1, 2, 3, 4, 5, 6], 'reason' => 'Synthetic concurrent calendar fixture.',
        ];
    }

    private function initialCalendar(): int
    {
        return (int) app(PublishOperationalCalendar::class)->create(
            $this->calendarPayload(), User::query()->findOrFail($this->fixture['actor'])
        )->calendar_id;
    }

    public function test_parallel_calendar_creation_commits_one_initial_version_and_event(): void
    {
        $payload = ['operation' => 'calendar_create', 'data' => $this->calendarPayload()];
        $this->assertSingleWinner($this->runTogether([$payload, $payload]));
        $calendar = DB::table('maintenance_operational_calendars')->where('company_id', $this->fixture['company'])->sole();
        $version = DB::table('maintenance_operational_calendar_versions')->where('calendar_id', $calendar->id)->sole();
        $event = DB::table('maintenance_operational_calendar_events')->where('calendar_id', $calendar->id)->sole();
        $this->assertSame((int) $version->id, (int) $event->version_id);
        $this->assertSame('created', $event->action);
    }

    public function test_parallel_calendar_publication_same_effective_date_has_one_audit_winner(): void
    {
        $calendar = $this->initialCalendar();
        $payload = $this->calendarPayload('2026-12-12');
        unset($payload['company_id']);
        $other = array_replace($payload, ['working_days' => [1, 2, 3, 4, 5]]);
        $this->assertSingleWinner($this->runTogether([
            ['operation' => 'calendar_publish', 'calendar_id' => $calendar, 'data' => $payload],
            ['operation' => 'calendar_publish', 'calendar_id' => $calendar, 'data' => $other],
        ]));
        $versions = DB::table('maintenance_operational_calendar_versions')->where('calendar_id', $calendar)->orderBy('effective_from')->get();
        $events = DB::table('maintenance_operational_calendar_events')->where('calendar_id', $calendar)->orderBy('id')->get();
        $this->assertCount(2, $versions);
        $this->assertCount(2, $events);
        $this->assertSame((int) $versions[1]->id, (int) $events[1]->version_id);
        $this->assertSame('published', $events[1]->action);
        $this->assertSame((int) $versions[0]->id, (int) json_decode($events[1]->before_payload, true, flags: JSON_THROW_ON_ERROR)['id']);
        $this->assertSame(json_decode($versions[1]->working_days, true), json_decode($events[1]->after_payload, true)['working_days']);
    }

    public function test_parallel_first_holiday_publication_serializes_on_year_parent(): void
    {
        $year = $this->fixture['year'];
        $data = [
            'year' => $year, 'effective_from' => $year.'-01-01',
            'source_reference' => 'Synthetic fixture, not official holidays.', 'verified_complete' => true,
            'reason' => 'Synthetic concurrent holiday fixture.',
            'holidays' => [['holiday_date' => $year.'-01-02', 'name' => 'Synthetic holiday A']],
        ];
        $other = array_replace($data, ['holidays' => [['holiday_date' => $year.'-01-03', 'name' => 'Synthetic holiday B']]]);
        $this->assertSingleWinner($this->runTogether([
            ['operation' => 'holiday_publish', 'data' => $data],
            ['operation' => 'holiday_publish', 'data' => $other],
        ]));
        $set = DB::table('maintenance_national_holiday_sets')->where('year', $year)->sole();
        $holiday = DB::table('maintenance_national_holidays')->where('holiday_set_id', $set->id)->sole();
        $this->assertContains($holiday->holiday_date, [$year.'-01-02', $year.'-01-03']);
        $this->assertSame(1, DB::table('maintenance_national_holiday_years')->where('year', $year)->count());
        $this->assertTrue((bool) $set->verified_complete);
    }

    public function test_parallel_pic_assignment_same_effective_date_preserves_one_history_row(): void
    {
        $data = [
            'user_id' => $this->fixture['actor'], 'effective_from' => '2026-12-11',
            'reason' => 'Synthetic concurrent assignment fixture.',
        ];
        $other = array_replace($data, ['user_id' => $this->fixture['decider']]);
        $this->assertSingleWinner($this->runTogether([
            ['operation' => 'pic_assign', 'data' => $data],
            ['operation' => 'pic_assign', 'data' => $other],
        ]));
        $row = DB::table('maintenance_vehicle_pic_assignments')->where('vehicle_profile_id', $this->fixture['profile'])->sole();
        $this->assertContains((int) $row->user_id, [$this->fixture['actor'], $this->fixture['decider']]);
        $this->assertSame('2026-12-11', $row->effective_from);
    }

    public function test_parallel_overlapping_exemption_approvals_commit_one_decision_and_audit(): void
    {
        $calendar = $this->initialCalendar();
        DB::table('maintenance_operational_enrollments')->insert([
            'vehicle_profile_id' => $this->fixture['profile'], 'calendar_id' => $calendar,
            'effective_from' => '2026-12-11', 'eligible' => true, 'changed_by' => $this->fixture['actor'],
            'reason' => 'Synthetic enrollment fixture.', 'created_at' => now(),
        ]);
        $actor = User::query()->findOrFail($this->fixture['actor']);
        $data = ['vehicle_profile_id' => $this->fixture['profile'], 'from_date' => '2026-12-11',
            'to_date' => '2026-12-12', 'reason' => 'Synthetic exemption request.'];
        $first = app(SaveVehicleExemption::class)->request($data, $actor);
        $second = app(SaveVehicleExemption::class)->request(array_replace($data, ['to_date' => '2026-12-13']), $actor);
        $payload = fn ($row) => ['operation' => 'exemption_approve', 'actor_id' => $this->fixture['decider'],
            'exemption_id' => (int) $row->id, 'data' => ['reason' => 'Synthetic approval decision.']];
        $results = $this->runTogether([$payload($first), $payload($second)]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses);
        $rows = DB::table('maintenance_vehicle_exemptions')->where('vehicle_profile_id', $this->fixture['profile'])->get();
        $winner = $rows->where('status', 'approved')->sole();
        $loser = $rows->where('status', 'requested')->sole();
        $this->assertSame($this->fixture['decider'], (int) $winner->decided_by);
        $this->assertNull($loser->decided_by);
        $events = DB::table('maintenance_vehicle_exemption_events')->whereIn('exemption_id', [$first->id, $second->id])->get();
        $this->assertCount(3, $events);
        $this->assertSame((int) $winner->id, (int) $events->where('action', 'approved')->sole()->exemption_id);
    }
}
