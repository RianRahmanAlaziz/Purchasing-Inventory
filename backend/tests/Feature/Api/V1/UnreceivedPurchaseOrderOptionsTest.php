<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Purchasing\Models\Order;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class UnreceivedPurchaseOrderOptionsTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    private Supplier $supplier;

    private Item $item;

    private User $staff;

    private int $poSerial = 0;

    private int $receiptSerial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        foreach (['po.view', 'inventory.view', 'grn.create'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::findOrCreate('unreceived_po_options_viewer', 'web');
        $role->syncPermissions(['po.view']);
        $this->staff = User::factory()->create(['is_active' => true])->assignRole($role);
        $category = Category::query()->create(['code' => 'RECEIVING-OPTIONS', 'name' => 'Receiving Options', 'is_active' => true]);
        $this->item = Item::query()->create(['category_id' => $category->id, 'sku' => 'RECEIVING-OPTIONS', 'name' => 'Barang Pilihan', 'unit' => 'pcs', 'is_active' => true]);
        $this->company = Company::query()->create(['name' => 'PT Uji Pilihan PO', 'address' => 'Alamat pengujian']);
        $this->supplier = Supplier::query()->create([
            'code' => 'PO-OPTIONS-SUP', 'name' => 'Supplier Pilihan PO',
            'normalized_name' => 'supplier pilihan po', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function login(?User $actor = null): void
    {
        Sanctum::actingAs($actor ?? $this->staff, ['*']);
    }

    private function po(string $status = 'sent', bool $gmApproval = false): PurchaseOrder
    {
        $po = PurchaseOrder::query()->create([
            'po_number' => 'PO-OPTIONS-'.(++$this->poSerial),
            'company_id' => $this->company->id, 'company_snapshot' => ['name' => $this->company->name],
            'supplier_id' => $this->supplier->id, 'created_by' => $this->staff->id,
            'supplier_name_snapshot' => $this->supplier->name, 'supplier_code_snapshot' => $this->supplier->code,
            'requested_for_employee_name_snapshot' => 'Pemohon Pengujian',
            'requested_for_department_name_snapshot' => 'Operasional',
            'order_date' => '2026-11-30', 'status' => $status,
            'total_amount' => $gmApproval ? '25000000.00' : '1000000.00',
            'approval_basis_amount' => $gmApproval ? '25000000.00' : '1000000.00',
            'approval_threshold_amount' => '20000000.00', 'requires_gm_approval' => $gmApproval,
        ]);
        $po->items()->create(['item_id' => $this->item->id, 'item_sku_snapshot' => $this->item->sku, 'item_name_snapshot' => $this->item->name, 'unit_snapshot' => 'pcs', 'quantity' => '10.000', 'unit_price' => '100000.00', 'line_subtotal' => '1000000.00']);
        Order::query()->create(['purchase_order_id' => $po->id, 'status' => 'pending']);
        if ($gmApproval) {
            $po->approvals()->create(['step_order' => 2, 'role_name' => 'general_manager', 'status' => 'approved']);
        }

        return $po;
    }

    private function receipt(PurchaseOrder $po, string $status = 'partially_received', ?string $received = null): GoodsReceipt
    {
        $receipt = GoodsReceipt::query()->create([
            'grn_number' => 'GRN-PO-OPTIONS-'.(++$this->receiptSerial),
            'purchase_order_id' => $po->id, 'company_id' => $this->company->id,
            'created_by' => $this->staff->id, 'received_date' => '2026-11-30', 'status' => $status,
            'confirmed_by' => $status === 'pending' ? null : $this->staff->id,
            'confirmed_at' => $status === 'pending' ? null : now(),
        ]);
        $receipt->items()->create(['purchase_order_item_id' => $po->items()->sole()->id, 'qty_received' => $received ?? ($status === 'fully_received' ? '10.000' : ($status === 'discrepancy' ? '5.000' : '4.000')), 'qty_damaged' => $status === 'discrepancy' ? '1.000' : '0.000']);

        return $receipt;
    }

    public function test_unused_sent_and_supplier_received_orders_remain_available_with_existing_status_filter(): void
    {
        $sent = $this->po();
        $supplierReceived = $this->po('received_by_supplier');
        $this->po('approved');
        $this->login();

        foreach (['sent' => $sent, 'received_by_supplier' => $supplierReceived] as $status => $po) {
            $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status='.$status)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $po->id)
                ->assertJsonPath('meta.pagination.total', 1);
        }
    }

    public function test_only_fully_received_po_is_hidden_while_pending_partial_and_damaged_remain(): void
    {
        $unused = $this->po();
        $receipts = [];
        foreach (['pending', 'partially_received', 'fully_received', 'discrepancy'] as $status) {
            $receipts[] = $this->receipt($this->po(), $status);
        }
        $this->login();

        $result = $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status=sent')->assertOk()
            ->assertJsonCount(4, 'data')->assertJsonPath('meta.pagination.total', 4);
        $expected = [$unused->id];
        foreach ($receipts as $receipt) {
            if ($receipt->status !== 'fully_received') {
                $expected[] = $receipt->purchase_order_id;
            }
        }
        rsort($expected, SORT_NUMERIC);
        $this->assertSame($expected, array_column($result->json('data'), 'id'));

        $this->assertSame(4, GoodsReceipt::query()->count());
        foreach ($receipts as $receipt) {
            $this->assertSame($receipt->status, $receipt->fresh()->status);
        }
    }

    public function test_exclusion_runs_on_server_before_pagination_and_total_count(): void
    {
        $oldestUnused = $this->po();
        $newestUnused = $this->po();
        for ($number = 0; $number < 5; $number++) {
            $this->receipt($this->po(), 'fully_received');
        }
        $this->login();

        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status=sent&per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $newestUnused->id)
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.last_page', 2);
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status=sent&per_page=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $oldestUnused->id)
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.current_page', 2);
    }

    public function test_default_list_and_disabled_filter_still_include_previously_received_orders(): void
    {
        $unused = $this->po();
        $used = $this->po();
        $this->receipt($used);
        $this->login();

        foreach (['', '&without_goods_receipts=0'] as $flag) {
            $response = $this->getJson('/api/v1/purchase-orders?status=sent'.$flag)->assertOk()
                ->assertJsonCount(2, 'data')->assertJsonPath('meta.pagination.total', 2);
            $this->assertSame([$used->id, $unused->id], array_column($response->json('data'), 'id'));
        }
    }

    public function test_filter_preserves_authentication_and_po_view_permission(): void
    {
        $po = $this->po();
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1')->assertUnauthorized();

        $role = Role::findOrCreate('unreceived_po_inventory_only', 'web');
        $role->syncPermissions(['inventory.view']);
        $this->login(User::factory()->create(['is_active' => true])->assignRole($role));
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1')->assertForbidden();

        $this->login();
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1')->assertOk()
            ->assertJsonPath('data.0.id', $po->id);
    }

    public function test_receiving_operator_can_choose_remaining_po_without_po_view_or_financial_data(): void
    {
        $partial = $this->po();
        $this->receipt($partial);
        $complete = $this->po();
        $this->receipt($complete, 'fully_received');
        $role = Role::findOrCreate('receiving_options_operator', 'web');
        $role->syncPermissions(['grn.create']);
        $this->login(User::factory()->create(['is_active' => true])->assignRole($role));

        $this->getJson('/api/v1/purchase-orders')->assertForbidden();
        $this->getJson('/api/v1/goods-receipts/purchase-orders')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $partial->id)
            ->assertJsonMissingPath('data.0.total_amount')->assertJsonMissingPath('data.0.approvals');
        $this->getJson('/api/v1/goods-receipts/purchase-orders/'.$partial->id)->assertOk()
            ->assertJsonPath('data.company_id', $this->company->id)
            ->assertJsonPath('data.items.0.remaining_quantity', '6.000')
            ->assertJsonMissingPath('data.items.0.unit_price')->assertJsonMissingPath('data.total_amount');
    }

    public function test_receiving_lookup_requires_receiving_permission_and_ignores_pending_quantities(): void
    {
        $po = $this->po();
        $this->receipt($po, 'pending', '10.000');
        $this->getJson('/api/v1/goods-receipts/purchase-orders')->assertUnauthorized();
        $this->login();
        $this->getJson('/api/v1/goods-receipts/purchase-orders')->assertForbidden();
        $role = Role::findOrCreate('receiving_lookup_only', 'web');
        $role->syncPermissions(['grn.create']);
        $this->login(User::factory()->create(['is_active' => true])->assignRole($role));
        $this->getJson('/api/v1/goods-receipts/purchase-orders/'.$po->id)->assertOk()
            ->assertJsonPath('data.items.0.remaining_quantity', '10.000');
    }

    public function test_accumulated_usable_receipts_hide_po_even_when_last_receipt_contains_damage(): void
    {
        $po = $this->po();
        $this->receipt($po, 'partially_received', '4.000');
        $this->receipt($po, 'discrepancy', '7.000');
        $this->login();
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_filter_intersects_existing_gm_scope_without_exposing_hr_only_orders(): void
    {
        $hrOnly = $this->po();
        $unusedGmOrder = $this->po(gmApproval: true);
        $usedGmOrder = $this->po(gmApproval: true);
        $this->receipt($usedGmOrder, 'fully_received');
        $role = Role::findOrCreate('general_manager', 'web');
        $role->syncPermissions(['po.view']);
        $this->login(User::factory()->create(['is_active' => true])->assignRole($role));

        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status=sent')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unusedGmOrder->id)
            ->assertJsonPath('meta.pagination.total', 1);
        $response = $this->getJson('/api/v1/purchase-orders?without_goods_receipts=0&status=sent')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.pagination.total', 2);
        $this->assertSame([$usedGmOrder->id, $unusedGmOrder->id], array_column($response->json('data'), 'id'));

        $this->login();
        $response = $this->getJson('/api/v1/purchase-orders?without_goods_receipts=1&status=sent')->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertSame([$unusedGmOrder->id, $hrOnly->id], array_column($response->json('data'), 'id'));
    }

    public function test_filter_rejects_non_boolean_input(): void
    {
        $this->login();
        $this->getJson('/api/v1/purchase-orders?without_goods_receipts=invalid')->assertUnprocessable()
            ->assertJsonValidationErrors('without_goods_receipts');
    }
}
