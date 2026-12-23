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

final class MaintenancePartApiTest extends TestCase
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

    private const PLAN = [...self::READ, 'maintenance.work-orders.parts.plan', 'maintenance.work-orders.parts.plan-all-companies'];
    private const PART_READ = [...self::READ, 'maintenance.work-orders.parts.view'];

    private bool $fixtureReady = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        // The integration test also exercises the existing Inventory movement API.
        // Register its permission inside the test transaction, not via role seeding.
        app(ModulePermissionRegistrar::class)->register([
            'maintenance.assets.view', 'maintenance.assets.view-all-companies', 'inventory.view',
        ]);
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
                '2026_12_15_090030_register_maintenance_part_planning_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('part_api_'.Str::lower(Str::random(12)), 'web'));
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

    private function planPayload(Item $item, int $seq = 0, string $qty = '5.250'): array
    {
        return ['item_id' => (int) $item->id, 'quantity' => $qty, 'expected_sequence_no' => $seq,
            'reason' => 'Authorized need', 'idempotency_key' => (string) Str::uuid()];
    }

    private function issuePayload(int $seq = 2, string $qty = '1.125'): array
    {
        return ['quantity' => $qty, 'expected_sequence_no' => $seq, 'reason' => 'Physical handover',
            'idempotency_key' => (string) Str::uuid()];
    }

    private function partsUrl(MaintenanceWorkOrder $wo): string
    {
        return $this->endpoint($wo, 'parts');
    }

    public function test_planning_is_idempotent_immutable_and_does_not_reserve_stock(): void
    {
        [$wo, $row] = $this->converted();
        $item = $this->sku();
        $before = $item->fresh()->getAttributes();
        $planner = $this->actor(self::PLAN);
        Sanctum::actingAs($planner);
        $payload = $this->planPayload($item);
        $url = $this->partsUrl($wo);
        $first = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.qty_requested', '5.250')
            ->assertJsonPath('data.authorized_by', (int) $planner->id)->assertJsonPath('data.unit', 'pcs')
            ->assertJsonMissingPath('data.idempotency_key')->assertJsonMissingPath('data.fingerprint');
        $this->assertSame($first->json('data'), $this->postJson($url, $payload)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->postJson($url, array_replace($payload, ['quantity' => '6.000']))->assertConflict();
        $this->postJson($url, $this->planPayload($item))->assertConflict();
        $this->assertSame(1, $wo->parts()->count());
        $this->assertSame(0, $wo->parts()->sole()->transactions()->count());
        $this->assertSame($before, $item->fresh()->getAttributes());
        $this->assertTrue($item->fresh()->unitIsLocked());
        $this->assertSame(0, StockMovement::query()->where('item_id', $item->id)->count());
        $this->assertSame(3, $row->transitions()->count());
        $this->assertSame('draft', $wo->fresh()->status);
    }

    public function test_issue_api_uses_existing_service_and_replays_receipt(): void
    {
        [$wo, , , $pic] = $this->assigned();
        $item = $this->sku();
        $warehouse = $this->actor([...self::ISSUE, 'inventory.view']);
        app(StockService::class)->adjustTo($item->id, '0.000', '10.000', 'Opening stock', $warehouse->id, (string) Str::uuid(), $wo->company_id);
        Sanctum::actingAs($this->actor(self::PLAN));
        $url = $this->partsUrl($wo);
        $id = $this->postJson($url, $this->planPayload($item, 1))->assertCreated()->json('data.id');
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        Sanctum::actingAs($warehouse);
        $payload = $this->issuePayload();
        $first = $this->postJson($url.'/'.$id.'/issue', $payload)->assertCreated()
            ->assertJsonPath('data.quantity_change', '-1.125')->assertJsonPath('data.balance_after', '8.875')
            ->assertJsonPath('data.company_id', (int) $wo->company_id)->assertJsonPath('meta.replayed', false);
        $this->assertSame($first->json('data'), $this->postJson($url.'/'.$id.'/issue', $payload)->assertOk()
            ->assertJsonPath('meta.replayed', true)->json('data'));
        $this->postJson($url.'/'.$id.'/issue', $this->issuePayload(qty: '4.126'))->assertConflict();
        $this->assertSame('8.875', $item->fresh()->stock_quantity);
        $this->getJson('/api/v1/stock-movements?movement_type=maintenance_out&item_id='.$item->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.maintenance_part_issue_id', $first->json('data.id'));
    }

    public function test_read_projection_and_assigned_scope_do_not_disclose_warehouse_balance(): void
    {
        $pic = $this->actor([...self::EXECUTE, ...self::ASSIGNED_READ, 'maintenance.work-orders.parts.view']);
        [$wo] = $this->assigned(pic: $pic);
        $item = $this->sku();
        $warehouse = $this->actor(self::ISSUE);
        app(StockService::class)->adjustTo($item->id, '0.000', '10.000', 'Opening', $warehouse->id, (string) Str::uuid(), $wo->company_id);
        Sanctum::actingAs($this->actor(self::PLAN));
        $url = $this->partsUrl($wo);
        $id = $this->postJson($url, $this->planPayload($item, 1))->assertCreated()->json('data.id');
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'start', $this->executionPayload(), $pic);
        $this->issue(MaintenanceWorkOrderPart::query()->findOrFail($id), $warehouse);
        Sanctum::actingAs($this->actor(self::PART_READ));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.qty_issued', '1.125')->assertJsonPath('data.0.qty_remaining', '4.125');
        $this->getJson($url.'/'.$id.'/transactions')->assertOk()->assertJsonPath('data.0.balance_after', '8.875');
        Sanctum::actingAs($pic);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.0.authorized_by')->assertJsonMissingPath('data.0.reason');
        $this->getJson($url.'/'.$id.'/transactions')->assertOk()->assertJsonPath('data.0.quantity', '1.125')
            ->assertJsonMissingPath('data.0.balance_after')->assertJsonMissingPath('data.0.stock_movement_id')
            ->assertJsonMissingPath('data.0.created_by');
        [$other] = $this->assigned();
        $this->getJson($this->partsUrl($other))->assertNotFound();
        $this->postJson($url.'/'.$id.'/issue', $this->issuePayload())->assertForbidden();
    }

    public function test_permissions_are_separate_and_do_not_grant_roles(): void
    {
        [$wo] = $this->converted();
        $item = $this->sku();
        $url = $this->partsUrl($wo);
        $this->postJson($url, $this->planPayload($item))->assertUnauthorized();
        $this->getJson($url)->assertUnauthorized();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090030_register_maintenance_part_planning_permissions.php'))->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        foreach ([self::READ, self::ISSUE, self::PART_READ] as $permissions) {
            Sanctum::actingAs($this->actor($permissions));
            $this->postJson($url, $this->planPayload($item))->assertForbidden();
        }
        Sanctum::actingAs($this->actor(self::PLAN));
        $id = $this->postJson($url, $this->planPayload($item))->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$id.'/issue', $this->issuePayload())->assertForbidden();
        $this->getJson($url)->assertForbidden();
    }

    public function test_nested_part_identity_and_strict_json_are_enforced(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        [$other] = $this->converted();
        Sanctum::actingAs($warehouse);
        $url = $this->partsUrl($wo).'/'.$part->id.'/issue';
        $this->postJson($this->partsUrl($other).'/'.$part->id.'/issue', $this->issuePayload())->assertNotFound();
        foreach (['company_id', 'actor_id', 'item_id', 'balance_before', 'transaction_type'] as $field) {
            $this->postJson($url, $this->issuePayload() + [$field => 1])->assertUnprocessable();
        }
        foreach ([['quantity' => 1.125], ['quantity' => '0'], ['quantity' => '1.0001'], ['expected_sequence_no' => '2']] as $changes) {
            $this->postJson($url, array_replace($this->issuePayload(), $changes))->assertUnprocessable();
        }
        $this->postJson($url.'?company_id=1', $this->issuePayload())->assertUnprocessable();
        Sanctum::actingAs($this->actor(self::PART_READ));
        $this->getJson($this->partsUrl($other).'/'.$part->id.'/transactions')->assertNotFound();
        $this->assertSame(0, $part->transactions()->count());
        $this->assertSame('10.000', $item->fresh()->stock_quantity);
    }

    public function test_planning_rejects_stale_state_invalid_sku_and_master_spoofing(): void
    {
        [$wo] = $this->converted();
        $item = $this->sku();
        $url = $this->partsUrl($wo);
        Sanctum::actingAs($this->actor(self::PLAN));
        $this->postJson($url, $this->planPayload($item, 1))->assertConflict();
        foreach (['unit', 'company_id', 'authorized_by', 'qty_requested'] as $field) {
            $this->postJson($url, $this->planPayload($item) + [$field => 1])->assertUnprocessable();
        }
        $this->postJson($url, array_replace($this->planPayload($item), ['item_id' => (string) $item->id]))->assertUnprocessable();
        $item->forceFill(['is_active' => false])->save();
        $this->postJson($url, $this->planPayload($item))->assertConflict();
        $item->forceFill(['is_active' => true, 'item_type' => 'office_asset'])->save();
        $this->postJson($url, $this->planPayload($item))->assertConflict();
        $this->assertSame(0, $wo->parts()->count());
    }

    public function test_planning_allows_no_stock_and_cancellation_retains_plan(): void
    {
        [$wo, $row] = $this->converted();
        $item = $this->sku();
        $item->forceFill(['awaiting_first_receipt' => true])->save();
        $planner = $this->actor(self::PLAN);
        Sanctum::actingAs($planner);
        $url = $this->partsUrl($wo);
        $payload = $this->planPayload($item);
        $this->postJson($url, $payload)->assertCreated();
        app(CancelMaintenanceWorkOrder::class)->execute((string) $wo->id, $this->cancellation(), $this->actor(self::CANCEL));
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson($url, $this->planPayload($this->sku(), 1))->assertConflict();
        Sanctum::actingAs($this->actor(self::PART_READ));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.qty_remaining', '5.250');
        $this->assertSame(4, $row->transitions()->count());
        $this->assertSame(0, StockMovement::query()->where('item_id', $item->id)->count());
    }

    public function test_corrupt_movement_blocks_read_and_new_issue(): void
    {
        [$part, $wo, , , , $warehouse] = $this->ready();
        $result = $this->issue($part, $warehouse);
        DB::table('stock_movements')->where('id', $result['movement']->id)->update(['quantity_change' => '-1.000']);
        Sanctum::actingAs($this->actor(self::PART_READ));
        $url = $this->partsUrl($wo);
        $this->getJson($url)->assertConflict();
        $this->getJson($url.'/'.$part->id.'/transactions')->assertConflict();
        Sanctum::actingAs($warehouse);
        $this->postJson($url.'/'.$part->id.'/issue', $this->issuePayload())->assertConflict();
    }

    public function test_history_pagination_and_read_permission_revocation(): void
    {
        [$part, $wo, , , , $warehouse] = $this->ready();
        $this->issue($part, $warehouse);
        $this->issue($part, $warehouse);
        $reader = $this->actor(self::PART_READ);
        Sanctum::actingAs($reader);
        $url = $this->partsUrl($wo).'/'.$part->id.'/transactions';
        $this->getJson($url.'?page=2&per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.pagination.total', 2);
        foreach (['page=0', 'per_page=101', 'actor_id=1'] as $filter) {
            $this->getJson($url.'?'.$filter)->assertUnprocessable();
        }
        $reader->revokePermissionTo('maintenance.work-orders.parts.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson($url)->assertForbidden();
    }
}
