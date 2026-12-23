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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Support\MaintenancePartSchemaFixtures;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Item\Models\Item;
use Illuminate\Auth\Access\AuthorizationException;

final class MaintenancePartStockServiceTest extends TestCase
{
    use DatabaseTransactions, MaintenancePartSchemaFixtures;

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

    private const ISSUE = [...self::READ, 'maintenance.work-orders.parts.issue',
        'maintenance.work-orders.parts.issue-all-companies'];

    private bool $fixtureReady = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['maintenance.assets.view', 'maintenance.assets.view-all-companies']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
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
                '2026_12_15_090029_register_maintenance_part_issue_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('part_issue_'.Str::lower(Str::random(12)), 'web'));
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
        $company = Company::query()->create(['name' => 'PT Decision '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'DEC-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $owner->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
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
        return $this->actor([...self::EXECUTE, 'maintenance.work-orders.view-assigned']);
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

    private function ready(string $stock = '10.000', bool $started = true): array
    {
        [$wo, $row, $asset, $pic] = $this->assigned();
        $item = $this->sku();
        $warehouse = $this->actor(self::ISSUE);
        if ($stock !== '0.000') {
            app(StockService::class)->adjustTo($item->id, '0.000', $stock, 'Synthetic opening physical stock',
                $warehouse->id, (string) Str::uuid(), $wo->company_id);
        }
        $part = $this->part($wo, $item);
        if ($started) {
            app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        }
        return [$part, $wo, $row, $asset, $item, $warehouse, $pic];
    }

    private function issue(MaintenanceWorkOrderPart $part, User $actor, string $qty = '1.125', ?string $key = null,
        int $seq = 2, string $reason = 'Physical handover'): array
    {
        return app(StockService::class)->issueMaintenancePart((int) $part->id, $qty, $seq, $reason,
            (int) $actor->id, $key ?? (string) Str::uuid());
    }

    private function conflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected stock conflict.');
        } catch (StockConflictException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    private function balance(Item $item, int $company): string
    {
        return (string) DB::table('inventory_balances')->where('item_id', $item->id)
            ->where('company_id', $company)->value('quantity');
    }

    public function test_permission_registration_does_not_grant_roles_and_requires_explicit_scope(): void
    {
        [$part, , , , , $warehouse, $pic] = $this->ready();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090029_register_maintenance_part_issue_permissions.php'))->up();
        foreach (['maintenance.work-orders.parts.issue', 'maintenance.work-orders.parts.issue-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        $actors = [$pic, $this->actor(self::READ)];
        foreach (self::ISSUE as $permission) {
            $actors[] = $this->actor(array_values(array_diff(self::ISSUE, [$permission])));
        }
        $warehouse->forceFill(['is_active' => false])->save();
        $actors[] = $warehouse;
        foreach ($actors as $actor) {
            try {
                $this->issue($part, $actor);
                $this->fail('Expected forbidden handover.');
            } catch (AuthorizationException $e) {
                $this->assertInstanceOf(AuthorizationException::class, $e);
            }
        }
        $this->assertSame(0, $part->transactions()->count());
    }

    public function test_partial_handover_uses_existing_inventory_and_preserves_wo_history(): void
    {
        [$part, $wo, $row, $asset, $item, $warehouse] = $this->ready();
        $before = [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes(), $part->fresh()->getAttributes()];
        $other = Company::query()->create(['name' => 'PT Other '.Str::random(12)]);
        app(StockService::class)->adjustTo($item->id, '0.000', '2.500', 'Other PT stock',
            $warehouse->id, (string) Str::uuid(), $other->id);
        $first = $this->issue($part, $warehouse);
        $second = $this->issue($part, $warehouse, '4.125');
        $this->assertFalse($first['replayed']);
        $this->assertFalse($second['replayed']);
        $this->assertSame('1.125', $first['issue']->quantity);
        $this->assertSame('maintenance_out', $first['movement']->movement_type);
        $this->assertSame('-1.125', $first['movement']->quantity_change);
        $this->assertSame('10.000', $first['movement']->balance_before);
        $this->assertSame('8.875', $first['movement']->balance_after);
        $this->assertSame('4.750', $second['movement']->balance_after);
        $this->assertSame((int) $wo->company_id, (int) $second['movement']->company_id);
        $this->assertSame((int) $warehouse->id, (int) $second['movement']->created_by);
        $this->assertSame($second['issue']->id, $second['movement']->maintenance_part_issue_id);
        $this->assertSame('4.750', $this->balance($item, $wo->company_id));
        $this->assertSame('2.500', $this->balance($item, $other->id));
        $this->assertSame('7.250', $item->fresh()->stock_quantity);
        $this->assertSame(2, $part->transactions()->count());
        $this->assertSame($before, [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes(), $part->fresh()->getAttributes()]);
        $this->conflict(fn () => $this->issue($part, $warehouse, '0.001'));
        $this->assertSame('4.750', $this->balance($item, $wo->company_id));
    }

    public function test_insufficient_same_pt_stock_cannot_borrow_other_company_balance(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready('0.500');
        $other = Company::query()->create(['name' => 'PT Other '.Str::random(12)]);
        app(StockService::class)->adjustTo($item->id, '0.000', '20.000', 'Other PT stock',
            $warehouse->id, (string) Str::uuid(), $other->id);
        $this->conflict(fn () => $this->issue($part, $warehouse));
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame('0.500', $this->balance($item, $wo->company_id));
        $this->assertSame('20.500', $item->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->where('item_id', $item->id)->whereNotNull('maintenance_part_issue_id')->count());
    }

    public function test_exact_replay_and_global_key_conflict_do_not_double_issue(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $key = (string) Str::uuid();
        $first = $this->issue($part, $warehouse, '1.1', $key);
        $second = $this->issue($part, $warehouse, '1.100', strtoupper($key), reason: ' Physical handover ');
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['issue']->id, $second['issue']->id);
        $this->assertSame($first['movement']->id, $second['movement']->id);
        $this->conflict(fn () => $this->issue($part, $warehouse, '1.101', $key));
        $this->conflict(fn () => $this->issue($part, $this->actor(self::ISSUE), '1.100', $key));
        [$other, , , , , $otherWarehouse] = $this->ready();
        $this->conflict(fn () => $this->issue($other, $otherWarehouse, '1.100', $key));
        $this->assertSame(0, $other->transactions()->count());
        $this->assertSame(1, $part->transactions()->count());
        $this->assertSame('8.900', $this->balance($item, $wo->company_id));
    }

    public function test_state_and_sequence_guard_new_issue_but_historical_receipt_survives_close(): void
    {
        [$part, $wo, , , $item, $warehouse, $pic] = $this->ready(started: false);
        $this->conflict(fn () => $this->issue($part, $warehouse, seq: 1));
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        $this->conflict(fn () => $this->issue($part, $warehouse, seq: 1));
        $key = (string) Str::uuid();
        $first = $this->issue($part, $warehouse, key: $key);
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        $this->conflict(fn () => $this->issue($part, $warehouse, seq: 3));
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $this->verification(), $this->actor(self::VERIFY));
        $this->conflict(fn () => $this->issue($part, $warehouse, seq: 4));
        $replay = $this->issue($part, $warehouse, key: $key);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['movement']->id, $replay['movement']->id);
        $this->assertSame('8.875', $this->balance($item, $wo->company_id));
    }

    public function test_inactive_awaiting_receipt_asset_sku_and_changed_unit_are_rejected(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        foreach ([
            ['is_active' => false], ['awaiting_first_receipt' => true], ['item_type' => 'office_asset'], ['unit' => 'box'],
        ] as $changes) {
            DB::table('items')->where('id', $item->id)->update($changes);
            $this->conflict(fn () => $this->issue($part, $warehouse));
            DB::table('items')->where('id', $item->id)->update([
                'is_active' => true, 'awaiting_first_receipt' => false, 'item_type' => 'consumable', 'unit' => 'pcs',
            ]);
        }
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame('10.000', $this->balance($item, $wo->company_id));
    }

    public function test_current_asset_ownership_and_linked_history_are_required(): void
    {
        [$part, $wo, $row, $asset, $item, $warehouse] = $this->ready();
        $asset->forceFill(['is_active' => false])->save();
        $this->conflict(fn () => $this->issue($part, $warehouse));
        $other = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['is_active' => true, 'company_id' => $other->id])->save();
        $this->conflict(fn () => $this->issue($part, $warehouse));
        $asset->forceFill(['company_id' => $wo->company_id])->save();
        DB::table('maintenance_request_transitions')->where('request_id', $row->id)->where('sequence_no', 3)
            ->update(['fingerprint' => hash('sha256', 'corrupt fixture')]);
        $this->conflict(fn () => $this->issue($part, $warehouse));
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame('10.000', $this->balance($item, $wo->company_id));
    }

