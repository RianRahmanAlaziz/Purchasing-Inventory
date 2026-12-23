<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Receiving\Actions\ConfirmGoodsReceipt;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAssetRegistrationTest extends TestCase
{
    use DatabaseTransactions;

    private const REGISTER =
    '/api/v1/maintenance/asset-registrations/from-grn';

    private const CANDIDATES =
    '/api/v1/maintenance/asset-candidates';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());

        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );

        app(ModulePermissionRegistrar::class)->register([
            'assets.manage',
            'maintenance.assets.register-from-receipt',
            'maintenance.assets.manage-all-companies',
            'maintenance.assets.candidates.view',
            'maintenance.assets.view-all-companies',
            'maintenance.asset-items.classify',
            'grn.create',
            'inventory.adjust',
            'items.manage',
            'companies.manage',
            'maintenance.assets.view',
            'maintenance.assets.manage',
            'inventory.transfer.view',
            'inventory.transfer.create',
            'inventory.transfer.send',
            'inventory.transfer.receive',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        parent::tearDown();
    }

    private function signIn(
        string $roleName = 'hr',
        array $permissions = [
            'maintenance.assets.register-from-receipt',
            'maintenance.assets.manage-all-companies',
            'maintenance.assets.candidates.view',
            'maintenance.assets.view-all-companies',
        ]
    ): User {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);

        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $user->assignRole($role);
        $this->maintenanceAllCompaniesFixture($user);

        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    /**
     * Membuat penerimaan melalui ConfirmGoodsReceipt existing.
     *
     * @return array{
     *   company_id:int,
     *   grn_item_id:int,
     *   item_id:int,
     *   order_id:int
     * }
     */
    private function receipt(
        bool $confirmed = true,
        string $received = '6.000',
        string $damaged = '0.000',
        bool $eligible = true,
        bool $withCompany = true,
        bool $withPrefix = true,
        string $itemType = 'office_asset',
        ?int $destinationCompanyId = null,
    ): array {
        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'name' => 'PT MGA ' . Str::upper(Str::random(10)),
        ]);

        // Prefix khusus data test, bukan kode PT production.
        if ($withPrefix) {
            DB::table('maintenance_asset_sequences')->insert([
                'company_id' => $company->id,
                'prefix' => 'T' . $company->id,
                'last_sequence' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $categoryKey = Str::upper(Str::random(8));

        $category = Category::query()->create([
            'code' => 'MGA' . $categoryKey,
            'name' => 'Peralatan untuk Uji ' . $categoryKey,
            'is_active' => true,
        ]);

        $item = Item::query()->create([
            'category_id' => $category->id,
            'sku' => 'MGA-' . Str::upper(Str::random(10)),
            'name' => 'Laptop untuk Registrasi',
            'item_type' => $itemType,
            'unit' => 'pcs',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $item->is_asset_trackable = $eligible;
        $item->save();

        $supplierCode = 'SUP-' . Str::upper(Str::random(8));

        $supplierId = DB::table('suppliers')->insertGetId([
            'code' => $supplierCode,
            'name' => 'Supplier MGA',
            'normalized_name' => strtolower($supplierCode),
            'is_active' => true,
        ]);

        $poId = DB::table('purchase_orders')->insertGetId([
            'po_number' => 'PO-' . Str::upper(Str::random(12)),
            'supplier_id' => $supplierId,
            'created_by' => $actor->id,
            'supplier_name_snapshot' => 'Supplier MGA',
            'supplier_code_snapshot' => $supplierCode,
            'company_id' => $withCompany
                ? $company->id
                : null,
            'order_date' => today()->toDateString(),
            'status' => 'sent',
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'purchase_order_id' => $poId,
            'status' => 'pending',
        ]);

        $poItemId = DB::table(
            'purchase_order_items'
        )->insertGetId([
            'purchase_order_id' => $poId,
            'item_id' => $item->id,
            'item_sku_snapshot' => $item->sku,
            'item_name_snapshot' => $item->name,
            'unit_snapshot' => 'pcs',
            'quantity' => '10.000',
            'unit_price' => '100000.00',
            'line_subtotal' => '1000000.00',
        ]);

        $grnId = DB::table(
            'goods_receipts'
        )->insertGetId([
            'grn_number' => 'GRN-' . Str::upper(Str::random(12)),
            'purchase_order_id' => $poId,

            // PT tujuan penerimaan bisa berbeda dengan PT penerbit PO.
            'company_id' => $destinationCompanyId ?? $company->id,

            'created_by' => $actor->id,
            'received_date' => today()->toDateString(),
            'status' => 'pending',
        ]);

        $grnItemId = DB::table(
            'goods_receipt_items'
        )->insertGetId([
            'goods_receipt_id' => $grnId,
            'purchase_order_item_id' => $poItemId,
            'qty_received' => $received,
            'qty_damaged' => $damaged,
        ]);

        if ($confirmed) {
            app(ConfirmGoodsReceipt::class)->execute(
                GoodsReceipt::query()->findOrFail($grnId),
                (int) $actor->id
            );
        }

        return [
            'company_id' => (int) $company->id,
            'grn_item_id' => (int) $grnItemId,
            'item_id' => (int) $item->id,
            'order_id' => (int) $orderId,
        ];
    }

    private function payload(
        int $grnItemId,
        int $count = 2,
        ?string $key = null
    ): array {
        $ids = DB::table('office_assets as oa')
            ->where('oa.source_type', 'goods_receipt_item')
            ->where('oa.source_id', $grnItemId)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('maintenance_assets as ma')
                    ->whereColumn('ma.office_asset_id', 'oa.id');
            })
            ->orderBy('oa.source_unit')->pluck('oa.id')->all();

        return [
            'goods_receipt_item_id' => $grnItemId,
            'idempotency_key' => $key ?? (string) Str::uuid(),

            'units' => array_map(
                static fn(int $index): array => [
                    'office_asset_id' => (int) ($ids[$index] ?? (PHP_INT_MAX - $index)),
                    'asset_name' => 'Laptop ' . ($index + 1),
                    'asset_type' => 'office_equipment',
                    'serial_number' => null,
                ],
                range(0, $count - 1)
            ),
        ];
    }

    public function test_guest_cannot_register(): void
    {
        $this->postJson(self::REGISTER)
            ->assertUnauthorized();
    }

    public function test_staff_hr_is_forbidden_even_if_permissions_were_given(): void
    {
        $this->signIn('staff_hr');

        $r = $this->receipt();

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'])
        )->assertForbidden();
    }

    public function test_hr_needs_company_scope_permission(): void
    {
        $this->signIn('hr', [
            'maintenance.assets.register-from-receipt',
        ]);

        $r = $this->receipt();

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'])
        )->assertForbidden();
    }

    public function test_pending_grn_is_rejected_and_no_assets_are_created(): void
    {
        $this->signIn();

        $r = $this->receipt(confirmed: false);

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'])
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 0);
        $this->assertDatabaseCount(
            'maintenance_asset_registrations',
            0
        );
    }

    public function test_confirmed_grn_creates_inventory_units_but_not_maintenance_profiles(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $this->assertDatabaseCount('maintenance_assets', 0);

        $this->getJson(
            self::CANDIDATES . '?company_id=' . $r['company_id']
        )
            ->assertOk()
            ->assertJsonPath(
                'data.0.goods_receipt_item_id',
                $r['grn_item_id']
            )
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('meta.pagination.total', 6);

        $this->assertDatabaseCount('office_assets', 6);

        $this->assertDatabaseCount('maintenance_assets', 0);
    }

    public function test_two_batches_register_six_units_and_exhaust_quota(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $first = $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 2)
        )
            ->assertCreated()
            ->assertJsonPath('data.registered_units', 2)
            ->assertJsonPath('data.remaining_units', 4);

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 4)
        )
            ->assertCreated()
            ->assertJsonPath('data.registered_units', 6)
            ->assertJsonPath('data.remaining_units', 0);

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 1)
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 6);
        $this->assertDatabaseCount('office_assets', 6);
        $this->assertSame(6, DB::table('maintenance_assets')->distinct()->count('office_asset_id'));

        $this->assertDatabaseCount(
            'maintenance_asset_registrations',
            2
        );

        $this->assertSame(
            6,
            DB::table('maintenance_assets')
                ->where(
                    'source_goods_receipt_item_id',
                    $r['grn_item_id']
                )
                ->distinct()
                ->count('receipt_unit_ordinal')
        );

        $this->assertSame(
            $first->json('data.company_id'),
            $r['company_id']
        );
    }

    public function test_replay_returns_same_ids_and_same_quota_snapshot(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $payload = $this->payload($r['grn_item_id']);

        $original = $this->postJson(
            self::REGISTER,
            $payload
        )->assertCreated()->json('data');

        $replayed = $this->postJson(
            self::REGISTER,
            $payload
        )->assertOk()->json('data');

        // MySQL JSON can reorder object keys at any nesting level.
        // Preserve list order and value types for a strict replay comparison.
        $normalize = static function (array $value) use (&$normalize): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as $key => $entry) {
                if (is_array($entry)) {
                    $value[$key] = $normalize($entry);
                }
            }

            return $value;
        };

        $this->assertSame(
            $normalize($original),
            $normalize($replayed)
        );

        $this->assertDatabaseCount('maintenance_assets', 2);

        $this->assertDatabaseCount(
            'maintenance_asset_registrations',
            1
        );
    }

    public function test_same_key_with_different_payload_is_rejected(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $payload = $this->payload($r['grn_item_id']);

        $this->postJson(
            self::REGISTER,
            $payload
        )->assertCreated();

        $payload['units'][0]['asset_name'] = 'Laptop diganti';

        $this->postJson(
            self::REGISTER,
            $payload
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 2);
    }

    public function test_damaged_units_cannot_be_registered(): void
    {
        $this->signIn();

        $r = $this->receipt(
            received: '7.000',
            damaged: '1.000'
        );

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 6)
        )->assertCreated();

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 1)
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 6);
    }

    public function test_fractional_usable_units_are_rejected(): void
    {
        $this->signIn();

        $r = $this->receipt(
            received: '6.500',
            itemType: 'consumable'
        );

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 1)
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 0);
    }

    public function test_unclassified_item_is_rejected(): void
    {
        $this->signIn();

        $r = $this->receipt(
            eligible: false
        );

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 1)
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 0);
    }

    public function test_missing_po_company_and_missing_prefix_are_rejected(): void
    {
        $this->signIn();

        $noCompany = $this->receipt(
            withCompany: false
        );

        $this->postJson(
            self::REGISTER,
            $this->payload($noCompany['grn_item_id'])
        )->assertStatus(409);

        $noPrefix = $this->receipt(
            withPrefix: false
        );

        $this->postJson(
            self::REGISTER,
            $this->payload($noPrefix['grn_item_id'])
        )->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 0);

        $this->assertDatabaseCount(
            'maintenance_asset_registrations',
            0
        );
    }

    public function test_registration_does_not_change_stock_or_order(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $stock = (string) DB::table('items')
            ->where('id', $r['item_id'])
            ->value('stock_quantity');

        $movementCount = DB::table('stock_movements')->count();

        $orderStatus = DB::table('orders')
            ->where('id', $r['order_id'])
            ->value('status');

        $this->postJson(
            self::REGISTER,
            $this->payload($r['grn_item_id'], 1)
        )->assertCreated();

        $this->assertSame(
            $stock,
            (string) DB::table('items')
                ->where('id', $r['item_id'])
                ->value('stock_quantity')
        );

        $this->assertSame(
            $movementCount,
            DB::table('stock_movements')->count()
        );

        $this->assertSame(
            $orderStatus,
            DB::table('orders')
                ->where('id', $r['order_id'])
                ->value('status')
        );
    }

    public function test_candidates_and_registration_use_the_same_physical_identity(): void
    {
        $this->signIn();
        $r = $this->receipt();
        $units = $this->getJson(self::CANDIDATES.'?company_id='.$r['company_id'])
            ->assertOk()->assertJsonCount(6, 'data')->json('data');
        $selected = $units[5];
        $payload = $this->payload($r['grn_item_id'], 1);
        $payload['units'][0]['office_asset_id'] = $selected['office_asset_id'];
        $this->postJson(self::REGISTER, $payload)->assertCreated()
            ->assertJsonPath('data.assets.0.office_asset_id', $selected['office_asset_id'])
            ->assertJsonPath('data.assets.0.asset_code', $selected['asset_code']);
        $this->assertDatabaseHas('maintenance_assets', [
            'office_asset_id' => $selected['office_asset_id'],
            'asset_code' => $selected['asset_code'],
            'receipt_unit_ordinal' => $selected['receipt_unit_ordinal'],
        ]);
        $this->getJson(self::CANDIDATES.'?company_id='.$r['company_id'])
            ->assertOk()->assertJsonCount(5, 'data');
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->postJson(self::REGISTER, $payload)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_assets', 1);
        $this->assertDatabaseCount('office_assets', 6);
    }

    public function test_wrong_receipt_unit_rejects_entire_batch(): void
    {
        $this->signIn();
        $first = $this->receipt();
        $other = $this->receipt();
        $payload = $this->payload($first['grn_item_id'], 2);
        $payload['units'][1]['office_asset_id'] = $this->payload($other['grn_item_id'], 1)['units'][0]['office_asset_id'];
        $this->postJson(self::REGISTER, $payload)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_assets', 0);
        $this->assertDatabaseCount('maintenance_asset_registrations', 0);
    }

    public function test_duplicate_unit_ids_are_invalid(): void
    {
        $this->signIn();
        $r = $this->receipt();
        $payload = $this->payload($r['grn_item_id'], 2);
        $payload['units'][1]['office_asset_id'] = $payload['units'][0]['office_asset_id'];
        $this->postJson(self::REGISTER, $payload)->assertUnprocessable();
        $this->assertDatabaseCount('maintenance_assets', 0);
    }

    public function test_consumable_flag_and_unclassified_units_do_not_appear_as_candidates(): void
    {
        $this->signIn();
        $consumable = $this->receipt(itemType: 'consumable');
        $unclassified = $this->receipt(eligible: false);
        foreach ([$consumable, $unclassified] as $r) {
            $this->getJson(self::CANDIDATES.'?company_id='.$r['company_id'])
                ->assertOk()->assertJsonCount(0, 'data');
            $this->postJson(self::REGISTER, $this->payload($r['grn_item_id'], 1))->assertStatus(409);
        }
        $this->assertDatabaseCount('maintenance_assets', 0);
    }

    public function test_candidate_permissions_are_required(): void
    {
        $this->getJson(self::CANDIDATES)->assertUnauthorized();
        $this->signIn('hr', ['maintenance.assets.candidates.view']);
        $this->getJson(self::CANDIDATES)->assertForbidden();
    }

    private function legacyAsset(array $r, User $actor, bool $active = true): MaintenanceAsset
    {
        // Simulate a pre-link record; no new legacy registration API is exposed.
        $asset = new MaintenanceAsset();
        $asset->company_id = $r['company_id'];
        $asset->item_id = $r['item_id'];
        $asset->source_goods_receipt_item_id = $r['grn_item_id'];
        $asset->receipt_unit_ordinal = 1;
        $asset->sequence_number = 1;
        $asset->asset_code = 'LEGACY-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Aset Maintenance lama';
        $asset->asset_type = 'office_equipment';
        $asset->registration_source = 'confirmed_grn';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = $active;
        $asset->save();

        return $asset;
    }

    private function correctReceipt(array $r, string $received, string $damaged = '0.000'): \Illuminate\Testing\TestResponse
    {
        $line = DB::table('goods_receipt_items')->where('id', $r['grn_item_id'])->first();

        return $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/goods-receipts/'.$line->goods_receipt_id.'/corrections', [
                'reason' => 'Koreksi hasil pemeriksaan fisik aset',
                'items' => [[
                    'goods_receipt_item_id' => $r['grn_item_id'],
                    'qty_received' => $received,
                    'qty_damaged' => $damaged,
                    'expected_qty_received' => (string) $line->qty_received,
                    'expected_qty_damaged' => (string) $line->qty_damaged,
                ]],
            ]);
    }

    public function test_linked_asset_grn_rejects_net_quantity_change_and_allows_same_net_correction(): void
    {
        $this->signIn('super_admin', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies',
            'grn.create', 'inventory.adjust',
        ]);
        $r = $this->receipt();
        $this->postJson(self::REGISTER, $this->payload($r['grn_item_id'], 1))->assertCreated();
        $before = DB::table('maintenance_assets')->sole();
        $movements = DB::table('stock_movements')->count();
        $this->correctReceipt($r, '5.000')->assertUnprocessable();
        $this->assertDatabaseCount('goods_receipt_corrections', 0);
        $this->correctReceipt($r, '7.000', '1.000')->assertOk();
        $this->assertDatabaseCount('goods_receipt_corrections', 1);
        $this->assertEquals($before, DB::table('maintenance_assets')->sole());
        $this->assertDatabaseCount('office_assets', 6);
        $this->assertSame($movements, DB::table('stock_movements')->count());
        $this->assertSame('6.000', Item::query()->findOrFail($r['item_id'])->stock_quantity);
    }

    public function test_legacy_asset_grn_rejects_net_change_even_for_consumable(): void
    {
        $actor = $this->signIn('super_admin', ['grn.create', 'inventory.adjust']);
        $r = $this->receipt(itemType: 'consumable');
        $asset = $this->legacyAsset($r, $actor, false);
        $movements = DB::table('stock_movements')->count();
        $this->correctReceipt($r, '5.000')->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.qty_received');
        $this->correctReceipt($r, '6.500', '0.500')->assertUnprocessable();
        $this->assertDatabaseCount('goods_receipt_corrections', 0);
        $this->assertDatabaseHas('maintenance_assets', ['id' => $asset->id, 'is_active' => false]);
        $this->assertSame($movements, DB::table('stock_movements')->count());
        $this->assertSame('6.000', Item::query()->findOrFail($r['item_id'])->stock_quantity);
        $this->correctReceipt($r, '7.000', '1.000')->assertOk();
        $this->assertSame($movements, DB::table('stock_movements')->count());
    }

    public function test_linked_asset_cannot_lose_maintenance_eligibility(): void
    {
        $this->signIn('super_admin', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies',
            'maintenance.asset-items.classify',
        ]);
        $r = $this->receipt();
        $this->postJson(self::REGISTER, $this->payload($r['grn_item_id'], 1))->assertCreated();
        $url = '/api/v1/maintenance/item-classifications/'.$r['item_id'];
        $this->patchJson($url, ['is_asset_trackable' => false, 'reason' => 'Nonaktifkan eligibility untuk pengujian'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_asset_trackable');
        $this->assertTrue(Item::query()->findOrFail($r['item_id'])->is_asset_trackable);
        $this->assertDatabaseCount('maintenance_item_classification_events', 0);
        $this->patchJson($url, ['is_asset_trackable' => true, 'reason' => 'Pengulangan nilai yang sama'])
            ->assertOk();
        $this->assertDatabaseCount('maintenance_item_classification_events', 0);
    }

    public function test_legacy_maintenance_reference_blocks_item_type_conversion(): void
    {
        $actor = $this->signIn('super_admin', ['items.manage']);
        $r = $this->receipt(itemType: 'consumable');
        $this->legacyAsset($r, $actor, false);
        $before = DB::table('stock_movements')->count();
        $this->patchJson('/api/v1/items/'.$r['item_id'], ['item_type' => 'office_asset'])
            ->assertUnprocessable()->assertJsonValidationErrors('item_type');
        $this->assertDatabaseHas('items', ['id' => $r['item_id'], 'item_type' => 'consumable']);
        $this->assertDatabaseCount('office_assets', 0);
        $this->assertSame($before, DB::table('stock_movements')->count());
    }

    public function test_owner_company_with_only_maintenance_asset_cannot_be_deleted(): void
    {
        $actor = $this->signIn('super_admin', ['companies.manage']);
        $owner = Company::query()->create(['name' => 'PT OWNER '.Str::upper(Str::random(12))]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $owner->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'OWNER-'.Str::upper(Str::random(12));
        $asset->asset_name = 'Gedung lama';
        $asset->asset_type = 'building';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = false;
        $asset->save();

        $this->deleteJson('/api/v1/companies/'.$owner->id)->assertStatus(409);
        $this->assertNotNull(Company::query()->find($owner->id));
        $this->assertDatabaseHas('maintenance_assets', ['id' => $asset->id, 'company_id' => $owner->id]);
    }

    public function test_unlinked_legacy_grn_blocks_candidates_and_new_registration(): void
    {
        $actor = $this->signIn();
        $r = $this->receipt();
        $this->legacyAsset($r, $actor);
        $this->getJson(self::CANDIDATES.'?company_id='.$r['company_id'])
            ->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::REGISTER, $this->payload($r['grn_item_id'], 1))->assertStatus(409);
        $this->assertDatabaseCount('maintenance_assets', 1);
        $this->assertDatabaseCount('maintenance_asset_registrations', 0);
        $this->assertDatabaseCount('office_assets', 6);
    }

    public function test_registration_uses_po_owner_not_receipt_location(): void
    {
        $this->signIn('super_admin', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies',
            'maintenance.assets.candidates.view', 'maintenance.assets.view-all-companies',
            'maintenance.assets.view',
        ]);
        $location = Company::query()->create(['name' => 'PT RECEIPT '.Str::upper(Str::random(12))]);
        $r = $this->receipt(destinationCompanyId: (int) $location->id);
        $candidate = $this->getJson(self::CANDIDATES.'?company_id='.$r['company_id'])
            ->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0.location_company_id', $location->id)
            ->assertJsonPath('data.0.company_id', $r['company_id'])->json('data.0');
        $payload = $this->payload($r['grn_item_id'], 1);
        $payload['units'][0]['office_asset_id'] = $candidate['office_asset_id'];
        $id = $this->postJson(self::REGISTER, $payload)->assertCreated()
            ->assertJsonPath('data.company_id', $r['company_id'])->json('data.assets.0.id');

        $this->getJson('/api/v1/maintenance/assets/'.$id)->assertOk()
            ->assertJsonPath('data.company_id', $r['company_id'])
            ->assertJsonPath('data.owner_company_id', $r['company_id'])
            ->assertJsonPath('data.location_company_id', $location->id)
            ->assertJsonPath('data.location_company.name', $location->name)
            ->assertJsonPath('data.location_source', 'inventory')
            ->assertJsonPath('data.inventory_status', 'available');
        $this->assertDatabaseHas('maintenance_assets', [
            'id' => $id, 'company_id' => $r['company_id'],
            'office_asset_id' => $candidate['office_asset_id'],
        ]);
    }

    public function test_inventory_transfer_updates_location_without_changing_maintenance_owner(): void
    {
        $this->signIn('super_admin', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies',
            'maintenance.assets.view', 'maintenance.assets.view-all-companies',
            'inventory.transfer.view', 'inventory.transfer.create',
            'inventory.transfer.send', 'inventory.transfer.receive',
        ]);
        $r = $this->receipt();
        $destination = Company::query()->create(['name' => 'PT TRANSFER '.Str::upper(Str::random(12))]);
        $registration = $this->postJson(self::REGISTER, $this->payload($r['grn_item_id'], 1))
            ->assertCreated()->json('data.assets.0');
        $assetId = $registration['id'];
        $officeId = $registration['office_asset_id'];
        $url = '/api/v1/maintenance/assets/'.$assetId;
        $before = DB::table('maintenance_assets')->where('id', $assetId)->first();
        $events = DB::table('maintenance_asset_change_events')->count();

        $transfer = $this->postJson('/api/v1/inventory-transfers', [
            'from_company_id' => $r['company_id'],
            'to_company_id' => $destination->id,
            'transfer_date' => today()->toDateString(),
            'notes' => 'Transfer aset terhubung Maintenance',
            'items' => [[
                'item_id' => $r['item_id'], 'quantity' => '1.000', 'asset_ids' => [$officeId],
            ]],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/inventory-transfers/'.$transfer.'/send')->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.owner_company_id', $r['company_id'])
            ->assertJsonPath('data.location_company_id', $r['company_id'])
            ->assertJsonPath('data.inventory_status', 'in_transit');

        $this->postJson('/api/v1/inventory-transfers/'.$transfer.'/receive')->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.owner_company_id', $r['company_id'])
            ->assertJsonPath('data.location_company_id', $destination->id)
            ->assertJsonPath('data.inventory_status', 'available')
            ->assertJsonPath('data.asset_code', $registration['asset_code']);
        $this->assertEquals($before, DB::table('maintenance_assets')->where('id', $assetId)->first());
        $this->assertSame($events, DB::table('maintenance_asset_change_events')->count());
        $this->assertDatabaseCount('office_assets', 6);
        $this->assertSame('6.000', Item::query()->findOrFail($r['item_id'])->stock_quantity);
        $this->assertDatabaseHas('inventory_balances', [
            'company_id' => $destination->id, 'item_id' => $r['item_id'], 'quantity' => '1.000',
        ]);

        $base = '/api/v1/maintenance/assets';
        $this->getJson($base.'?company_id='.$r['company_id'].'&location_company_id='.$destination->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assetId);
        $this->getJson($base.'?company_id='.$destination->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'?location_company_id='.$r['company_id'])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_late_unique_conflict_rolls_back_entire_batch_and_counter(): void
    {
        $actor = $this->signIn();
        $r = $this->receipt();
        $payload = $this->payload($r['grn_item_id'], 2);
        $secondCode = DB::table('office_assets')
            ->where('id', $payload['units'][1]['office_asset_id'])->value('asset_code');

        // Historical code collision on the SECOND insert, after the batch and
        // first profile have been written. No source GRN link on this legacy row.
        $other = Company::query()->create(['name' => 'PT Collision '.Str::random(12)]);
        $legacy = new MaintenanceAsset();
        $legacy->company_id = $other->id;
        $legacy->sequence_number = 1;
        $legacy->asset_code = $secondCode;
        $legacy->asset_name = 'Historical code collision';
        $legacy->asset_type = 'office_equipment';
        $legacy->registration_source = 'legacy_manual';
        $legacy->registered_by = $actor->id;
        $legacy->registered_at = now();
        $legacy->save();

        $inventory = DB::table('office_assets')->orderBy('id')->get()->toArray();
        $movements = DB::table('stock_movements')->count();
        $balances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $this->postJson(self::REGISTER, $payload)->assertStatus(409);

        $this->assertDatabaseCount('maintenance_assets', 1);
        $this->assertDatabaseCount('maintenance_asset_registrations', 0);
        $this->assertDatabaseHas('maintenance_asset_sequences', [
            'company_id' => $r['company_id'], 'last_sequence' => 0,
        ]);
        $this->assertEquals($inventory, DB::table('office_assets')->orderBy('id')->get()->toArray());
        $this->assertEquals($balances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        $this->assertSame($movements, DB::table('stock_movements')->count());

        // Simulate explicit reconciliation of the conflicting historical code.
        $legacy->asset_code = 'RECONCILED-'.Str::upper(Str::random(12));
        $legacy->save();
        $this->postJson(self::REGISTER, $payload)->assertCreated()
            ->assertJsonPath('data.registered_units', 2);
        $this->assertDatabaseHas('maintenance_asset_sequences', [
            'company_id' => $r['company_id'], 'last_sequence' => 2,
        ]);
    }


    public function test_guard_requires_inventory_authoritative_serial_and_rejects_mismatch(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        $actor = $this->signIn('hr', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies', 'assets.manage',
        ]);
        $receipt = $this->receipt();
        $payload = $this->payload($receipt['grn_item_id'], 1);
        $officeId = $payload['units'][0]['office_asset_id'];
        $serial = 'SN-MGA-'.Str::upper(Str::random(12));

        $payload['units'][0]['serial_number'] = $serial;
        $this->postJson(self::REGISTER, $payload)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_assets', 0);
        $this->assertDatabaseCount('maintenance_asset_registrations', 0);

        app(AssetWorkflow::class)->transition(
            OfficeAsset::query()->findOrFail($officeId),
            $actor,
            'condition',
            [
                'operation_key' => (string) Str::uuid(),
                'condition' => 'good',
                'serial_number' => $serial,
                'reason' => 'Verified serial on physical inventory unit',
            ],
        );
        $this->assertDatabaseHas('office_assets', ['id' => $officeId, 'serial_number' => $serial]);

        $different = $payload;
        $different['units'][0]['serial_number'] = 'WRONG-'.$serial;
        $this->postJson(self::REGISTER, $different)->assertStatus(409);
        $this->assertDatabaseCount('maintenance_assets', 0);

        $this->postJson(self::REGISTER, $payload)->assertCreated();
        $this->postJson(self::REGISTER, $payload)->assertOk();
        $this->assertDatabaseHas('maintenance_assets', ['office_asset_id' => $officeId, 'serial_number' => $serial]);
        $this->assertDatabaseCount('maintenance_assets', 1);
        $this->assertDatabaseCount('maintenance_asset_registrations', 1);
    }

    public function test_registration_copies_inventory_serial_even_when_omitted(): void
    {
        config(['asset_integration.conflict_guard_enabled' => true]);
        $actor = $this->signIn('hr', [
            'maintenance.assets.register-from-receipt', 'maintenance.assets.manage-all-companies', 'assets.manage',
        ]);
        $receipt = $this->receipt();
        $payload = $this->payload($receipt['grn_item_id'], 1);
        $officeId = $payload['units'][0]['office_asset_id'];
        $serial = 'SN-MGA-'.Str::upper(Str::random(12));

        app(AssetWorkflow::class)->transition(
            OfficeAsset::query()->findOrFail($officeId),
            $actor,
            'condition',
            [
                'operation_key' => (string) Str::uuid(),
                'condition' => 'good',
                'serial_number' => $serial,
                'reason' => 'Verified serial on physical inventory unit',
            ],
        );
        unset($payload['units'][0]['serial_number']);
        $this->postJson(self::REGISTER, $payload)->assertCreated();
        $this->assertDatabaseHas('maintenance_assets', ['office_asset_id' => $officeId, 'serial_number' => $serial]);
    }

    public function test_cannot_set_company_or_asset_code_from_request(): void
    {
        $this->signIn();

        $r = $this->receipt();

        $payload = $this->payload($r['grn_item_id']);

        $payload['company_id'] = 999;
        $payload['asset_code'] = 'FAKE';
        $payload['owner_company_id'] = 999;
        $payload['location_company_id'] = 999;

        $this->postJson(
            self::REGISTER,
            $payload
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'company_id',
                'asset_code',
                'owner_company_id',
                'location_company_id',
            ]);

        $this->assertDatabaseCount('maintenance_assets', 0);
    }
}
