<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Item\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAtkMappingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['categories.view', 'categories.manage', 'items.view']);
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('atk_mapping_'.Str::lower(Str::random(12)), 'web'));
        $user->givePermissionTo($permissions);
        Sanctum::actingAs($user);
        return $user;
    }

    private function category(array $changes = []): Category
    {
        $suffix = Str::upper(Str::random(12));
        return Category::query()->create(array_replace([
            'code' => 'ATK-'.$suffix, 'name' => 'Synthetic ATK '.$suffix, 'is_active' => true,
        ], $changes))->refresh();
    }

    private function sku(Category $category, array $changes = []): Item
    {
        return Item::query()->create(array_replace([
            'category_id' => $category->id, 'sku' => 'ATK-MAP-'.Str::upper(Str::random(12)),
            'name' => 'Synthetic stationery', 'unit' => 'pcs', 'item_type' => 'consumable',
            'minimum_stock' => '2.000', 'is_active' => true,
        ], $changes))->refresh();
    }

    public function test_explicit_opt_in_and_existing_category_permissions(): void
    {
        $category = $this->category();
        $this->assertFalse($category->is_atk);
        $url = '/api/v1/categories/'.$category->id;
        $this->getJson($url)->assertUnauthorized();
        $this->actor(['categories.view']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.is_atk', false);
        $this->patchJson($url, ['is_atk' => true])->assertForbidden();
        $this->actor(['categories.manage']);
        $this->patchJson($url, ['is_atk' => true])->assertOk()->assertJsonPath('data.is_atk', true);
        $this->getJson($url)->assertForbidden();
        $this->patchJson($url, ['description' => 'Unrelated change'])->assertOk()->assertJsonPath('data.is_atk', true);
        $this->patchJson($url, ['is_atk' => false])->assertOk()->assertJsonPath('data.is_atk', false);
    }

    public function test_new_categories_default_to_false_and_validate_opt_in(): void
    {
        $this->actor(['categories.manage', 'categories.view']);
        $suffix = Str::upper(Str::random(12));
        $first = ['code' => 'ATK-A-'.$suffix, 'name' => 'Synthetic category A '.$suffix];
        $second = ['code' => 'ATK-B-'.$suffix, 'name' => 'Synthetic category B '.$suffix];
        $id = $this->postJson('/api/v1/categories', $first)->assertCreated()->assertJsonPath('data.is_atk', false)->json('data.id');
        $yes = $this->postJson('/api/v1/categories', $second + ['is_atk' => true])->assertCreated()
            ->assertJsonPath('data.is_atk', true)->json('data.id');
        $this->getJson('/api/v1/categories?search='.$suffix.'&is_atk=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $yes);
        $this->getJson('/api/v1/categories?search='.$suffix.'&is_atk=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->patchJson('/api/v1/categories/'.$id, ['is_atk' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('is_atk');
        $this->getJson('/api/v1/categories?is_atk=maybe')->assertUnprocessable();
    }

    public function test_atk_membership_requires_consumable_and_explicit_category_not_name(): void
    {
        $yes = $this->category(['is_atk' => true]);
        $no = $this->category();
        $atk = $this->sku($yes);
        $asset = $this->sku($yes, ['item_type' => 'office_asset']);
        $other = $this->sku($no);
        $this->actor(['items.view']);
        $this->getJson('/api/v1/items?category_id='.$yes->id.'&is_atk=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $atk->id);
        $this->getJson('/api/v1/items?category_id='.$yes->id.'&is_atk=0')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $asset->id);
        $this->getJson('/api/v1/items?category_id='.$no->id.'&is_atk=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/items?category_id='.$no->id.'&is_atk=0')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->id);
        $this->getJson('/api/v1/items?category_id='.$yes->id)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/items?category_id='.$yes->id.'&is_atk=maybe')->assertUnprocessable();
        $this->actor(['categories.view']);
        $this->getJson('/api/v1/items?is_atk=1')->assertForbidden();
    }

    public function test_classification_changes_do_not_write_stock_or_replace_sku(): void
    {
        $category = $this->category();
        $item = $this->sku($category);
        $actor = $this->actor(['categories.manage', 'items.view']);
        $company = Company::query()->create(['name' => 'PT ATK '.Str::random(12)]);
        $other = Company::query()->create(['name' => 'PT ATK '.Str::random(12)]);
        app(StockService::class)->adjustTo($item->id, '0.000', '2.000', 'Synthetic count', $actor->id, (string) Str::uuid(), $company->id);
        app(StockService::class)->adjustTo($item->id, '0.000', '5.000', 'Synthetic count', $actor->id, (string) Str::uuid(), $other->id);
        $before = [$item->fresh()->getAttributes(), DB::table('inventory_balances')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_movements')->where('item_id', $item->id)->orderBy('id')->get()->toArray()];
        $this->patchJson('/api/v1/categories/'.$category->id, ['is_atk' => true])->assertOk();
        $url = '/api/v1/items?is_atk=1&category_id='.$category->id;
        $this->getJson($url.'&company_id='.$company->id.'&low_stock=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $item->id)->assertJsonPath('data.0.is_low_stock', true);
        $this->getJson($url.'&company_id='.$other->id.'&low_stock=1')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/v1/categories/'.$category->id, ['is_atk' => false])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->assertEquals($before, [$item->fresh()->getAttributes(), DB::table('inventory_balances')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_movements')->where('item_id', $item->id)->orderBy('id')->get()->toArray()]);
    }

    public function test_inactive_membership_is_separate_from_operational_filters_and_pending_receipt(): void
    {
        $category = $this->category(['is_atk' => true]);
        $active = $this->sku($category);
        $inactive = $this->sku($category, ['is_active' => false]);
        $pending = $this->sku($category);
        $pending->forceFill(['awaiting_first_receipt' => true])->save();
        $this->assertSame(3, Item::query()->atk()->where('category_id', $category->id)->count());
        $this->actor(['items.view']);
        $url = '/api/v1/items?category_id='.$category->id.'&is_atk=1';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($url.'&is_active=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
        $this->getJson($url.'&is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inactive->id);
    }

    public function test_rollback_refuses_to_discard_atk_classification(): void
    {
        $category = $this->category(['is_atk' => true]);
        try {
            (require database_path('migrations/2026_12_15_090032_add_atk_classification_to_categories.php'))->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }
        $this->assertTrue($category->fresh()->is_atk);
    }
}