    public function test_invalid_quantities_reasons_and_keys_are_rejected_without_mutation(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        foreach (['-1', '1.0001', '1e2', '1000000000000000'] as $quantity) {
            try {
                $this->issue($part, $warehouse, $quantity);
                $this->fail('Expected decimal validation.');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->conflict(fn () => $this->issue($part, $warehouse, '0'));
        $this->conflict(fn () => $this->issue($part, $warehouse, key: 'not-a-uuid'));
        $this->conflict(fn () => $this->issue($part, $warehouse, reason: ' '));
        $this->conflict(fn () => $this->issue($part, $warehouse, seq: 0));
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame('10.000', $this->balance($item, $wo->company_id));
    }

    public function test_corrupt_or_missing_prior_movement_blocks_new_issue_and_replay(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $key = (string) Str::uuid();
        $first = $this->issue($part, $warehouse, key: $key);
        DB::table('stock_movements')->where('id', $first['movement']->id)->update(['quantity_change' => '-1.000']);
        $this->conflict(fn () => $this->issue($part, $warehouse, key: $key));
        $this->conflict(fn () => $this->issue($part, $warehouse));
        DB::table('stock_movements')->where('id', $first['movement']->id)->delete();
        $this->conflict(fn () => $this->issue($part, $warehouse, key: $key));
        $this->assertSame(1, $part->transactions()->count());
        $this->assertSame('8.875', $this->balance($item, $wo->company_id));
    }

    public function test_failure_after_movement_insert_rolls_back_source_balance_and_audit(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $key = (string) Str::uuid();
        $dispatcher = StockMovement::getEventDispatcher();
        StockMovement::setEventDispatcher(clone $dispatcher);
        StockMovement::created(static function (): void {
            throw new RuntimeException('Synthetic maintenance movement failure');
        });
        try {
            try {
                $this->issue($part, $warehouse, key: $key);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $e) {
                $this->assertSame('Synthetic maintenance movement failure', $e->getMessage());
            }
        } finally {
            StockMovement::setEventDispatcher($dispatcher);
        }
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame(0, StockMovement::query()->where('item_id', $item->id)->whereNotNull('maintenance_part_issue_id')->count());
        $this->assertSame('10.000', $this->balance($item, $wo->company_id));
        $this->assertSame('10.000', $item->fresh()->stock_quantity);
        $this->assertFalse($this->issue($part, $warehouse, key: $key)['replayed']);
    }

    public function test_cancellation_refuses_existing_part_transaction_even_if_header_unstarted(): void
    {
        [$part, $wo, $row] = $this->ready(started: false);
        // Synthetic inconsistent source only; normal service refuses issue
        // before start. Planning alone would not block cancellation.
        $this->transactionRecord($part);
        try {
            app(CancelMaintenanceWorkOrder::class)->execute((string) $wo->id, $this->cancellation(1), $this->actor(self::CANCEL));
            $this->fail('Expected protected part history.');
        } catch (MaintenanceRequestConflict $e) {
            $this->assertStringContainsString('spare part', $e->getMessage());
        }
        $this->assertSame('assigned', $wo->fresh()->status);
        $this->assertSame(3, $row->transitions()->count());
        $this->assertSame(1, $part->transactions()->count());
    }
}
