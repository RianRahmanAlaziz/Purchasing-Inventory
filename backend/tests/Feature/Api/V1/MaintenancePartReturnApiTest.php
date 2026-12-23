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

final class MaintenancePartReturnApiTest extends TestCase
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

    private const RETURN = [...self::READ, 'maintenance.work-orders.parts.return', 'maintenance.work-orders.parts.return-all-companies'];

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
                '2026_12_15_090031_register_maintenance_part_return_permissions.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->fixtureReady = true;
        }

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('part_return_'.Str::lower(Str::random(12)), 'web'));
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

    private function returnPayload(int $original, string $qty = '1.000', int $seq = 2): array
    {
        return ['original_issue_id' => $original, 'quantity' => $qty, 'expected_sequence_no' => $seq,
            'reason' => 'Unused part accepted by Warehouse', 'idempotency_key' => (string) Str::uuid()];
    }

    private function returnUrl(MaintenanceWorkOrder $wo, MaintenanceWorkOrderPart $part): string
    {
        return $this->partsUrl($wo).'/'.$part->id.'/return';
    }

    public function test_partial_return_and_reissue_respects_net_limit_and_same_company(): void
    {
        [$part, $wo, $row, $asset, $item, $warehouse] = $this->ready();
        $other = Company::query()->create(['name' => 'PT Other '.Str::random(12)]);
        app(StockService::class)->adjustTo($item->id, '0.000', '3.000', 'Other PT stock', $warehouse->id, (string) Str::uuid(), $other->id);
        $before = [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes()];
        $out = $this->issue($part, $warehouse, '5.250');
        $actor = $this->actor([...self::RETURN, 'inventory.view']);
        Sanctum::actingAs($actor);
        $payload = $this->returnPayload((int) $out['issue']->id, '2.125');
        $url = $this->returnUrl($wo, $part);
        $res = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.transaction_type', 'return')
            ->assertJsonPath('data.original_issue_id', (int) $out['issue']->id)
            ->assertJsonPath('data.quantity_change', '2.125')->assertJsonPath('data.balance_before', '4.750')
            ->assertJsonPath('data.balance_after', '6.875')->assertJsonPath('data.company_id', (int) $wo->company_id)
            ->assertJsonPath('data.created_by', (int) $actor->id)->assertJsonMissingPath('data.fingerprint');
        $this->assertSame($res->json('data'), $this->postJson($url, $payload)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame('6.875', $this->balance($item, $wo->company_id));
        $this->assertSame('3.000', $this->balance($item, $other->id));
        $this->assertSame('9.875', $item->fresh()->stock_quantity);
        $this->getJson('/api/v1/stock-movements?movement_type=maintenance_return&item_id='.$item->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.maintenance_part_issue_id', $res->json('data.id'));
        $this->issue($part, $warehouse, '2.125');
        $this->conflict(fn () => $this->issue($part, $warehouse, '0.001'));
        Sanctum::actingAs($this->actor(self::PART_READ));
        $this->getJson($this->partsUrl($wo))->assertOk()->assertJsonPath('data.0.qty_issued', '7.375')
            ->assertJsonPath('data.0.qty_returned', '2.125')->assertJsonPath('data.0.qty_net_issued', '5.250')
            ->assertJsonPath('data.0.qty_remaining', '0.000');
        $this->getJson($this->partsUrl($wo).'/'.$part->id.'/transactions')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.1.original_issue_id', (int) $out['issue']->id);
        $this->assertSame('4.750', $this->balance($item, $wo->company_id));
        $this->assertSame($before, [$wo->fresh()->getAttributes(), $row->transitions()->get()->map->getAttributes()->all(),
            $wo->events()->get()->map->getAttributes()->all(), $asset->fresh()->getAttributes()]);
    }

    public function test_multiple_returns_are_capped_per_original_not_by_total_issues(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $one = $this->issue($part, $warehouse, '1.125')['issue'];
        $two = $this->issue($part, $warehouse, '2.000')['issue'];
        Sanctum::actingAs($this->actor(self::RETURN));
        $url = $this->returnUrl($wo, $part);
        $ret = $this->postJson($url, $this->returnPayload((int) $one->id, '0.625'))->assertCreated()->json('data.id');
        $this->postJson($url, $this->returnPayload((int) $one->id, '0.501'))->assertConflict();
        $this->postJson($url, $this->returnPayload((int) $ret, '0.001'))->assertConflict();
        $this->postJson($url, $this->returnPayload((int) $one->id, '0.500'))->assertCreated();
        $this->postJson($url, $this->returnPayload((int) $one->id, '0.001'))->assertConflict();
        $this->postJson($url, $this->returnPayload((int) $two->id, '2.000'))->assertCreated();
        $this->assertSame('10.000', $this->balance($item, $wo->company_id));
        $this->assertSame(5, $part->transactions()->count());
    }

    public function test_nested_identity_and_original_issue_must_match_part(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        [$other, $otherWo, , , , $otherWarehouse] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        $foreign = $this->issue($other, $otherWarehouse)['issue'];
        Sanctum::actingAs($this->actor(self::RETURN));
        $this->postJson($this->returnUrl($otherWo, $part), $this->returnPayload((int) $out->id))->assertNotFound();
        $this->postJson($this->returnUrl($wo, $part), $this->returnPayload((int) $foreign->id))->assertConflict();
        $this->postJson($this->returnUrl($wo, $part), $this->returnPayload(999999999))->assertConflict();
        $this->assertSame(1, $part->transactions()->count());
        $this->assertSame('8.875', $this->balance($item, $wo->company_id));
    }

    public function test_completed_return_allowed_new_closed_return_denied_but_replay_survives(): void
    {
        [$part, $wo, , , $item, $warehouse, $pic] = $this->ready();
        $out = $this->issue($part, $warehouse, '2.000')['issue'];
        app(ExecuteMaintenanceWorkOrder::class)->execute((string) $wo->id, 'complete', $this->executionPayload(2, true), $pic);
        Sanctum::actingAs($this->actor(self::RETURN));
        $url = $this->returnUrl($wo, $part);
        $this->postJson($url, $this->returnPayload((int) $out->id))->assertConflict();
        $payload = $this->returnPayload((int) $out->id, '1.000', 3);
        $first = $this->postJson($url, $payload)->assertCreated();
        app(VerifyMaintenanceWorkOrder::class)->execute((string) $wo->id, 'close', $this->verification(), $this->actor(self::VERIFY));
        $this->postJson($url, $this->returnPayload((int) $out->id, '1.000', 4))->assertConflict();
        $this->assertSame($first->json('data'), $this->postJson($url, $payload)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->assertSame('9.000', $this->balance($item, $wo->company_id));
        $this->assertSame('closed', $wo->fresh()->status);
    }

    public function test_return_permissions_are_explicit_and_no_role_grants(): void
    {
        [$part, $wo, , , , $warehouse, $pic] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        $url = $this->returnUrl($wo, $part);
        $payload = $this->returnPayload((int) $out->id);
        $this->postJson($url, $payload)->assertUnauthorized();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090031_register_maintenance_part_return_permissions.php'))->up();
        foreach (['maintenance.work-orders.parts.return', 'maintenance.work-orders.parts.return-all-companies'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'web']);
        }
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        $actors = [$warehouse, $pic];
        foreach (self::RETURN as $permission) {
            $actors[] = $this->actor(array_values(array_diff(self::RETURN, [$permission])));
        }
        foreach ($actors as $actor) {
            Sanctum::actingAs($actor);
            $this->postJson($url, $payload)->assertForbidden();
        }
        $actor = $this->actor(self::RETURN);
        Sanctum::actingAs($actor);
        $this->postJson($url, $payload)->assertCreated();
        $actor->revokePermissionTo('maintenance.work-orders.parts.return');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($url, $payload)->assertForbidden();
    }

    public function test_strict_payload_and_cross_operation_key_reuse_are_rejected(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        $actor = $this->actor([...self::RETURN, ...self::ISSUE]);
        Sanctum::actingAs($actor);
        $url = $this->returnUrl($wo, $part);
        $payload = $this->returnPayload((int) $out->id);
        foreach (['company_id', 'item_id', 'actor_id', 'transaction_type', 'balance_after'] as $field) {
            $this->postJson($url, $payload + [$field => 1])->assertUnprocessable();
        }
        foreach ([['original_issue_id' => (string) $out->id], ['original_issue_id' => 0], ['quantity' => 1],
            ['quantity' => '0'], ['quantity' => '1.0001'], ['expected_sequence_no' => '2']] as $changes) {
            $this->postJson($url, array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->postJson($url, array_replace($payload, ['idempotency_key' => $out->idempotency_key]))->assertConflict();
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, array_replace($payload, ['quantity' => '0.500']))->assertConflict();
        $this->postJson($this->partsUrl($wo).'/'.$part->id.'/issue', array_replace($this->issuePayload(), ['idempotency_key' => $payload['idempotency_key']]))->assertConflict();
        $this->assertSame(2, $part->transactions()->count());
        $this->assertSame('9.875', $this->balance($item, $wo->company_id));
    }

    public function test_new_return_requires_eligible_sku_and_current_reviewed_company(): void
    {
        [$part, $wo, , $asset, $item, $warehouse] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        Sanctum::actingAs($this->actor(self::RETURN));
        $url = $this->returnUrl($wo, $part);
        foreach ([['is_active' => false], ['unit' => 'box'], ['item_type' => 'office_asset']] as $changes) {
            DB::table('items')->where('id', $item->id)->update($changes);
            $this->postJson($url, $this->returnPayload((int) $out->id))->assertConflict();
            DB::table('items')->where('id', $item->id)->update(['is_active' => true, 'unit' => 'pcs', 'item_type' => 'consumable']);
        }
        $other = Company::query()->create(['name' => 'PT Changed '.Str::random(12)]);
        $asset->forceFill(['company_id' => $other->id])->save();
        $this->postJson($url, $this->returnPayload((int) $out->id))->assertConflict();
        $this->assertSame('8.875', $this->balance($item, $wo->company_id));
        $this->assertSame(1, $part->transactions()->count());
    }

    public function test_corrupt_return_movement_blocks_replay_reads_and_issue(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        Sanctum::actingAs($this->actor(self::RETURN));
        $url = $this->returnUrl($wo, $part);
        $payload = $this->returnPayload((int) $out->id);
        $id = $this->postJson($url, $payload)->assertCreated()->json('data.stock_movement_id');
        DB::table('stock_movements')->where('id', $id)->update(['quantity_change' => '-1.000']);
        $this->postJson($url, $payload)->assertConflict();
        $this->conflict(fn () => $this->issue($part, $warehouse));
        Sanctum::actingAs($this->actor(self::PART_READ));
        $this->getJson($this->partsUrl($wo))->assertConflict();
        $this->getJson($this->partsUrl($wo).'/'.$part->id.'/transactions')->assertConflict();
        $this->assertSame('9.875', $this->balance($item, $wo->company_id));
    }

    public function test_return_failure_rolls_back_source_and_balance_then_retry_succeeds(): void
    {
        [$part, $wo, , , $item, $warehouse] = $this->ready();
        $out = $this->issue($part, $warehouse)['issue'];
        $actor = $this->actor(self::RETURN);
        $payload = $this->returnPayload((int) $out->id);
        $operation = fn () => app(StockService::class)->returnMaintenancePart((int) $part->id, (int) $out->id,
            $payload['quantity'], 2, $payload['reason'], (int) $actor->id, $payload['idempotency_key']);
        $dispatcher = StockMovement::getEventDispatcher();
        StockMovement::setEventDispatcher(clone $dispatcher);
        StockMovement::created(static function (): void { throw new RuntimeException('Synthetic return movement failure'); });
        try {
            try {
                $operation();
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $e) {
                $this->assertSame('Synthetic return movement failure', $e->getMessage());
            }
        } finally {
            StockMovement::setEventDispatcher($dispatcher);
        }
        $this->assertSame(1, $part->transactions()->count());
        $this->assertSame(0, StockMovement::query()->where('item_id', $item->id)->where('movement_type', 'maintenance_return')->count());
        $this->assertSame('8.875', $this->balance($item, $wo->company_id));
        $this->assertSame('8.875', $item->fresh()->stock_quantity);
        $this->assertFalse($operation()['replayed']);
        $this->assertSame('9.875', $item->fresh()->stock_quantity);
    }
}
