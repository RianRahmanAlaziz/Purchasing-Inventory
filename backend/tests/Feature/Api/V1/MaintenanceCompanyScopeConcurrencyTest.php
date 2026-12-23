<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MaintenanceCompanyScopeConcurrencyTest extends TestCase
{
    private array $users = [];

    private ?int $roleId = null;

    private ?int $companyId = null;

    private ?string $root = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        DB::transaction(function (): void {
            $role = Role::create(['name' => 'scope-race-'.Str::uuid(), 'guard_name' => 'web']);
            $this->roleId = (int) $role->id;
            foreach (['admin', 'target'] as $name) {
                $user = User::factory()->create(['is_active' => true, 'name' => 'Scope race '.$name]);
                $user->assignRole($role);
                $this->users[] = (int) $user->id;
                if ($name === 'admin') {
                    $user->givePermissionTo('maintenance.company-scopes.manage');
                }
            }
            $this->companyId = (int) Company::create(['name' => 'Scope race '.Str::uuid()])->id;
        });
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-scope-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->root, 0700));
    }

    protected function tearDown(): void
    {
        try {
            DB::transaction(function (): void {
                DB::table('maintenance_company_scope_modes')->whereIn('user_id', $this->users)->delete();
                DB::table('maintenance_user_company_scopes')->whereIn('user_id', $this->users)->delete();
                foreach ($this->users as $id) {
                    $user = User::query()->find($id);
                    $user?->syncRoles([]);
                    $user?->syncPermissions([]);
                    DB::table('users')->where('id', $id)->delete();
                }
                if ($this->roleId !== null) {
                    Role::query()->whereKey($this->roleId)->delete();
                }
                if ($this->companyId !== null) {
                    DB::table('companies')->where('id', $this->companyId)->delete();
                }
            });
            if ($this->root !== null && ! is_link($this->root) && is_dir($this->root)
                && dirname(realpath($this->root)) === realpath(sys_get_temp_dir())
                && str_starts_with(basename($this->root), 'mga-scope-race-')) {
                foreach (glob($this->root.DIRECTORY_SEPARATOR.'*') as $path) {
                    if (is_file($path) && ! is_link($path)) {
                        unlink($path);
                    }
                }
                rmdir($this->root);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function race(bool $sameKey): array
    {
        $key = (string) Str::uuid();
        $processes = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $input = ['mode' => 'all', 'company_ids' => [], 'version' => 0, 'reason' => 'Verified scope concurrency',
                    'idempotency_key' => $sameKey ? $key : (string) Str::uuid()];
                $process = new Process([PHP_BINARY, base_path('tests/Support/configure_maintenance_scope_race.php'),
                    (string) $this->users[0], (string) $this->users[1], $this->root, (string) $index], base_path(), [
                        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'purchasing_test', 'DB_URL' => '', 'CACHE_STORE' => 'array',
                    ], json_encode($input, JSON_THROW_ON_ERROR), 75);
                $process->start();
                $processes[] = $process;
            }
            $deadline = hrtime(true) + 30_000_000_000;
            while (! is_file($this->root.'/ready.0') || ! is_file($this->root.'/ready.1')) {
                clearstatcache();
                foreach ($processes as $process) {
                    $this->assertTrue($process->isRunning(), $process->getErrorOutput());
                }
                $this->assertLessThan($deadline, hrtime(true), 'Scope workers did not reach the barrier.');
                usleep(10000);
            }
            file_put_contents($this->root.'/go', 'go');

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    public function test_parallel_edits_have_one_winner_and_preserve_one_audit_event(): void
    {
        $results = $this->race(false);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses);
        $this->assertSame(1, DB::table('maintenance_company_scope_modes')->where('user_id', $this->users[1])->count());
    }

    public function test_parallel_same_request_replays_one_immutable_event(): void
    {
        $results = $this->race(true);
        $this->assertSame([200, 200], array_column($results, 'status'));
        $this->assertSame($results[0]['event_id'], $results[1]['event_id']);
        $this->assertSame(1, count(array_filter(array_column($results, 'replayed'))));
        $this->assertSame(1, DB::table('maintenance_company_scope_modes')->where('user_id', $this->users[1])->count());
    }
}
