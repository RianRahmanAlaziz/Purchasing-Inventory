<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\SubmitServiceEvidence;
use App\Domain\Maintenance\Actions\DecideServiceEvidence;
use App\Domain\Maintenance\Models\MaintenanceServiceDecision;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed isolated fixtures, independent PHP workers; purchasing_test only, serial. */
final class MaintenanceServiceConcurrencyTest extends TestCase
{
    private array $fixture = [];
    private array $rolesBefore = [];
    private array $permissionsBefore = [];
    private array $inventoryBefore = [];
    private string $clock = '2027-02-10 09:00:00';
    private const REASON = ['reason' => 'Synthetic independent service review.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        $this->travelTo(CarbonImmutable::parse($this->clock, 'UTC'));
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();
        $this->inventoryBefore = $this->inventoryCounts();
        $this->fixture = DB::transaction(function (): array {
            $names = [
                'maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
                'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
                'maintenance.meters.view', 'maintenance.services.submit', 'maintenance.services.decide',
                'maintenance.plans.view', 'maintenance.plans.manage',
            ];
            $createdPermissions = [];
            foreach ($names as $name) {
                $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissions[] = (int) $permission->id;
                }
            }
            $role = Role::query()->create(['name' => 'svc_race_'.Str::lower(Str::random(16)), 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $users = [];
            foreach (range(1, 3) as $i) {
                $user = User::factory()->create(['is_active' => true]);
                $user->assignRole($role);
        $this->maintenanceAllCompaniesFixture($user);
                $user->givePermissionTo($names);
                $users[] = (int) $user->id;
            }
            $company = Company::query()->create(['name' => 'PT Service Race '.Str::random(12)]);
            $assets = $profiles = $plans = $versions = $cycles = $records = [];
            foreach ([1, 2] as $sequence) {
                $asset = DB::table('maintenance_assets')->insertGetId([
                    'company_id' => $company->id, 'sequence_number' => $sequence,
                    'asset_code' => 'SRACE-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic service race vehicle',
                    'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
                    'registered_by' => $users[0], 'registered_at' => '2026-12-10 07:00:00',
                    'is_active' => true, 'created_at' => '2026-12-10 07:00:00', 'updated_at' => '2026-12-10 07:00:00',
                ]);
                $profile = DB::table('maintenance_vehicle_profiles')->insertGetId([
                    'asset_id' => $asset, 'meter_mode' => 'odometer_km', 'created_by' => $users[0],
                    'created_at' => '2026-12-10 07:00:00', 'updated_at' => '2026-12-10 07:00:00',
                ]);
                $plan = DB::table('maintenance_plans')->insertGetId([
                    'vehicle_profile_id' => $profile, 'service_code' => 'routine_service',
                    'created_by' => $users[0], 'created_at' => '2026-12-10 07:00:00',
                ]);
                $version = DB::table('maintenance_plan_versions')->insertGetId([
                    'plan_id' => $plan, 'effective_from' => '2027-01-01', 'service_name' => 'Synthetic service',
                    'interval_km' => '10000.000', 'warning_km' => '1000.000',
                    'published_by' => $users[0], 'published_at' => '2026-12-10 07:00:00',
                    'reason' => 'Synthetic initial rule.',
                ]);
                $record = DB::table('maintenance_service_records')->insertGetId([
                    'plan_id' => $plan, 'service_date' => '2027-01-05', 'source' => 'historical_service',
                    'odometer_km' => '40000.125', 'evidence_reference' => 'Synthetic baseline proof.',
                    'notes' => 'Synthetic service baseline.', 'recorded_by' => $users[0], 'verified_by' => $users[1],
                    'verified_at' => '2027-01-06 01:00:00', 'created_at' => '2027-01-06 01:00:00',
                ]);
                $cycle = DB::table('maintenance_service_cycles')->insertGetId([
                    'plan_id' => $plan, 'plan_version_id' => $version, 'baseline_service_id' => $record,
                    'open_slot' => 1, 'opened_at' => '2027-01-06 01:00:00',
                ]);
                $assets[] = $asset;
                $profiles[] = $profile;
                $plans[] = $plan;
                $versions[] = $version;
                $records[] = $record;
                $cycles[] = $cycle;
            }
            return [
                'actor' => $users[0], 'users' => $users, 'company' => (int) $company->id,
                'assets' => $assets, 'profiles' => $profiles, 'plans' => $plans, 'versions' => $versions,
                'records' => $records, 'cycles' => $cycles, 'role' => (int) $role->id,
                'created_permissions' => $createdPermissions,
            ];
        });
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixture !== []) {
                $f = $this->fixture;
                DB::transaction(function () use ($f): void {
                    foreach (['maintenance_service_decisions', 'maintenance_service_submissions',
                        'maintenance_service_cycles', 'maintenance_service_records', 'maintenance_plan_versions'] as $table) {
                        DB::table($table)->whereIn('plan_id', $f['plans'])->delete();
                    }
                    DB::table('maintenance_plans')->whereIn('id', $f['plans'])->delete();
                    DB::table('maintenance_vehicle_profiles')->whereIn('id', $f['profiles'])->delete();
                    DB::table('maintenance_assets')->whereIn('id', $f['assets'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    foreach ($f['users'] as $id) {
                        $user = User::query()->findOrFail($id);
                        $user->syncRoles([]);
                        $user->syncPermissions([]);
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
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-svc-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_service_race.php'),
                    (string) ($payload['actor_id'] ?? $this->fixture['actor']),
                    (string) ($payload['plan_id'] ?? $this->fixture['plans'][0]),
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
                        $this->fail('Service worker exited early: '.$process->getErrorOutput());
                    }
                    $ready = $ready && is_file($barrier.'.ready.'.$index);
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
                clearstatcache();
            } while (microtime(true) < $deadline);

            $this->assertTrue($ready, 'Service workers did not reach the barrier.');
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

    private function payload(int $index = 0, ?string $key = null): array
    {
        return [
            'operation' => 'submit', 'plan_id' => $this->fixture['plans'][$index],
            'data' => [
                'expected_version_id' => $this->fixture['versions'][$index],
                'expected_cycle_id' => $this->fixture['cycles'][$index],
                'service_date' => '2027-02-04', 'source' => 'verified_service',
                'odometer_km' => '50500.000', 'evidence_reference' => 'Synthetic service invoice.',
                'notes' => 'Synthetic race service.', 'idempotency_key' => $key ?? (string) Str::uuid(),
            ],
        ];
    }

    private function submit(): int
    {
        $payload = $this->payload();
        return (int) app(SubmitServiceEvidence::class)->submit(
            $payload['plan_id'], $payload['data'], User::query()->findOrFail($this->fixture['actor'])
        )['row']->id;
    }

    private function decisionPayload(int $id, int $actor = 1, string $operation = 'approve'): array
    {
        return ['operation' => $operation, 'submission_id' => $id,
            'actor_id' => $this->fixture['users'][$actor], 'data' => self::REASON];
    }

    private function rows(string $table, int $index = 0): \Illuminate\Support\Collection
    {
        return DB::table($table)->where('plan_id', $this->fixture['plans'][$index])->orderBy('id')->get();
    }

    private function statuses(array $results, array $expected): void
    {
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame($expected, $statuses, json_encode($results, JSON_THROW_ON_ERROR));
    }

    private function assertReset(): void
    {
        $decision = $this->rows('maintenance_service_decisions')->sole();
        $records = $this->rows('maintenance_service_records');
        $cycles = $this->rows('maintenance_service_cycles');
        $this->assertSame('approved', $decision->decision);
        $this->assertCount(2, $records);
        $this->assertCount(2, $cycles);
        $this->assertNull($cycles[0]->open_slot);
        $this->assertSame((int) $records[1]->id, (int) $cycles[0]->closing_service_id);
        $this->assertSame((int) $records[1]->id, (int) $cycles[1]->baseline_service_id);
        $this->assertSame(1, (int) $cycles[1]->open_slot);
        $this->assertSame((int) $cycles[1]->id, (int) $decision->successor_cycle_id);
        $this->assertSame((int) $records[1]->id, (int) $decision->service_record_id);
        $this->assertSame((int) $records[1]->verified_by, (int) $decision->decided_by);
        $this->assertNotSame((int) $records[1]->recorded_by, (int) $records[1]->verified_by);
        $this->assertSame('overdue', json_decode($decision->previous_due, true, flags: JSON_THROW_ON_ERROR)['assessment']['status']);
    }

    private function assertUnchanged(): void
    {
        $this->assertCount(1, $this->rows('maintenance_service_records'));
        $cycle = $this->rows('maintenance_service_cycles')->sole();
        $this->assertSame(1, (int) $cycle->open_slot);
        $this->assertNull($cycle->closing_service_id);
    }

    public function test_identical_submission_key_across_workers_replays_one_row(): void
    {
        $payload = $this->payload();
        $results = $this->runTogether([$payload, $payload]);
        $this->statuses($results, [200, 201]);
        $row = $this->rows('maintenance_service_submissions')->sole();
        $this->assertSame([(int) $row->id, (int) $row->id], array_column($results, 'id'));
        $this->assertUnchanged();
        $this->assertCount(0, $this->rows('maintenance_service_decisions'));
    }

    public function test_same_global_key_on_different_plans_has_one_winner(): void
    {
        $key = (string) Str::uuid();
        $results = $this->runTogether([$this->payload(0, $key), $this->payload(1, $key)]);
        $this->statuses($results, [201, 409]);
        $row = DB::table('maintenance_service_submissions')->where('idempotency_key', $key)->sole();
        $winner = $results[0]['status'] === 201 ? 0 : 1;
        $this->assertSame((int) $this->fixture['plans'][$winner], (int) $row->plan_id);
        $this->assertUnchanged();
    }

    public function test_identical_parallel_approval_replays_one_decision_and_reset(): void
    {
        $payload = $this->decisionPayload($this->submit());
        $results = $this->runTogether([$payload, $payload]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertReset();
    }

    public function test_two_verifiers_cannot_both_approve_same_submission(): void
    {
        $id = $this->submit();
        $results = $this->runTogether([$this->decisionPayload($id, 1), $this->decisionPayload($id, 2)]);
        $this->statuses($results, [201, 409]);
        $this->assertReset();
    }

    public function test_two_competing_submissions_cannot_both_reset_same_cycle(): void
    {
        $one = $this->submit();
        $two = $this->submit();
        $results = $this->runTogether([$this->decisionPayload($one, 1), $this->decisionPayload($two, 2)]);
        $this->statuses($results, [201, 409]);
        $this->assertReset();
        $this->assertCount(2, $this->rows('maintenance_service_submissions'));
    }

    public function test_approve_and_reject_race_has_one_final_decision(): void
    {
        $id = $this->submit();
        $results = $this->runTogether([$this->decisionPayload($id, 1), $this->decisionPayload($id, 2, 'reject')]);
        $this->statuses($results, [201, 409]);
        $row = $this->rows('maintenance_service_decisions')->sole();
        if ($results[0]['status'] === 201) {
            $this->assertReset();
        } else {
            $this->assertSame('rejected', $row->decision);
            $this->assertNull($row->service_record_id);
            $this->assertUnchanged();
        }
    }

    public function test_parallel_plan_publication_same_date_has_one_version_and_preserves_cycle(): void
    {
        $data = [
            'service_name' => 'Synthetic revised rule', 'effective_from' => '2027-03-01',
            'interval_km' => '10000', 'interval_months' => null, 'interval_hours' => null,
            'reason' => 'Synthetic concurrent publication.',
        ];
        $payload = ['operation' => 'publish', 'data' => $data];
        $this->statuses($this->runTogether([$payload, $payload]), [201, 409]);
        $this->assertCount(2, $this->rows('maintenance_plan_versions'));
        $this->assertSame((int) $this->fixture['versions'][0], (int) $this->rows('maintenance_service_cycles')->sole()->plan_version_id);
        $this->assertUnchanged();
    }

    public function test_committed_transaction_rolls_back_after_decision_insert_and_retry_is_safe(): void
    {
        $id = $this->submit();
        $actor = User::query()->findOrFail($this->fixture['users'][1]);
        $original = MaintenanceServiceDecision::getEventDispatcher();
        MaintenanceServiceDecision::setEventDispatcher(clone $original);
        MaintenanceServiceDecision::created(static function (): void {
            throw new \RuntimeException('Synthetic failure after decision insert.');
        });
        try {
            try {
                app(DecideServiceEvidence::class)->decide($id, true, self::REASON, $actor);
                $this->fail('Expected injected failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic failure after decision insert.', $exception->getMessage());
            }
        } finally {
            MaintenanceServiceDecision::setEventDispatcher($original);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertCount(0, $this->rows('maintenance_service_decisions'));
        $this->assertUnchanged();
        $this->statuses($this->runTogether([$this->decisionPayload($id)]), [201]);
        $this->assertReset();
    }
}
