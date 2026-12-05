<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Item\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class ItemSpecificationApiTest extends TestCase
{
    use DatabaseTransactions;

    private Category $category;

    private int $roleSerial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertTrue(Schema::hasColumn('items', 'specification'));
        foreach (['items.create', 'items.manage', 'items.view', 'inventory.adjust', 'assets.view', 'assets.manage'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->category = Category::query()->create(['code' => 'SPEC', 'name' => 'Barang Spesifikasi', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions, bool $master = false): User
    {
        $role = Role::findOrCreate($master ? 'super_admin' : 'specification_test_'.(++$this->roleSerial), 'web');
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['is_active' => true])->assignRole($role);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function item(string $sku, array $attributes = []): Item
    {
        return Item::query()->create([
            'category_id' => $this->category->id, 'sku' => $sku, 'name' => 'Mouse Kantor',
            'unit' => 'pcs', 'item_type' => 'office_asset', 'is_active' => true, ...$attributes,
        ]);
    }

    private function stock(Item $item, Company $company, User $actor, int $quantity): void
    {
        app(StockService::class)->adjustTo((int) $item->id, '0.000', $quantity.'.000',
            'Stok awal pengujian spesifikasi', (int) $actor->id, (string) Str::uuid(), (int) $company->id);
    }

    public function test_specification_updates_are_optional_preserve_omitted_values_and_do_not_change_inventory(): void
    {
        $this->actor(['items.manage', 'items.view'], master: true);
        $payload = ['category_id' => $this->category->id, 'name' => 'Kertas A4', 'unit' => 'rim'];
        $legacy = $this->postJson('/api/v1/items', $payload)->assertCreated()->assertJsonPath('data.specification', null);
        $created = $this->postJson('/api/v1/items', $payload + ['specification' => "  A4 80 gsm\nWarna putih  "])
            ->assertCreated()->assertJsonPath('data.specification', "A4 80 gsm\nWarna putih");
        $id = $created->json('data.id');
        $this->patchJson('/api/v1/items/'.$id, ['name' => 'Kertas A4 kantor'])
            ->assertOk()->assertJsonPath('data.specification', "A4 80 gsm\nWarna putih");
        $this->patchJson('/api/v1/items/'.$id, ['specification' => null])
            ->assertOk()->assertJsonPath('data.specification', null);
        $this->getJson('/api/v1/items/'.$legacy->json('data.id'))
            ->assertOk()->assertJsonPath('data.specification', null);
        $this->assertSame('0.000', (string) DB::table('items')->sum('stock_quantity'));
        foreach (['inventory_balances', 'stock_movements', 'stock_adjustments', 'office_assets', 'asset_events'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' tidak boleh berubah saat menyunting spesifikasi.');
        }
    }

    public function test_specification_validation_and_read_only_access_follow_existing_item_permissions(): void
    {
        $item = $this->item('SPEC-VALIDATION');
        $this->actor(['items.view']);
        $this->patchJson('/api/v1/items/'.$item->id, ['specification' => 'Perubahan tanpa izin'])->assertForbidden();
        $this->actor(['items.manage', 'items.view'], master: true);
        foreach ([str_repeat('x', 2001), ['spesifikasi tidak valid']] as $value) {
            $this->patchJson('/api/v1/items/'.$item->id, ['specification' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('specification');
        }
        $this->patchJson('/api/v1/items/'.$item->id, ['specification' => str_repeat('x', 2000)])
            ->assertOk()->assertJsonPath('data.specification', str_repeat('x', 2000));
    }

    public function test_items_and_assets_can_be_found_by_specification_without_rewriting_legacy_metadata(): void
    {
        $actor = $this->actor(['items.view', 'assets.view']);
        $item = $this->item('SPEC-SEARCH', ['specification' => 'Nirkabel 2.4 GHz, hitam']);
        $legacy = $this->item('SPEC-LEGACY');
        $company = Company::query()->create(['name' => 'PT Spesifikasi']);
        $this->stock($item, $company, $actor, 1);
        $asset = OfficeAsset::query()->where('item_id', $item->id)->firstOrFail();
        $this->getJson('/api/v1/items?search=Nirkabel')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id)
            ->assertJsonPath('data.0.specification', 'Nirkabel 2.4 GHz, hitam');
        $this->getJson('/api/v1/assets?search=Nirkabel')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.item.specification', 'Nirkabel 2.4 GHz, hitam');
        $this->getJson('/api/v1/assets/'.$asset->id)->assertOk()
            ->assertJsonPath('data.item.specification', 'Nirkabel 2.4 GHz, hitam');
        $this->assertNull($legacy->fresh()->specification);
    }

    public function test_holder_summary_is_scoped_per_pt_and_follows_assignment_reassignment_and_return(): void
    {
        $actor = $this->actor(['items.view', 'assets.view', 'assets.manage']);
        $item = $this->item('SPEC-HOLDER', ['specification' => 'Mouse USB']);
        $first = Company::query()->create(['name' => 'PT A']);
        $second = Company::query()->create(['name' => 'PT B']);
        $this->stock($item, $first, $actor, 3);
        $this->stock($item, $second, $actor, 2);
        $assets = OfficeAsset::query()->where('item_id', $item->id)->orderBy('id')->get();
        $workflow = app(AssetWorkflow::class);
        foreach ([0, 1] as $index) {
            $workflow->transition($assets[$index], $actor, 'assign', ['holder_name' => 'Budi', 'operation_key' => (string) Str::uuid()]);
        }
        $workflow->transition($assets[3], $actor, 'assign', ['holder_name' => 'Aida', 'operation_key' => (string) Str::uuid()]);
        $balances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $events = DB::table('asset_events')->count();
        $this->getJson('/api/v1/items/'.$item->id)->assertOk()->assertJsonPath('data.asset_holders', [
            ['holder_name' => 'Budi', 'company_id' => $first->id, 'company_name' => 'PT A', 'quantity' => 2],
            ['holder_name' => 'Aida', 'company_id' => $second->id, 'company_name' => 'PT B', 'quantity' => 1],
        ]);
        $this->getJson('/api/v1/items?company_id='.$first->id)->assertOk()->assertJsonPath('data.0.asset_holders', [
            ['holder_name' => 'Budi', 'company_id' => $first->id, 'company_name' => 'PT A', 'quantity' => 2],
        ]);
        $this->getJson('/api/v1/items?search=Aida&company_id='.$first->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/items?search=Budi&company_id='.$second->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/items?search=Aida&company_id='.$second->id)->assertOk()->assertJsonPath('data.0.id', $item->id);
        $this->assertEquals($balances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        $this->assertSame($events, DB::table('asset_events')->count());

        $workflow->transition($assets[0], $actor, 'reassign', ['holder_name' => 'Andi', 'operation_key' => (string) Str::uuid()]);
        $returned = $workflow->transition($assets[1], $actor, 'return', ['condition' => 'good', 'operation_key' => (string) Str::uuid()]);
        $this->assertSame('Mouse USB', $returned->item->specification);
        $this->getJson('/api/v1/items/'.$item->id.'?company_id='.$first->id)->assertOk()->assertJsonPath('data.asset_holders', [
            ['holder_name' => 'Andi', 'company_id' => $first->id, 'company_name' => 'PT A', 'quantity' => 1],
        ])->assertJsonPath('data.stock_quantity', '2.000');
        $this->getJson('/api/v1/items?search=Budi')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('3.000', (string) $item->fresh()->stock_quantity);
    }

    public function test_asset_holder_names_are_not_exposed_or_searchable_without_asset_view_permission(): void
    {
        $actor = $this->actor(['items.view', 'assets.manage']);
        $item = $this->item('SPEC-PRIVATE-HOLDER');
        $company = Company::query()->create(['name' => 'PT Privasi']);
        $this->stock($item, $company, $actor, 1);
        $asset = OfficeAsset::query()->where('item_id', $item->id)->firstOrFail();
        app(AssetWorkflow::class)->transition($asset, $actor, 'assign', ['holder_name' => 'Pemegang Rahasia', 'operation_key' => (string) Str::uuid()]);
        $this->getJson('/api/v1/items')->assertOk()->assertJsonMissingPath('data.0.asset_holders');
        $this->getJson('/api/v1/items/'.$item->id)->assertOk()->assertJsonMissingPath('data.asset_holders');
        $this->getJson('/api/v1/items?search=Rahasia')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/assets/'.$asset->id)->assertForbidden();
    }

    public function test_holder_summary_loads_in_a_fixed_number_of_queries_for_multiple_items(): void
    {
        $actor = $this->actor(['items.view', 'assets.view', 'assets.manage']);
        $item = $this->item('SPEC-QUERY-1');
        $company = Company::query()->create(['name' => 'PT Kueri']);
        $this->stock($item, $company, $actor, 1);
        $asset = OfficeAsset::query()->where('item_id', $item->id)->firstOrFail();
        app(AssetWorkflow::class)->transition($asset, $actor, 'assign', ['holder_name' => 'Budi', 'operation_key' => (string) Str::uuid()]);
        $actor->can('assets.view');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/v1/items?per_page=100')->assertOk()->assertJsonCount(1, 'data');
        $singleQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        for ($number = 2; $number <= 21; $number++) {
            $this->item('SPEC-QUERY-'.$number);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/v1/items?per_page=100')->assertOk()->assertJsonCount(21, 'data');
        $multipleQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($singleQueries + 1, $multipleQueries);
    }
}
