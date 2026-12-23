<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CreateLocalMaintenanceRequest;
use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\CancelMaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Actions\ReviewMaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
use RuntimeException;
use App\Models\User;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvidence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;

final class MaintenanceWorkOrderFinalRegressionTest extends TestCase
{


    private const SCOPE = ['maintenance.requests.view', 'maintenance.requests.view-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies'];

    private const CONVERT = [...self::SCOPE, 'maintenance.work-orders.create', 'maintenance.work-orders.create-all-companies'];

    private const READ = [...self::SCOPE, 'maintenance.work-orders.view', 'maintenance.work-orders.view-all-companies'];

    private const ASSIGN = [...self::READ, 'maintenance.work-orders.assign', 'maintenance.work-orders.assign-all-companies'];

    private const EXECUTE = ['maintenance.work-orders.be-assigned', 'maintenance.work-orders.execute-all-companies',
        'maintenance.work-orders.start', 'maintenance.work-orders.complete'];

    private const VERIFY = [...self::READ, 'maintenance.work-orders.verify-all-companies',
        'maintenance.work-orders.return-for-rework', 'maintenance.work-orders.close'];

    private const CANCEL = [...self::READ, 'maintenance.work-orders.cancel', 'maintenance.work-orders.cancel-all-companies'];

    private const REQUEST_AUDIT = [...self::SCOPE, 'maintenance.requests.view-history'];
    private const WO_AUDIT = [...self::READ, 'maintenance.work-orders.view-history'];

    private const ASSIGNED_READ = ['maintenance.work-orders.be-assigned',
        'maintenance.work-orders.execute-all-companies', 'maintenance.work-orders.view-assigned'];
    private const MINE = '/api/v1/maintenance/my-work-orders';

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private array $users = [];
    private array $roles = [];
    private array $requests = [];
    private array $assets = [];
    private array $companies = [];
    private array $permissionsBefore = [];

