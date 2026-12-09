<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Distribution\Models\Distribution;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Purchasing\Actions\PurchaseOrderWorkflow;
use App\Domain\Purchasing\Actions\SaveDraftPurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Receiving\Actions\ConfirmGoodsReceipt;
use App\Domain\Receiving\Actions\SaveGoodsReceipt;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Transfer\Actions\TransferWorkflow;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MultiCompanyInventoryTest extends TestCase
{
    use DatabaseTransactions;

    private Company $ga;

    private Company $k35;

    private Item $item;

    private User $operator;

    private int $roleSerial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);

        foreach (['inventory.view', 'inventory.adjust', 'inventory.reconcile', 'items.view', 'po.approve.hr', 'distribution.send'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->ga = Company::query()->create(['name' => 'PT GA Pengujian', 'address' => 'Alamat GA']);
        $this->k35 = Company::query()->create(['name' => 'PT K35 Pengujian', 'address' => 'Alamat K35']);
        $category = Category::query()->create(['code' => 'MC-CAT', 'name' => 'Barang Multi PT', 'is_active' => true]);
        $this->item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'MC-001', 'name' => 'Kertas Multi PT',
            'unit' => 'rim', 'item_type' => 'consumable', 'is_active' => true,
        ]);
        $this->operator = $this->actor(['inventory.view', 'inventory.adjust', 'inventory.reconcile', 'items.view']);
        Sanctum::actingAs($this->operator, ['*']);
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $role = Role::findOrCreate('multi_company_test_'.(++$this->roleSerial), 'web');
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function quantity(?Company $company): string
    {
        return (string) (DB::table('inventory_balances')->where('item_id', $this->item->id)
            ->where('location_key', $company?->id ?? 0)->value('quantity') ?? '0.000');
    }

    private function adjust(Company $company, string $expected, string $target, ?string $key = null)
    {
        return $this->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson('/api/v1/items/'.$this->item->id.'/stock-adjustments', [
                'company_id' => $company->id, 'expected_quantity' => $expected,
                'target_quantity' => $target, 'reason' => 'Hasil stock opname per PT',
            ]);
    }

    public function test_reconciliation_rejects_leading_zero_quantity_as_validation_error(): void
    {
        $this->legacyStock();
        $this->postJson('/api/v1/inventory/reconcile', [
            'item_id' => $this->item->id, 'company_id' => $this->ga->id, 'quantity' => '001.000',
            'reason' => 'Alokasi fisik stok lama', 'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertSame('10.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame(0, DB::table('stock_movements')->where('movement_type', 'allocation_out')->count());
    }

    private function legacyStock(string $quantity = '10.000'): void
    {
        app(StockService::class)->adjustTo(
            (int) $this->item->id, '0.000', $quantity, 'Saldo lama belum diketahui PT',
            (int) $this->operator->id, (string) Str::uuid(),
        );
    }

    private function reconcilePayload(string $quantity = '3.000'): array
    {
        return [
            'item_id' => $this->item->id, 'company_id' => $this->k35->id,
            'quantity' => $quantity, 'reason' => 'Rekonsiliasi berdasarkan pemeriksaan fisik',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_adjustment_is_scoped_to_pt_and_total_is_a_projection(): void
    {
        $this->adjust($this->ga, '0.000', '10.000')->assertCreated();
        $this->adjust($this->k35, '0.000', '3.250')->assertCreated();

        $this->assertSame('10.000', $this->quantity($this->ga));
        $this->assertSame('3.250', $this->quantity($this->k35));
        $this->assertSame('13.250', (string) $this->item->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $this->item->id, 'company_id' => $this->k35->id,
            'quantity_change' => '3.250', 'balance_before' => '0.000', 'balance_after' => '3.250',
        ]);
        $this->getJson('/api/v1/items?search=MC-001&company_id='.$this->k35->id)->assertOk()
            ->assertJsonPath('data.0.stock_quantity', '3.250')
            ->assertJsonPath('data.0.total_stock_quantity', '13.250');
    }

    public function test_item_company_filter_requires_a_registered_balance_and_combines_with_low_stock(): void
    {
        $this->item->update(['name' => 'PTFILTER GA saja', 'minimum_stock' => '2.000']);
        $makeItem = fn (string $sku, string $name, string $minimum = '2.000'): Item => Item::query()->create([
            'category_id' => $this->item->category_id, 'sku' => $sku, 'name' => 'PTFILTER '.$name,
            'unit' => 'pcs', 'item_type' => 'consumable', 'minimum_stock' => $minimum, 'is_active' => true,
        ]);
        $k35Only = $makeItem('PTFILTER-K35', 'K35 saja');
        $shared = $makeItem('PTFILTER-SHARED', 'dua PT');
        $zero = $makeItem('PTFILTER-ZERO', 'saldo GA habis', '0.000');
        $unallocated = $makeItem('PTFILTER-LEGACY', 'belum dialokasikan');
        $unregistered = $makeItem('PTFILTER-MASTER', 'master tanpa saldo');
        $stock = app(StockService::class);
        foreach ([
            [$this->item, $this->ga, '0.000', '5.000'],
            [$k35Only, $this->k35, '0.000', '1.000'],
            [$shared, $this->ga, '0.000', '1.000'],
            [$shared, $this->k35, '0.000', '9.000'],
            [$zero, $this->ga, '0.000', '1.000'],
            [$zero, $this->ga, '1.000', '0.000'],
            [$unallocated, null, '0.000', '5.000'],
        ] as [$item, $company, $expected, $target]) {
            $stock->adjustTo((int) $item->id, $expected, $target, 'Saldo pengujian filter PT',
                (int) $this->operator->id, (string) Str::uuid(), $company?->id);
        }
        $balanceSnapshot = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $movementCount = DB::table('stock_movements')->count();
        $url = '/api/v1/items?search=PTFILTER';

        $global = $this->getJson($url)->assertOk()->assertJsonPath('meta.pagination.total', 6);
        $this->assertEqualsCanonicalizing(
            [$this->item->id, $k35Only->id, $shared->id, $zero->id, $unallocated->id, $unregistered->id],
            array_column($global->json('data'), 'id'),
        );
        $ga = $this->getJson($url.'&company_id='.$this->ga->id)->assertOk()->assertJsonPath('meta.pagination.total', 3);
        $this->assertEqualsCanonicalizing([$this->item->id, $shared->id, $zero->id], array_column($ga->json('data'), 'id'));
        $gaRows = collect($ga->json('data'))->keyBy('id');
        $this->assertSame('1.000', $gaRows[$shared->id]['stock_quantity']);
        $this->assertSame('10.000', $gaRows[$shared->id]['total_stock_quantity']);
        $this->assertSame('0.000', $gaRows[$zero->id]['stock_quantity']);

        $k35 = $this->getJson($url.'&company_id='.$this->k35->id)->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->assertEqualsCanonicalizing([$k35Only->id, $shared->id], array_column($k35->json('data'), 'id'));
        foreach ([
            [$this->ga, '1', [$shared->id, $zero->id]],
            [$this->ga, '0', [$this->item->id]],
            [$this->k35, '1', [$k35Only->id]],
            [$this->k35, '0', [$shared->id]],
        ] as [$company, $lowStock, $expectedIds]) {
            $filtered = $this->getJson($url.'&company_id='.$company->id.'&low_stock='.$lowStock)->assertOk()
                ->assertJsonPath('meta.pagination.total', count($expectedIds));
            $this->assertEqualsCanonicalizing($expectedIds, array_column($filtered->json('data'), 'id'));
        }
        $this->getJson($url.'&company_id='.$this->ga->id.'&per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.pagination.total', 3)->assertJsonPath('meta.pagination.last_page', 2);
        $this->getJson($url.'&company_id='.$this->ga->id.'&per_page=2&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->item->id);
        $this->assertSame($balanceSnapshot, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
    }

    public function test_company_item_membership_keeps_exhausted_source_and_adds_transfer_destination_only_on_receipt(): void
    {
        $this->operator->givePermissionTo(['inventory.transfer.create', 'inventory.transfer.send', 'inventory.transfer.receive']);
        $this->adjust($this->ga, '0.000', '3.000')->assertCreated();
        $workflow = app(TransferWorkflow::class);
        $transfer = $workflow->save([
            'from_company_id' => $this->ga->id, 'to_company_id' => $this->k35->id,
            'items' => [['item_id' => $this->item->id, 'quantity' => '3.000']],
        ], $this->operator);
        $workflow->send($transfer, $this->operator);

        $url = '/api/v1/items?search=MC-001&company_id=';
        $this->getJson($url.$this->ga->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_quantity', '0.000');
        $this->getJson($url.$this->k35->id)->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.pagination.total', 0);
        $workflow->receive($transfer, $this->operator);
        $this->getJson($url.$this->k35->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_quantity', '3.000');
        $this->getJson($url.$this->ga->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_quantity', '0.000');
    }

    public function test_adjustment_replay_cannot_be_reused_for_a_different_pt(): void
    {
        $key = (string) Str::uuid();
        $first = $this->adjust($this->ga, '0.000', '5.000', $key)->assertCreated();
        $this->adjust($this->ga, '0.000', '5.000', $key)->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));
        $this->adjust($this->k35, '0.000', '5.000', $key)->assertStatus(409);

        $this->assertSame('5.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame('0.000', $this->quantity($this->k35));
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $this->item->id)->count());
    }

    public function test_adjustment_compares_expected_balance_with_selected_pt_not_global_total(): void
    {
        $this->adjust($this->ga, '0.000', '8.000')->assertCreated();
        $this->adjust($this->k35, '8.000', '2.000')->assertStatus(409);

        $this->assertSame('8.000', $this->quantity($this->ga));
        $this->assertSame('0.000', $this->quantity($this->k35));
        $this->assertSame('8.000', (string) $this->item->fresh()->stock_quantity);
    }

    public function test_legacy_stock_reconciliation_preserves_total_and_replays_once(): void
    {
        $this->legacyStock();
        $companyCount = Company::query()->count();
        $movementCount = DB::table('stock_movements')->where('item_id', $this->item->id)->count();
        $payload = $this->reconcilePayload();
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/v1/inventory/reconcile', $payload)->assertSuccessful();
        }

        $this->assertSame('7.000', $this->quantity(null));
        $this->assertSame('3.000', $this->quantity($this->k35));
        $this->assertSame('10.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame($companyCount, Company::query()->count());
        $this->assertSame($movementCount + 2, DB::table('stock_movements')->where('item_id', $this->item->id)->count());
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $this->item->id, 'company_id' => null, 'quantity_change' => '-3.000',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $this->item->id, 'company_id' => $this->k35->id, 'quantity_change' => '3.000',
        ]);
    }

    public function test_reconciliation_cannot_allocate_more_than_unallocated_stock(): void
    {
        $this->legacyStock('2.000');
        $movementCount = DB::table('stock_movements')->where('item_id', $this->item->id)->count();
        $this->postJson('/api/v1/inventory/reconcile', $this->reconcilePayload('3.000'))->assertStatus(409);

        $this->assertSame('2.000', $this->quantity(null));
        $this->assertSame('0.000', $this->quantity($this->k35));
        $this->assertSame('2.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame($movementCount, DB::table('stock_movements')->where('item_id', $this->item->id)->count());
    }

    public function test_viewer_without_reconciliation_permission_gets_403(): void
    {
        Sanctum::actingAs($this->actor(['inventory.view']), ['*']);
        $this->postJson('/api/v1/inventory/reconcile', $this->reconcilePayload())->assertForbidden();
        $this->getJson('/api/v1/inventory/overview')->assertOk();

        Sanctum::actingAs($this->actor([]), ['*']);
        $this->getJson('/api/v1/inventory/overview')->assertForbidden();
    }

    public function test_operational_company_lookup_uses_existing_active_master_pt(): void
    {
        $deleted = Company::query()->create(['name' => 'PT Dihapus', 'address' => 'Alamat lama']);
        $deleted->delete();
        $this->getJson('/api/v1/inventory/companies')->assertOk()
            ->assertJsonFragment(['id' => $this->ga->id, 'name' => $this->ga->name])
            ->assertJsonFragment(['id' => $this->k35->id, 'name' => $this->k35->name])
            ->assertJsonMissing(['id' => $deleted->id, 'name' => $deleted->name]);
    }

    public function test_inventory_overview_keeps_controlled_total_while_transfer_is_in_transit(): void
    {
        $this->operator->givePermissionTo(['inventory.transfer.create', 'inventory.transfer.send', 'inventory.transfer.receive']);
        $this->adjust($this->ga, '0.000', '10.000')->assertCreated();
        $workflow = app(TransferWorkflow::class);
        $transfer = $workflow->save([
            'from_company_id' => $this->ga->id, 'to_company_id' => $this->k35->id,
            'items' => [['item_id' => $this->item->id, 'quantity' => '3.000']],
        ], $this->operator);
        $workflow->send($transfer, $this->operator);

        $this->getJson('/api/v1/inventory/overview')->assertOk()
            ->assertJsonPath('data.totals.available', '7.000')
            ->assertJsonPath('data.totals.in_transit', '3.000')
            ->assertJsonPath('data.totals.controlled_quantity', '10.000')
            ->assertJsonPath('data.totals.assets_in_use', 0)
            ->assertJsonPath('data.totals.assets_damaged', 0);

        $workflow->receive($transfer, $this->operator);
        $this->getJson('/api/v1/inventory/overview')->assertOk()
            ->assertJsonPath('data.totals.available', '10.000')
            ->assertJsonPath('data.totals.in_transit', fn (mixed $value): bool => StockDecimal::parse((string) $value) === 0)
            ->assertJsonPath('data.totals.controlled_quantity', '10.000');
    }

    public function test_summary_only_counts_distinct_items_and_preserves_totals_per_pt(): void
    {
        $this->item->update(['minimum_stock' => '2.000']);
        $this->adjust($this->ga, '0.000', '5.000')->assertCreated();
        $this->adjust($this->k35, '0.000', '1.000')->assertCreated();
        $url = '/api/v1/inventory/overview';

        $full = $this->getJson($url)->assertOk();
        $this->getJson($url.'?summary_only=1')->assertOk()
            ->assertJsonPath('data.summary_only', true)
            ->assertJsonCount(0, 'data.balances')
            ->assertJsonCount(0, 'data.low_stock')
            ->assertJsonPath('data.counts.available', 1)
            ->assertJsonPath('data.counts.low', 1)
            ->assertJsonPath('data.counts.unallocated', 0)
            ->assertJsonPath('data.totals', $full->json('data.totals'));

        foreach ([[$this->ga, 0], [$this->k35, 1]] as [$company, $low]) {
            $filteredUrl = $url.'?company_id='.$company->id;
            $detail = $this->getJson($filteredUrl)->assertOk();
            $this->getJson($filteredUrl.'&summary_only=1')->assertOk()
                ->assertJsonPath('data.counts.available', 1)
                ->assertJsonPath('data.counts.low', $low)
                ->assertJsonPath('data.counts.unallocated', 0)
                ->assertJsonPath('data.totals', $detail->json('data.totals'))
                ->assertJsonCount(0, 'data.balances')
                ->assertJsonCount(0, 'data.low_stock');
        }
    }

    public function test_summary_only_flag_is_validated_and_defaults_to_full_response(): void
    {
        $this->adjust($this->ga, '0.000', '5.000')->assertCreated();
        $url = '/api/v1/inventory/overview';
        $full = $this->getJson($url)->assertOk()->assertJsonMissingPath('data.summary_only');
        $this->getJson($url.'?summary_only=0')->assertOk()
            ->assertJsonPath('data.balances', $full->json('data.balances'))
            ->assertJsonMissingPath('data.summary_only');
        $this->getJson($url.'?summary_only=invalid')->assertUnprocessable()
            ->assertJsonValidationErrors('summary_only');
    }

    /** @return array<string, Item> */
    private function itemTypeFixture(): array
    {
        $this->item->update(['name' => 'TYPEFILTER Habis pakai bersama', 'minimum_stock' => '2.000']);
        $items = ['consumable' => $this->item];
        foreach ([
            ['consumable_zero', 'consumable', '0.000'],
            ['consumable_legacy', 'consumable', '2.000'],
            ['asset', 'office_asset', '2.000'],
            ['asset_zero', 'office_asset', '0.000'],
            ['asset_legacy', 'office_asset', '0.000'],
        ] as [$key, $type, $minimum]) {
            $items[$key] = Item::query()->create([
                'category_id' => $this->item->category_id, 'sku' => 'TYPEFILTER-'.strtoupper($key),
                'name' => 'TYPEFILTER '.$key, 'unit' => 'pcs', 'item_type' => $type,
                'minimum_stock' => $minimum, 'is_active' => true,
            ]);
        }
        $stock = app(StockService::class);
        foreach ([
            ['consumable', $this->ga, '0.000', '6.000'],
            ['consumable', $this->k35, '0.000', '1.000'],
            ['consumable_zero', $this->ga, '0.000', '1.000'],
            ['consumable_zero', $this->ga, '1.000', '0.000'],
            ['consumable_legacy', null, '0.000', '3.000'],
            ['asset', $this->ga, '0.000', '6.000'],
            ['asset', $this->k35, '0.000', '3.000'],
            ['asset_zero', $this->ga, '0.000', '1.000'],
        ] as [$key, $company, $expected, $target]) {
            $stock->adjustTo((int) $items[$key]->id, $expected, $target, 'Saldo pengujian tab jenis barang',
                (int) $this->operator->id, (string) Str::uuid(), $company?->id);
        }
        DB::transaction(function () use ($items): void {
            app(InventoryLedger::class)->change($items['asset_legacy'], null, 2000, (int) $this->operator->id,
                'legacy_opening', ['operation_key' => 'type-filter:'.Str::uuid()], 'Saldo aset lama belum diketahui PT');
        });
        $this->operator->givePermissionTo(['assets.manage', 'inventory.transfer.create', 'inventory.transfer.send']);
        $assets = OfficeAsset::query()->where('item_id', $items['asset']->id)->where('company_id', $this->ga->id)->orderBy('id')->get();
        $workflow = app(AssetWorkflow::class);
        $workflow->transition($assets[0], $this->operator, 'assign', ['holder_name' => 'Pemegang pengujian', 'operation_key' => (string) Str::uuid()]);
        $workflow->transition($assets[1], $this->operator, 'condition', ['condition' => 'damaged', 'operation_key' => (string) Str::uuid()]);
        $zeroAsset = OfficeAsset::query()->where('item_id', $items['asset_zero']->id)->firstOrFail();
        $workflow->transition($zeroAsset, $this->operator, 'assign', ['holder_name' => 'Pemegang saldo nol', 'operation_key' => (string) Str::uuid()]);
        $transfers = app(TransferWorkflow::class);
        $transfer = $transfers->save([
            'from_company_id' => $this->ga->id, 'to_company_id' => $this->k35->id,
            'items' => [
                ['item_id' => $items['consumable']->id, 'quantity' => '2.000'],
                ['item_id' => $items['asset']->id, 'quantity' => '1.000', 'asset_ids' => [$assets[2]->id]],
            ],
        ], $this->operator);
        $transfers->send($transfer, $this->operator);

        return $items;
    }

    public function test_item_type_filter_combines_with_company_low_stock_and_pagination_without_writing(): void
    {
        $items = $this->itemTypeFixture();
        $beforeBalances = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $beforeMovements = DB::table('stock_movements')->count();
        $url = '/api/v1/items?search=TYPEFILTER';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.pagination.total', 6);
        foreach ([
            ['consumable', null, ['consumable', 'consumable_zero', 'consumable_legacy']],
            ['office_asset', null, ['asset', 'asset_zero', 'asset_legacy']],
            ['consumable', $this->ga, ['consumable', 'consumable_zero']],
            ['office_asset', $this->ga, ['asset', 'asset_zero']],
            ['consumable', $this->k35, ['consumable']],
            ['office_asset', $this->k35, ['asset']],
        ] as [$type, $company, $keys]) {
            $scope = $url.'&item_type='.$type.($company === null ? '' : '&company_id='.$company->id);
            $response = $this->getJson($scope)->assertOk()->assertJsonPath('meta.pagination.total', count($keys));
            $this->assertEqualsCanonicalizing(array_map(fn (string $key): int => (int) $items[$key]->id, $keys),
                array_column($response->json('data'), 'id'));
            foreach ($response->json('data') as $row) {
                $this->assertSame($type, $row['item_type']);
            }
        }
        foreach ([['consumable', 'consumable_zero'], ['office_asset', 'asset_zero']] as [$type, $zeroKey]) {
            $this->getJson($url.'&company_id='.$this->ga->id.'&item_type='.$type.'&low_stock=1')->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $items[$zeroKey]->id)
                ->assertJsonPath('data.0.stock_quantity', '0.000');
        }
        $this->getJson($url.'&company_id='.$this->ga->id.'&item_type=consumable&low_stock=0')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $items['consumable']->id);
        $this->getJson($url.'&company_id='.$this->ga->id.'&item_type=consumable&per_page=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.pagination.last_page', 2)->assertJsonPath('data.0.id', $items['consumable']->id);
        $this->assertSame($beforeBalances, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertSame($beforeMovements, DB::table('stock_movements')->count());
    }

    public function test_overview_item_type_scopes_full_and_summary_balances_counts_assets_and_transit(): void
    {
        $items = $this->itemTypeFixture();
        $beforeBalances = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $beforeMovements = DB::table('stock_movements')->count();
        $url = '/api/v1/inventory/overview';
        foreach ([
            [null, null, '16.000', 3, 6, 2, 1, '22.000', 5, [2, 3, 2]],
            ['consumable', null, '8.000', 2, 0, 0, 0, '10.000', 3, [1, 2, 1]],
            ['office_asset', null, '8.000', 1, 6, 2, 1, '12.000', 2, [1, 1, 1]],
            ['consumable', $this->ga, '4.000', 2, 0, 0, 0, '6.000', 3, [1, 1, 0]],
            ['office_asset', $this->ga, '3.000', 1, 3, 2, 1, '7.000', 2, [1, 1, 0]],
            ['consumable', $this->k35, '1.000', 2, 0, 0, 0, '1.000', 3, [1, 1, 0]],
            ['office_asset', $this->k35, '3.000', 1, 3, 0, 0, '3.000', 2, [1, 0, 0]],
        ] as [$type, $company, $available, $transit, $assetAvailable, $used, $damaged, $controlled, $unallocated, $counts]) {
            $scope = $url.'?'.http_build_query(array_filter(['item_type' => $type, 'company_id' => $company?->id], fn ($value): bool => $value !== null));
            $full = $this->getJson($scope)->assertOk()->assertJsonMissingPath('data.summary_only')
                ->assertJsonPath('data.totals.available', $available)
                ->assertJsonPath('data.totals.assets_available', $assetAvailable)
                ->assertJsonPath('data.totals.assets_in_use', $used)
                ->assertJsonPath('data.totals.assets_damaged', $damaged)
                ->assertJsonPath('data.totals.controlled_quantity', $controlled);
            $this->assertSame($transit * 1000, StockDecimal::parse($full->json('data.totals.in_transit')));
            $this->assertSame($unallocated * 1000, StockDecimal::parse($full->json('data.totals.unallocated')));
            $this->getJson($scope.'&summary_only=1')->assertOk()->assertJsonPath('data.summary_only', true)
                ->assertJsonCount(0, 'data.balances')->assertJsonCount(0, 'data.low_stock')
                ->assertJsonPath('data.totals', $full->json('data.totals'))
                ->assertJsonPath('data.counts', array_combine(['available', 'low', 'unallocated'], $counts));
            foreach (array_merge($full->json('data.balances'), $full->json('data.low_stock')) as $balance) {
                $item = collect($items)->firstWhere('id', $balance['item_id']);
                $this->assertNotNull($item);
                if ($type !== null) {
                    $this->assertSame($type, $item->item_type);
                }
                if ($company !== null) {
                    $this->assertSame((int) $company->id, (int) $balance['company_id']);
                }
            }
        }
        $this->assertSame($beforeBalances, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertSame($beforeMovements, DB::table('stock_movements')->count());
    }

    public function test_item_type_filter_rejects_unknown_values_on_items_and_both_overview_modes(): void
    {
        foreach (['/api/v1/items', '/api/v1/inventory/overview', '/api/v1/inventory/overview?summary_only=1'] as $url) {
            foreach (['asset', 'all', ['consumable']] as $invalid) {
                $separator = str_contains($url, '?') ? '&' : '?';
                $this->getJson($url.$separator.http_build_query(['item_type' => $invalid]))->assertUnprocessable()
                    ->assertJsonValidationErrors('item_type');
            }
        }
    }

    private function legacyDistribution(): Distribution
    {
        $distribution = Distribution::query()->create([
            'distribution_number' => 'MC-LEGACY-'.Str::ulid(), 'company_id' => null,
            'recipient_name_snapshot' => 'Penerima Distribusi Lama', 'requested_by' => $this->operator->id,
            'purpose' => 'Pemakaian perlengkapan kerja', 'status' => 'preparing', 'requested_at' => now(),
        ]);
        $distribution->items()->create(['item_id' => $this->item->id, 'quantity' => '3.000']);

        return $distribution;
    }

    public function test_legacy_distribution_selects_source_once_then_completes_without_relocation(): void
    {
        $this->operator->givePermissionTo('distribution.send');
        $this->adjust($this->ga, '0.000', '5.000')->assertCreated();
        $distribution = $this->legacyDistribution();
        $url = '/api/v1/distributions/'.$distribution->id;

        foreach ([1, 2] as $attempt) {
            $this->postJson($url.'/location', ['company_id' => $this->ga->id])->assertOk()
                ->assertJsonPath('data.company_id', $this->ga->id);
        }
        $this->assertSame(1, $distribution->events()->where('action', 'location_selected')->count());
        $this->assertSame('5.000', $this->quantity($this->ga));
        $this->postJson($url.'/send')->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson($url.'/location', ['company_id' => $this->k35->id])->assertStatus(409);

        $this->assertSame((int) $this->ga->id, (int) $distribution->fresh()->company_id);
        $this->assertSame('2.000', $this->quantity($this->ga));
        $this->assertSame('0.000', $this->quantity($this->k35));
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $this->item->id)->where('movement_type', 'distribution_out')->count());
    }

    public function test_legacy_distribution_location_requires_send_permission(): void
    {
        $distribution = $this->legacyDistribution();
        $this->postJson('/api/v1/distributions/'.$distribution->id.'/location', ['company_id' => $this->ga->id])
            ->assertForbidden();
        $this->assertNull($distribution->fresh()->company_id);
        $this->assertSame(0, $distribution->events()->count());
    }

    private function sentPo(): PurchaseOrder
    {
        $supplier = Supplier::query()->create([
            'code' => 'MC-SUP', 'name' => 'Supplier Multi PT', 'normalized_name' => 'supplier multi pt', 'is_active' => true,
        ]);
        $po = app(SaveDraftPurchaseOrder::class)->create([
            'company_id' => $this->ga->id, 'supplier_id' => $supplier->id,
            'requested_for_employee_name' => 'Pemohon Multi PT',
            'requested_for_department_name' => 'Operasional', 'order_date' => '2026-11-26',
            'items' => [['item_id' => $this->item->id, 'quantity' => '10.000', 'unit_price' => '10000.00']],
            'tax_rate_ids' => [],
        ], (int) $this->operator->id);
        $hr = $this->actor(['po.approve.hr']);
        $hr->assignRole(Role::findOrCreate('hr', 'web'));
        $workflow = app(PurchaseOrderWorkflow::class);
        $workflow->submit($po, $this->operator);
        $workflow->approve($po, $hr, 'hr');
        $workflow->send($po, $this->operator);

        return $po->fresh();
    }

    public function test_confirmed_grn_defaults_to_po_pt_and_explicit_destination_override_is_idempotent(): void
    {
        $po = $this->sentPo();
        $lineId = $po->items()->sole()->id;
        $save = app(SaveGoodsReceipt::class);
        $confirm = app(ConfirmGoodsReceipt::class);
        $base = ['purchase_order_id' => $po->id, 'received_date' => '2026-11-26'];
        $first = $save->create($base + ['items' => [[
            'purchase_order_item_id' => $lineId, 'qty_received' => '4.000', 'qty_damaged' => '1.000',
        ]]], (int) $this->operator->id);
        $this->assertSame('0.000', (string) $this->item->fresh()->stock_quantity);
        $confirm->execute($first, (int) $this->operator->id);
        $this->assertSame('3.000', $this->quantity($this->ga));
        $this->assertSame((int) $this->ga->id, (int) $first->fresh()->company_id);

        $second = $save->create($base + ['company_id' => $this->k35->id, 'items' => [[
            'purchase_order_item_id' => $lineId, 'qty_received' => '7.000', 'qty_damaged' => '0.000',
        ]]], (int) $this->operator->id);
        foreach ([1, 2] as $attempt) {
            $confirm->execute($second, (int) $this->operator->id);
        }
        $this->assertSame('3.000', $this->quantity($this->ga));
        $this->assertSame('7.000', $this->quantity($this->k35));
        $this->assertSame('10.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame(2, DB::table('stock_movements')->where('item_id', $this->item->id)->where('movement_type', 'grn_in')->count());
        $this->assertDatabaseHas('stock_movements', [
            'goods_receipt_item_id' => $second->items()->sole()->id,
            'company_id' => $this->k35->id, 'quantity_change' => '7.000',
        ]);
        $this->assertSame((int) $this->ga->id, (int) $po->fresh()->company_id);
    }

    public function test_historical_confirmed_grn_without_pt_replays_without_guessing_a_location_or_adding_stock(): void
    {
        $po = $this->sentPo();
        $receipt = app(SaveGoodsReceipt::class)->create([
            'purchase_order_id' => $po->id, 'received_date' => '2026-11-26',
            'items' => [['purchase_order_item_id' => $po->items()->sole()->id, 'qty_received' => '2.000', 'qty_damaged' => '0.000']],
        ], (int) $this->operator->id);
        $confirm = app(ConfirmGoodsReceipt::class);
        $confirm->execute($receipt, (int) $this->operator->id);
        DB::table('goods_receipts')->where('id', $receipt->id)->update(['company_id' => null]);
        $before = DB::table('stock_movements')->where('item_id', $this->item->id)->count();

        $replayed = $confirm->execute($receipt->fresh(), (int) $this->operator->id);
        $this->assertNull($replayed->company_id);
        $this->assertSame('2.000', $this->quantity($this->ga));
        $this->assertSame('0.000', $this->quantity($this->k35));
        $this->assertSame($before, DB::table('stock_movements')->where('item_id', $this->item->id)->count());
    }
}
