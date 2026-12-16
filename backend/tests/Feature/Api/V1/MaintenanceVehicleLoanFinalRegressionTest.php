<?php
declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Employee\Models\Department;
use App\Domain\Employee\Models\Employee;
use App\Domain\Maintenance\Actions\ChangeMaintenanceCompanyScope;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Support\MaintenanceVehicleLoanSchemaFixtures;
use Tests\TestCase;

final class MaintenanceVehicleLoanFinalRegressionTest extends TestCase
{
    use MaintenanceVehicleLoanSchemaFixtures;
    private array $fixtures = [];
    private array $officers = [];
    private array $departments = [];
    private ?string $raceRoot = null;
    private const URL = '/api/v1/maintenance/vehicle-loans';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        $this->raceRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-loan-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->raceRoot, 0700));
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
    }

    private function ready(): array
    {
        $f = $this->fixture();
        $this->fixtures[] = $f;
        $user = $f[2];
        $department = Department::query()->create(['code' => 'VL-'.Str::random(8), 'name' => 'Loan test '.Str::uuid(), 'is_active' => true]);
        $this->departments[] = $department->id;
        Employee::query()->create(['department_id' => $department->id, 'user_id' => $user->id,
            'employee_number' => 'VL-'.Str::random(12), 'name' => $user->name, 'email' => $user->email, 'is_active' => true]);
        $user->givePermissionTo(['maintenance.vehicle-loans.create', 'maintenance.vehicle-loans.view-own', 'maintenance.vehicle-loans.cancel-own']);
        $admin = $f[3];
        $admin->assignRole(Role::create(['name' => 'loan-admin-'.Str::uuid(), 'guard_name' => 'web']));
        $admin->givePermissionTo('maintenance.company-scopes.manage');
        $this->scope($user, $f, true);
        Sanctum::actingAs($user);
        return $f;
    }

    private function scope(User $user, array $f, bool $grant): void
    {
        app(ChangeMaintenanceCompanyScope::class)->execute((int) $user->id, (int) $f[1]->id,
            $grant, 'Verified synthetic entitlement', (string) Str::uuid(), $f[3]);
    }

    private function payload(array $f): array
    {
        return ['asset_id' => (int) $f[0]->id, 'planned_start_at' => now('UTC')->addHour()->format('Y-m-d\TH:i:sP'),
            'planned_end_at' => now('UTC')->addHours(3)->format('Y-m-d\TH:i:sP'),
            'purpose' => 'Operational trip', 'idempotency_key' => (string) Str::uuid()];
    }

    private function officer(array $f): User
    {
        $officer = User::factory()->create(['is_active' => true]);
        $this->officers[] = $officer->id;
        $officer->assignRole(Role::create(['name' => 'loan-decision-'.Str::uuid(), 'guard_name' => 'web']));
        $officer->givePermissionTo(['maintenance.vehicle-loans.view', 'maintenance.vehicle-loans.approve',
            'maintenance.vehicle-loans.reject', 'maintenance.vehicle-loans.cancel', 'maintenance.vehicle-loans.handover', 'maintenance.vehicle-loans.return']);
        $this->scope($officer, $f, true);
        return $officer;
    }

    private function decision(int $seq = 0): array
    {
        return ['expected_sequence_no' => $seq, 'reason' => 'Verified operational decision', 'idempotency_key' => (string) Str::uuid()];
    }

    private function requestLoan(array $f, ?array $payload = null): int
    {
        Sanctum::actingAs($f[2]);
        return (int) $this->postJson(self::URL, $payload ?? $this->payload($f))->assertCreated()->json('data.id');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->raceRoot !== null) {
                DB::transaction(function (): void {
                    $users = $this->officers;
                    foreach ($this->fixtures as [$asset, $company, $borrower, $admin, $profile]) {
                        $users[] = $borrower->id;
                        $users[] = $admin->id;
                        $ids = DB::table('maintenance_vehicle_loans')->where('asset_id', $asset->id)->pluck('id');
                        DB::table('maintenance_vehicle_loan_events')->whereIn('vehicle_loan_id', $ids)->delete();
                        DB::table('maintenance_vehicle_loans')->whereIn('id', $ids)->delete();
                        DB::table('maintenance_user_company_scopes')->where('company_id', $company->id)->delete();
                        DB::table('maintenance_vehicle_profiles')->where('id', $profile->id)->delete();
                        DB::table('maintenance_assets')->where('id', $asset->id)->delete();
                        DB::table('companies')->where('id', $company->id)->delete();
                    }
                    DB::table('employees')->whereIn('department_id', $this->departments)->delete();
                    DB::table('departments')->whereIn('id', $this->departments)->delete();
                    foreach ($users as $id) {
                        $user = User::query()->findOrFail($id);
                        $roles = $user->roles()->pluck('roles.id');
                        $user->syncRoles([]);
                        $user->syncPermissions([]);
                        DB::table('users')->where('id', $id)->delete();
                        Role::query()->whereIn('id', $roles)->delete();
                    }
                });
            }
        } finally {
            if ($this->raceRoot !== null) {
                File::deleteDirectory($this->raceRoot);
            }
            $this->travelBack();
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function race(array $payloads): array
    {
        $c = config('database.connections.mysql');
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'],
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array',
        ];
        $barrier = $this->raceRoot.DIRECTORY_SEPARATOR.'barrier-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_vehicle_loan_race.php'),
                    (string) $payload['actor_id'],
                    $this->raceRoot, $barrier, (string) $index, CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                ], base_path(), $env, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 120);
                $processes[] = $process;
                $process->start();
            }
            $deadline = hrtime(true) + 60_000_000_000;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    $signal = $barrier.'.ready.'.$index;
                    clearstatcache(true, $signal);
                    $present = is_file($signal);
                    $ready = $present && $ready;
                    if (! $process->isRunning()) {
                        $this->fail('Loan worker exited early: '.$process->getErrorOutput().' '.$process->getOutput());
                    }
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            $this->assertTrue($ready, 'Loan workers did not reach barrier: '.json_encode(
                array_map(fn (Process $p) => [$p->getStatus(), $p->getErrorOutput()], $processes), JSON_THROW_ON_ERROR));
            $this->assertNotFalse(file_put_contents($barrier.'.go', 'go'));

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $index => $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                $signal = $barrier.'.ready.'.$index;
                clearstatcache(true, $signal);
                if (is_file($signal)) {
                    unlink($signal);
                }
            }
            clearstatcache(true, $barrier.'.go');
            if (is_file($barrier.'.go')) {
                unlink($barrier.'.go');
            }
        }
    }

    private function statuses(array $results, array $expected): void
    {
        $actual = array_column($results, 'status');
        sort($actual);
        $this->assertSame($expected, $actual, json_encode($results, JSON_THROW_ON_ERROR));
    }

    private function job(string $operation, int|string $id, User $actor, array $data): array
    {
        return ['operation' => $operation, 'id' => $id, 'actor_id' => $actor->id, 'data' => $data];
    }

    public function test_competing_approvals_reserve_only_one_overlapping_loan(): void
    {
        $f = $this->ready();
        $first = $this->requestLoan($f);
        $second = $this->requestLoan($f);
        $officer = $this->officer($f);
        $results = $this->race([$this->job('approve', $first, $officer, $this->decision()),
            $this->job('approve', $second, $officer, $this->decision())]);
        $this->statuses($results, [201, 409]);
        $this->assertSame(1, MaintenanceVehicleLoan::query()->whereIn('id', [$first, $second])->where('status', 'approved')->count());
        $this->assertSame(1, DB::table('maintenance_vehicle_loan_events')->whereIn('vehicle_loan_id', [$first, $second])->count());
    }

    public function test_concurrent_handover_replay_creates_one_event(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $officer = $this->officer($f);
        Sanctum::actingAs($officer);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        $this->travel(70)->minutes();
        $job = $this->job('handover', $id, $officer, $this->decision(1) + ['odometer_km' => '100.000', 'condition_note' => 'Good']);
        $results = $this->race([$job, $job]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $loan = MaintenanceVehicleLoan::query()->findOrFail($id);
        $this->assertSame('handed_over', $loan->status);
        $this->assertSame(2, $loan->events()->count());
    }

    public function test_handover_racing_cancel_has_one_winner(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $officer = $this->officer($f);
        Sanctum::actingAs($officer);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        $this->travel(70)->minutes();
        $results = $this->race([$this->job('handover', $id, $officer, $this->decision(1) + ['odometer_km' => '100', 'condition_note' => 'Good']),
            $this->job('cancel', $id, $officer, $this->decision(1))]);
        $this->statuses($results, [201, 409]);
        $loan = MaintenanceVehicleLoan::query()->findOrFail($id);
        $this->assertSame($results[0]['status'] === 201 ? 'handed_over' : 'cancelled', $loan->status);
        $this->assertSame(2, $loan->events()->count());
    }

    private function physical(int $seq, string $km): array
    {
        return $this->decision($seq) + ['odometer_km' => $km, 'condition_note' => 'Good condition'];
    }

    public function test_overdue_custody_blocks_next_booking_until_physical_return(): void
    {
        $f = $this->ready();
        $first = $this->requestLoan($f);
        $next = $this->payload($f);
        $next['planned_start_at'] = now('UTC')->addHours(3)->format('Y-m-d\TH:i:sP');
        $next['planned_end_at'] = now('UTC')->addHours(5)->format('Y-m-d\TH:i:sP');
        $second = $this->requestLoan($f, $next);
        Sanctum::actingAs($this->officer($f));
        foreach ([$first, $second] as $id) {
            $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        }
        $this->travel(70)->minutes();
        $this->postJson(self::URL.'/'.$first.'/handover', $this->physical(1, '100'))->assertCreated();
        $this->travel(3)->hours();
        $this->postJson(self::URL.'/'.$second.'/handover', $this->physical(1, '101'))->assertConflict();
        $this->assertSame(1, MaintenanceVehicleLoan::query()->findOrFail($second)->events()->count());
        $this->postJson(self::URL.'/'.$first.'/return', $this->physical(2, '105'))->assertCreated();
        $this->postJson(self::URL.'/'.$second.'/handover', $this->physical(1, '104'))->assertConflict();
        $this->postJson(self::URL.'/'.$second.'/handover', $this->physical(1, '105'))->assertCreated();
        $this->assertSame(1, MaintenanceVehicleLoan::query()->where('asset_id', $f[0]->id)->where('status', 'handed_over')->count());
    }

    public function test_competing_returns_create_only_one_final_event(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $officer = $this->officer($f);
        Sanctum::actingAs($officer);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        $this->travel(70)->minutes();
        $this->postJson(self::URL.'/'.$id.'/handover', $this->physical(1, '100'))->assertCreated();
        $results = $this->race([$this->job('return', $id, $officer, $this->physical(2, '101')),
            $this->job('return', $id, $officer, $this->physical(2, '102'))]);
        $this->statuses($results, [201, 409]);
        $loan = MaintenanceVehicleLoan::query()->findOrFail($id);
        $this->assertSame('returned', $loan->status);
        $this->assertNull($loan->outstanding_asset_id);
        $this->assertSame(3, $loan->events()->count());
        $this->assertSame($results[0]['status'] === 201 ? '101.000' : '102.000', $loan->events()->where('event_type', 'return')->sole()->odometer_km);
    }

    public function test_return_remains_possible_after_borrower_scope_revoked(): void
    {
        $f = $this->ready();
        $id = $this->requestLoan($f);
        $officer = $this->officer($f);
        Sanctum::actingAs($officer);
        $this->postJson(self::URL.'/'.$id.'/approve', $this->decision())->assertCreated();
        $this->travel(70)->minutes();
        $this->postJson(self::URL.'/'.$id.'/handover', $this->physical(1, '100'))->assertCreated();
        $this->scope($f[2], $f, false);
        $this->postJson(self::URL.'/'.$id.'/return', $this->physical(2, '101'))->assertCreated();
        $this->assertSame('returned', MaintenanceVehicleLoan::query()->findOrFail($id)->status);
    }
}