    private bool $fixtureReady = false;
    private bool $cleanupAllowed = false;
    private ?string $raceRoot = null;
    private array $inventoryBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        $this->raceRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-wo-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->raceRoot, 0700));
        config(['filesystems.disks.maintenance_private.root' => $this->raceRoot]);
        Storage::forgetDisk('maintenance_private');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        $this->inventoryBefore = $this->inventoryCounts();
        $this->permissionsBefore = Permission::query()->pluck('id')->all();
        $this->cleanupAllowed = true;
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        try {
            if (! $this->cleanupAllowed) {
                return;
            }
            DB::transaction(function (): void {
                $orders = DB::table('maintenance_work_orders')->whereIn('request_id', $this->requests)->pluck('id');
                DB::table('maintenance_work_order_evidence')->whereIn('work_order_id', $orders)->delete();
                DB::table('maintenance_request_transitions')->whereIn('request_id', $this->requests)->delete();
                DB::table('maintenance_work_order_events')->whereIn('work_order_id', $orders)->delete();
                DB::table('maintenance_work_orders')->whereIn('id', $orders)->delete();
                DB::table('maintenance_requests')->whereIn('id', $this->requests)->delete();
                DB::table('maintenance_assets')->whereIn('id', $this->assets)->delete();
                DB::table('companies')->whereIn('id', $this->companies)->delete();
                foreach ($this->users as $id) {
                    $user = User::query()->findOrFail($id);
                    $user->syncRoles([]);
                    $user->syncPermissions([]);
                    $this->forgetMaintenanceScopeFixture((int) $id);
                    DB::table('users')->where('id', $id)->delete();
                }
                foreach ($this->roles as $id) {
                    Role::query()->findOrFail($id)->delete();
                }
                foreach (Permission::query()->whereNotIn('id', $this->permissionsBefore)->get() as $permission) {
                    $permission->delete();
                }
            });
            $this->assertSame($this->inventoryBefore, $this->inventoryCounts());
        } finally {
            Storage::forgetDisk('maintenance_private');
            if ($this->raceRoot !== null && is_dir($this->raceRoot)) {
                File::deleteDirectory($this->raceRoot);
            }
            $this->travelBack();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function actor(array $permissions): User
    {
        if (! $this->fixtureReady) {
            foreach ([
                '2026_12_14_090005_register_maintenance_request_review_permission.php',
                '2026_12_14_090006_register_maintenance_request_decision_permissions.php',
                '2026_12_14_090007_register_maintenance_request_resolution_permission.php',
                '2026_12_14_090009_register_maintenance_request_cancellation_permissions.php',
                '2026_12_14_090013_register_maintenance_work_order_conversion_permission.php',
                '2026_12_14_090014_register_maintenance_work_order_read_permissions.php',
                '2026_12_14_090015_register_maintenance_work_order_assignment_permissions.php',
                '2026_12_14_090017_register_maintenance_work_order_execution_permissions.php',
                '2026_12_14_090019_register_maintenance_work_order_verification_permissions.php',
                '2026_12_14_090021_register_maintenance_work_order_cancellation_permissions.php',
                '2026_12_14_090022_register_maintenance_activity_history_permissions.php',
                '2026_12_15_090023_register_maintenance_assigned_work_order_read_permission.php',
                '2026_12_15_090025_register_maintenance_work_order_evidence_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $this->users[] = $user->id;
        $role = Role::findOrCreate('wo_final_'.Str::lower(Str::random(12)), 'web');
        $this->roles[] = $role->id;
        $user->assignRole($role);
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function fixture(string $status = 'approved'): array
    {
        $owner = $this->actor(['maintenance.requests.create', 'maintenance.requests.cancel-own', ...self::CONVERT,
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        $reviewer = $this->actor([...self::SCOPE, 'maintenance.requests.review',
            'maintenance.requests.approve', 'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        $row = app(CreateLocalMaintenanceRequest::class)->create([
            'reported_asset_text' => 'Synthetic asset',
            'description' => 'Synthetic report',
            'idempotency_key' => (string) Str::uuid(),
        ], $owner)['row'];
        $this->requests[] = $row->id;
        $company = Company::query()->create(['name' => 'PT Decision '.Str::random(12)]);
        $this->companies[] = $company->id;
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'DEC-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        $this->assets[] = $asset->id;
        if ($status !== 'requested') {
            app(ReviewMaintenanceRequest::class)->execute((string) $row->id, [
                'asset_id' => (int) $asset->id,
                'reason' => 'Asset verified',
                'idempotency_key' => (string) Str::uuid(),
            ], $reviewer);
        }
        $checker = $this->actor([...self::SCOPE, 'maintenance.requests.approve',
            'maintenance.requests.reject', 'maintenance.requests.resolve-without-wo']);
        if (in_array($status, ['approved', 'rejected'], true)) {
            app(DecideMaintenanceRequest::class)->execute((string) $row->id, $status, [
                'reason' => 'Independent decision',
                'idempotency_key' => (string) Str::uuid(),
            ], $checker);
        }
        return [$row, $asset, $owner, $reviewer, $checker, [
            'reason' => 'Technical work required',
            'scope_description' => 'Inspect and repair asset',
            'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function url($row, string $action = 'convert-to-work-order'): string
    {
        return '/api/v1/maintenance/requests/'.$row->id.'/'.$action;
    }

    private const BASE = '/api/v1/maintenance/work-orders';

    private function converted(): array
    {
        [$row, $asset, $owner, , , $payload] = $this->fixture();
        $creator = $this->actor(self::CONVERT);
        $result = app(ConvertMaintenanceRequestToWorkOrder::class)->execute((string) $row->id, $payload, $creator);

        return [$result['work_order'], $row, $asset, $owner, $creator];
    }

    private function payload(User $pic, int $sequence = 0, string $mode = 'internal'): array
    {
        return [
            'assignee_id' => (int) $pic->id, 'expected_sequence_no' => $sequence,
            'planned_at' => '2027-01-05T08:30:00+07:00', 'execution_mode' => $mode,
            'reason' => 'Assign accountable PIC', 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function pic(): User
    {
        return $this->actor([...self::EXECUTE, 'maintenance.work-orders.view-assigned', 'maintenance.work-orders.evidence.upload', 'maintenance.work-orders.evidence.view']);
    }

    private function endpoint(MaintenanceWorkOrder $wo, string $operation = 'start'): string
    {
        return self::BASE.'/'.$wo->id.'/'.$operation;
    }

    private function assigned(string $mode = 'internal', ?User $pic = null): array
    {
        [$wo, $row, $asset] = $this->converted();
        $pic ??= $this->pic();
        $dispatcher = $this->actor(self::ASSIGN);
        app(AssignMaintenanceWorkOrder::class)->execute((string) $wo->id, 'assign', $this->payload($pic, 0, $mode), $dispatcher);

        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function executionPayload(int $sequence = 1, bool $complete = false): array
    {
        return [
            'expected_sequence_no' => $sequence, 'reason' => 'Record work activity',
            'idempotency_key' => (string) Str::uuid(),
            ...($complete ? ['actual_work' => 'Inspected and repaired component', 'work_result' => 'Functional test successful'] : []),
        ];
    }

    private function startAs(MaintenanceWorkOrder $wo, User $pic): array
    {
        $payload = $this->executionPayload();
        Sanctum::actingAs($pic);
        $this->postJson($this->endpoint($wo), $payload)->assertOk();

        return $payload;
    }

    private function completed(?User $pic = null): array
    {
        [$wo, $row, $asset, $pic, $dispatcher] = $this->assigned(pic: $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        return [$wo->refresh(), $row, $asset, $pic, $dispatcher];
    }

    private function verification(int $sequence = 3): array
    {
        return ['expected_sequence_no' => $sequence, 'reason' => 'Independent review result',
            'idempotency_key' => (string) Str::uuid()];
    }

    private function cancellation(int $seq = 0): array
    {
        return ['expected_sequence_no' => $seq, 'reason' => 'Cancel unstarted work', 'idempotency_key' => (string) Str::uuid()];
    }

    private function replacement(): array
    {
        return ['reason' => 'Replacement needed', 'scope_description' => 'Revised scope', 'idempotency_key' => (string) Str::uuid()];
    }

    private function inventoryCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(),
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances']);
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
                    PHP_BINARY, base_path('tests/Support/write_maintenance_work_order_race.php'),
                    (string) $payload['actor_id'],
                    $this->raceRoot, $barrier, (string) $index, '2027-02-10 09:00:00',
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
                        $this->fail('Work Order worker exited early: '.$process->getErrorOutput().' '.$process->getOutput());
                    }
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            $this->assertTrue($ready, 'Work Order workers did not reach barrier: '.json_encode(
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

    private function assertStates(MaintenanceWorkOrder $wo, $row, string $woStatus, string $requestStatus, int $woSeq, int $requestSeq): void
    {
        $at = CarbonImmutable::now('UTC');
        $work = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at);
        $request = app(ResolveMaintenanceRequestState::class)->resolve($row, $at);
        $this->assertSame($woStatus, $wo->fresh()->status);
        $this->assertSame($woStatus, $work['status']);
        $this->assertSame($requestStatus, $request['status']);
        $this->assertSame($woSeq, $work['sequence_no']);
        $this->assertSame($requestSeq, $request['sequence_no']);
        $this->assertSame($woSeq, $wo->events()->count());
        $this->assertSame($requestSeq, $row->transitions()->count());
    }

    public function test_competing_start_and_cancel_have_one_valid_winner(): void
    {
        [$wo, $row, , $pic] = $this->assigned();
        $officer = $this->actor(self::CANCEL);
        $results = $this->race([
            $this->job('start', $wo->id, $pic, $this->executionPayload()),
            $this->job('cancel', $wo->id, $officer, $this->cancellation(1)),
        ]);
        $this->statuses($results, [201, 409]);
        if ($results[0]['status'] === 201) {
            $this->assertStates($wo, $row, 'in_progress', 'converted_to_work_order', 2, 3);
            $this->assertSame(1, $row->workOrders()->where('status', '!=', 'cancelled')->count());
        } else {
            $this->assertStates($wo, $row, 'cancelled', 'approved', 2, 4);
            $this->assertSame(0, $row->workOrders()->where('status', '!=', 'cancelled')->count());
            $this->assertSame($wo->events()->where('sequence_no', 2)->sole()->fingerprint,
                $row->transitions()->where('sequence_no', 4)->sole()->fingerprint);
        }
    }

    public function test_competing_replacement_conversions_keep_one_non_cancelled_order(): void
    {
        [$old, $row] = $this->converted();
        app(CancelMaintenanceWorkOrder::class)->execute((string) $old->id, $this->cancellation(), $this->actor(self::CANCEL));
        $one = $this->actor(self::CONVERT);
        $two = $this->actor(self::CONVERT);
        $results = $this->race([
            $this->job('convert', $row->id, $one, $this->replacement()),
            $this->job('convert', $row->id, $two, $this->replacement()),
        ]);
        $this->statuses($results, [201, 409]);
        $winner = $row->workOrders()->where('status', '!=', 'cancelled')->sole();
        $this->assertSame(2, $row->workOrders()->count());
        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertStates($winner, $row, 'draft', 'converted_to_work_order', 0, 5);
        $this->assertSame((int) $winner->id, $results[0]['status'] === 201 ? $results[0]['id'] : $results[1]['id']);
    }

    public function test_identical_concurrent_completion_replays_one_event(): void
    {
        [$wo, $row, , $pic] = $this->assigned();
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        $payload = $this->job('complete', $wo->id, $pic, $this->executionPayload(2, true));
        $results = $this->race([$payload, $payload]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertStates($wo, $row, 'completed', 'converted_to_work_order', 3, 3);
        $this->assertSame(1, $wo->events()->where('event_type', 'complete')->count());
    }

    public function test_competing_close_and_rework_do_not_split_ledgers(): void
    {
        [$wo, $row] = $this->completed();
        $one = $this->actor(self::VERIFY);
        $two = $this->actor(self::VERIFY);
        $results = $this->race([
            $this->job('close', $wo->id, $one, $this->verification()),
            $this->job('return_for_rework', $wo->id, $two, $this->verification()),
        ]);
        $this->statuses($results, [201, 409]);
        if ($results[0]['status'] === 201) {
            $this->assertStates($wo, $row, 'closed', 'closed', 4, 4);
            $this->assertSame($wo->events()->where('sequence_no', 4)->sole()->fingerprint,
                $row->transitions()->where('sequence_no', 4)->sole()->fingerprint);
        } else {
            $this->assertStates($wo, $row, 'in_progress', 'converted_to_work_order', 4, 3);
            $this->assertSame('return_for_rework', $wo->events()->where('sequence_no', 4)->sole()->event_type);
        }
    }

    public function test_optional_evidence_and_close_race_never_leave_orphan_bytes(): void
    {
        [$wo, $row, , $pic] = $this->completed();
        $verifier = $this->actor(self::VERIFY);
        $upload = $this->job('evidence', $wo->id, $pic, [
            'expected_sequence_no' => 3, 'idempotency_key' => (string) Str::uuid(),
        ]);
        $upload['bytes'] = base64_encode(self::PDF);
        $results = $this->race([$upload, $this->job('close', $wo->id, $verifier, $this->verification())]);
        $this->assertSame(201, $results[1]['status'], json_encode($results));
        // If closure won first, assigned-only access is no longer visible.
        $this->assertContains($results[0]['status'], [201, 404], json_encode($results));
        $this->assertStates($wo, $row, 'closed', 'closed', 4, 4);
        $files = MaintenanceWorkOrderEvidence::query()->where('work_order_id', $wo->id)->get();
        $physical = Storage::disk('maintenance_private')->allFiles('files');
        if ($results[0]['status'] === 201) {
            $this->assertCount(1, $files);
            $this->assertCount(1, $physical);
            $this->assertSame(self::PDF, Storage::disk('maintenance_private')->get($files->sole()->storage_key));
            $this->assertSame(3, $files->sole()->sequence_no);
        } else {
            $this->assertCount(0, $files);
            $this->assertSame([], $physical);
        }
    }

    public function test_assigned_list_has_bounded_queries_for_small_active_page(): void
    {
        [$one, , , $pic] = $this->assigned();
        [$two] = $this->assigned(pic: $pic);
        [$three] = $this->assigned(pic: $pic);
        $this->assigned();
        Sanctum::actingAs($pic);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson(self::MINE.'?per_page=2')->assertOk()
                ->assertJsonCount(2, 'data')->assertJsonPath('meta.pagination.has_more', true)
                ->assertJsonPath('data.0.id', (int) $three->id)->assertJsonPath('data.1.id', (int) $two->id);
            $queries = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains(strtolower($q['query']), 'maintenance_'));
            // 2 returned rows plus 1 lookahead, no predecessor history in
            // this fixture. Guard query amplification, not elapsed time.
            $this->assertGreaterThan(0, count($queries));
            $this->assertLessThanOrEqual(32, count($queries), 'Maintenance query budget exceeded for 3 validated candidates.');
            $this->assertStringNotContainsString($one->work_order_no, $response->getContent());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
