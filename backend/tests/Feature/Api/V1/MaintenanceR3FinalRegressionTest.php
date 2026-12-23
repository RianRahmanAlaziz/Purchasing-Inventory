<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Item\Models\Item;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Maintenance\Actions\AuthorizeMaintenanceWorkOrderPart;
use App\Domain\Maintenance\Actions\RecordMaintenanceAtkCount;
use App\Domain\Maintenance\Models\MaintenanceAtkCount;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use App\Domain\Maintenance\Queries\ResolveMaintenancePartHistory;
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

final class MaintenanceR3FinalRegressionTest extends TestCase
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

    private const ISSUE = [...self::READ, 'maintenance.work-orders.parts.issue', 'maintenance.work-orders.parts.issue-all-companies'];
    private const RETURN = [...self::READ, 'maintenance.work-orders.parts.return', 'maintenance.work-orders.parts.return-all-companies'];
    private const PLAN = [...self::READ, 'maintenance.work-orders.parts.plan', 'maintenance.work-orders.parts.plan-all-companies'];
    private const COUNT = RecordMaintenanceAtkCount::WRITE;

    private array $items = [];
    private array $categories = [];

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
        $this->raceRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-r3-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->raceRoot, 0700));
        config(['filesystems.disks.maintenance_private.root' => $this->raceRoot]);
        Storage::forgetDisk('maintenance_private');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        $this->inventoryBefore = $this->inventoryCounts();
        $this->permissionsBefore = Permission::query()->pluck('id')->all();
        $this->cleanupAllowed = true;
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies', 'inventory.adjust']);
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
                $parts = DB::table('maintenance_work_order_parts')->whereIn('work_order_id', $orders)->pluck('id');
                // Remove only committed synthetic fixtures, in FK order.
                DB::table('maintenance_atk_counts')->whereIn('item_id', $this->items)->delete();
                DB::table('stock_movements')->whereIn('item_id', $this->items)->delete();
                DB::table('maintenance_part_issues')->whereIn('work_order_part_id', $parts)->where('transaction_type', 'return')->delete();
                DB::table('maintenance_part_issues')->whereIn('work_order_part_id', $parts)->delete();
                DB::table('maintenance_work_order_parts')->whereIn('id', $parts)->delete();
                DB::table('stock_adjustments')->whereIn('item_id', $this->items)->delete();
                DB::table('inventory_balances')->whereIn('item_id', $this->items)->delete();
                DB::table('items')->whereIn('id', $this->items)->delete();
                DB::table('categories')->whereIn('id', $this->categories)->delete();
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
                '2026_12_15_090029_register_maintenance_part_issue_permissions.php',
                '2026_12_15_090030_register_maintenance_part_planning_permissions.php',
                '2026_12_15_090031_register_maintenance_part_return_permissions.php',
                '2026_12_15_090035_register_maintenance_atk_count_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $this->users[] = $user->id;
        $role = Role::findOrCreate('r3_final_'.Str::lower(Str::random(12)), 'web');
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
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances', 'stock_adjustments',
                'maintenance_work_order_parts', 'maintenance_part_issues', 'maintenance_atk_counts',
                'maintenance_atk_procurement_proposals', 'purchase_orders', 'purchase_order_items', 'goods_receipts', 'orders']);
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
                    PHP_BINARY, base_path('tests/Support/write_maintenance_r3_race.php'),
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
                        $this->fail('R3 worker exited early: '.$process->getErrorOutput().' '.$process->getOutput());
                    }
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            $this->assertTrue($ready, 'R3 workers did not reach barrier: '.json_encode(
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

    private function ready(string $stock = '10.000', string $limit = '5.250'): array
    {
        [$wo, $row, , $pic] = $this->assigned();
        $category = Category::query()->create(['code' => 'R3-'.Str::upper(Str::random(12)),
            'name' => 'Synthetic ATK '.Str::random(12), 'is_active' => true, 'is_atk' => true]);
        $this->categories[] = $category->id;
        $item = Item::query()->create(['category_id' => $category->id, 'sku' => 'R3-'.Str::upper(Str::random(16)),
            'name' => 'Synthetic consumable', 'unit' => 'pcs', 'item_type' => 'consumable',
            'minimum_stock' => '2.000', 'is_active' => true])->refresh();
        $this->items[] = $item->id;
        $warehouse = $this->actor(self::ISSUE);
        app(StockService::class)->adjustTo($item->id, '0.000', $stock, 'Synthetic opening count',
            $warehouse->id, (string) Str::uuid(), $wo->company_id);
        $plan = app(AuthorizeMaintenanceWorkOrderPart::class)->execute((int) $wo->id, (int) $item->id,
            $limit, 1, 'Synthetic authorized requirement', (string) Str::uuid(), $this->actor(self::PLAN));
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);

        return [$plan['part'], $wo->refresh(), $row, $item, $warehouse, $pic];
    }

    private function issueData(string $quantity, int $sequence = 2): array
    {
        return ['quantity' => $quantity, 'expected_sequence_no' => $sequence,
            'reason' => 'Synthetic physical handover', 'idempotency_key' => (string) Str::uuid()];
    }

    private function issueNow(MaintenanceWorkOrderPart $part, User $actor, string $quantity): array
    {
        $data = $this->issueData($quantity);
        return app(StockService::class)->issueMaintenancePart((int) $part->id, $quantity, 2,
            $data['reason'], (int) $actor->id, $data['idempotency_key']);
    }

    private function returnData(int $original, string $quantity, int $sequence = 2): array
    {
        return ['original_issue_id' => $original, 'quantity' => $quantity, 'expected_sequence_no' => $sequence,
            'reason' => 'Synthetic physical return', 'idempotency_key' => (string) Str::uuid()];
    }

    private function countData(Item $item, MaintenanceWorkOrder $wo, string $expected, string $target): array
    {
        return ['item_id' => (int) $item->id, 'company_id' => (int) $wo->company_id,
            'expected_quantity' => $expected, 'counted_quantity' => $target, 'count_type' => 'monthly',
            'reason' => 'Synthetic physical recount', 'idempotency_key' => (string) Str::uuid()];
    }

    private function assertStock(Item $item, MaintenanceWorkOrder $wo, string $expected): void
    {
        $this->assertSame($expected, (string) DB::table('inventory_balances')->where('item_id', $item->id)
            ->where('company_id', $wo->company_id)->value('quantity'));
        $this->assertSame($expected, $item->fresh()->stock_quantity);
    }

    private function assertParts(MaintenanceWorkOrderPart $part, MaintenanceWorkOrder $wo, int $net, int $count): void
    {
        $history = app(ResolveMaintenancePartHistory::class)->resolve($part->fresh(), $wo->fresh(), CarbonImmutable::now('UTC'));
        $this->assertSame($net, $history['net']);
        $this->assertCount($count, $history['transactions']);
        $this->assertSame($count, DB::table('stock_movements')->whereIn('maintenance_part_issue_id',
            $part->transactions()->pluck('id'))->count());
        $this->assertSame($count, DB::table('stock_movements')->where('item_id', $part->item_id)
            ->whereIn('movement_type', ['maintenance_out', 'maintenance_return'])->count());
    }

    public function test_competing_issues_cannot_exceed_authorized_quantity(): void
    {
        [$part, $wo, $row, $item, $one] = $this->ready();
        $results = $this->race([
            $this->job('issue', $part->id, $one, $this->issueData('3.000')),
            $this->job('issue', $part->id, $this->actor(self::ISSUE), $this->issueData('3.000')),
        ]);
        $this->statuses($results, [201, 409]);
        $this->assertParts($part, $wo, 3000, 1);
        $this->assertStock($item, $wo, '7.000');
        $this->assertStates($wo, $row, 'in_progress', 'converted_to_work_order', 2, 3);
    }

    public function test_competing_issues_cannot_overdraw_pt_stock_even_with_remaining_need(): void
    {
        [$part, $wo, $row, $item, $one] = $this->ready('4.000', '10.000');
        $results = $this->race([
            $this->job('issue', $part->id, $one, $this->issueData('3.000')),
            $this->job('issue', $part->id, $this->actor(self::ISSUE), $this->issueData('3.000')),
        ]);
        $this->statuses($results, [201, 409]);
        $this->assertParts($part, $wo, 3000, 1);
        $this->assertStock($item, $wo, '1.000');
        $this->assertStates($wo, $row, 'in_progress', 'converted_to_work_order', 2, 3);
    }

    public function test_identical_concurrent_issue_replays_one_source_and_movement(): void
    {
        [$part, $wo, , $item, $actor] = $this->ready();
        $job = $this->job('issue', $part->id, $actor, $this->issueData('1.125'));
        $results = $this->race([$job, $job]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertParts($part, $wo, 1125, 1);
        $this->assertStock($item, $wo, '8.875');
    }

    public function test_competing_returns_cannot_exceed_original_issue(): void
    {
        [$part, $wo, , $item, $actor] = $this->ready();
        $out = $this->issueNow($part, $actor, '3.000')['issue'];
        $results = $this->race([
            $this->job('return', $part->id, $this->actor(self::RETURN), $this->returnData((int) $out->id, '2.000')),
            $this->job('return', $part->id, $this->actor(self::RETURN), $this->returnData((int) $out->id, '2.000')),
        ]);
        $this->statuses($results, [201, 409]);
        $this->assertParts($part, $wo, 1000, 2);
        $this->assertStock($item, $wo, '9.000');
        $this->assertSame((int) $out->id, (int) $part->transactions()->where('transaction_type', 'return')->sole()->original_issue_id);
    }

    public function test_return_racing_with_close_never_creates_post_close_movement(): void
    {
        [$part, $wo, $row, $item, $actor, $pic] = $this->ready();
        $out = $this->issueNow($part, $actor, '3.000')['issue'];
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        $results = $this->race([
            $this->job('return', $part->id, $this->actor(self::RETURN), $this->returnData((int) $out->id, '1.000', 3)),
            $this->job('close', $wo->id, $this->actor(self::VERIFY), $this->verification()),
        ]);
        $this->assertSame(201, $results[1]['status'], json_encode($results));
        $this->assertContains($results[0]['status'], [201, 409], json_encode($results));
        $returned = $results[0]['status'] === 201;
        $this->assertParts($part, $wo, $returned ? 2000 : 3000, $returned ? 2 : 1);
        $this->assertStock($item, $wo, $returned ? '8.000' : '7.000');
        $this->assertStates($wo, $row, 'closed', 'closed', 4, 4);
    }

    public function test_competing_counts_with_same_expected_balance_have_one_adjustment(): void
    {
        [$part, $wo, , $item] = $this->ready();
        $results = $this->race([
            $this->job('count', $item->id, $this->actor(self::COUNT), $this->countData($item, $wo, '10.000', '8.000')),
            $this->job('count', $item->id, $this->actor(self::COUNT), $this->countData($item, $wo, '10.000', '9.000')),
        ]);
        $this->statuses($results, [201, 409]);
        $count = MaintenanceAtkCount::query()->where('item_id', $item->id)->sole();
        app(RecordMaintenanceAtkCount::class)->verify($count);
        $this->assertSame($results[0]['status'] === 201 ? '8.000' : '9.000', $count->counted_quantity);
        $this->assertStock($item, $wo, $count->counted_quantity);
        $this->assertSame(2, DB::table('stock_adjustments')->where('item_id', $item->id)->count());
        $this->assertSame(2, DB::table('stock_movements')->where('item_id', $item->id)->count());
        $this->assertParts($part, $wo, 0, 0);
    }

    public function test_identical_concurrent_count_replays_one_observation_and_adjustment(): void
    {
        [, $wo, , $item] = $this->ready();
        $job = $this->job('count', $item->id, $this->actor(self::COUNT), $this->countData($item, $wo, '10.000', '7.125'));
        $results = $this->race([$job, $job]);
        $this->statuses($results, [200, 201]);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $count = MaintenanceAtkCount::query()->where('item_id', $item->id)->sole();
        app(RecordMaintenanceAtkCount::class)->verify($count);
        $this->assertSame(2, DB::table('stock_adjustments')->where('item_id', $item->id)->count());
        $this->assertSame(2, DB::table('stock_movements')->where('item_id', $item->id)->count());
        $this->assertStock($item, $wo, '7.125');
    }

    public function test_issue_racing_with_count_uses_current_balance_without_lost_update(): void
    {
        [$part, $wo, $row, $item, $actor] = $this->ready();
        $results = $this->race([
            $this->job('issue', $part->id, $actor, $this->issueData('2.000')),
            $this->job('count', $item->id, $this->actor(self::COUNT), $this->countData($item, $wo, '10.000', '7.000')),
        ]);
        $this->assertSame(201, $results[0]['status'], json_encode($results));
        $this->assertContains($results[1]['status'], [201, 409], json_encode($results));
        $adjusted = $results[1]['status'] === 201;
        $this->assertStock($item, $wo, $adjusted ? '5.000' : '8.000');
        $this->assertSame($adjusted ? 1 : 0, MaintenanceAtkCount::query()->where('item_id', $item->id)->count());
        $this->assertSame($adjusted ? 3 : 2, DB::table('stock_movements')->where('item_id', $item->id)->count());
        if ($adjusted) {
            app(RecordMaintenanceAtkCount::class)->verify(MaintenanceAtkCount::query()->where('item_id', $item->id)->sole());
        }
        $this->assertParts($part, $wo, 2000, 1);
        $this->assertStates($wo, $row, 'in_progress', 'converted_to_work_order', 2, 3);
    }
}
