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
use App\Domain\Inventory\Models\StockMovement;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAtkReportTest extends TestCase
{
    use DatabaseTransactions;

    private const READ = ['inventory.view', 'maintenance.atk.view', 'maintenance.atk.view-all-companies'];
    private const BASE = '/api/v1/maintenance/atk';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['inventory.view']);
        (require database_path('migrations/2026_12_15_090033_register_maintenance_atk_report_permissions.php'))->up();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('atk_report_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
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

    private function company(): Company
    {
        return Company::query()->create(['name' => 'PT ATK report '.Str::random(12)]);
    }

    private function url(string $kind, Company $company, array $changes = []): string
    {
        return self::BASE.'/'.$kind.'?'.http_build_query(array_replace([
            'company_id' => $company->id, 'date_from' => '2026-12-15', 'date_to' => '2026-12-15',
        ], $changes));
    }

    private function movement(Item $item, ?Company $company, User $actor, string $type, string $delta,
        string $before, string $after, string $at = '2026-12-15 00:00:00'): StockMovement
    {
        // Synthetic ledger fixture, not an application write path.
        return StockMovement::query()->create([
            'item_id' => $item->id, 'company_id' => $company?->id, 'created_by' => $actor->id,
            'movement_type' => $type, 'quantity_change' => $delta, 'balance_before' => $before,
            'balance_after' => $after, 'reason' => 'Synthetic report row', 'created_at' => $at,
        ]);
    }

    public function test_requires_explicit_report_and_inventory_permissions_without_role_grants(): void
    {
        $company = $this->company();
        foreach (['summary', 'movements'] as $kind) {
            $this->getJson($this->url($kind, $company))->assertUnauthorized();
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090033_register_maintenance_atk_report_permissions.php'))->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        foreach (self::READ as $permission) {
            $this->actor(array_values(array_diff(self::READ, [$permission])));
            foreach (['summary', 'movements'] as $kind) {
                $this->getJson($this->url($kind, $company))->assertForbidden();
            }
        }
        $actor = $this->actor(self::READ);
        $this->getJson($this->url('summary', $company))->assertOk()->assertJsonCount(0, 'data');
        $actor->forceFill(['is_active' => false])->save();
        $this->getJson($this->url('movements', $company))->assertForbidden();
    }

    public function test_summary_uses_signed_decimal_movements_per_sku_without_cross_company_or_non_atk(): void
    {
        $actor = $this->actor(self::READ);
        $company = $this->company();
        $other = $this->company();
        $category = $this->category(['is_atk' => true]);
        $item = $this->sku($category);
        $second = $this->sku($category, ['unit' => 'box']);
        $nonAtk = $this->sku($this->category());
        $asset = $this->sku($category, ['item_type' => 'office_asset']);
        $this->movement($item, $company, $actor, 'grn_in', '5.125', '0.000', '5.125');
        $this->movement($item, $company, $actor, 'distribution_out', '-2.100', '5.125', '3.025');
        $this->movement($item, $company, $actor, 'adjustment', '-0.025', '3.025', '3.000');
        $this->movement($item, $company, $actor, 'maintenance_return', '0.250', '3.000', '3.250');
        $this->movement($item, $company, $actor, 'adjustment', '0.000', '3.250', '3.250');
        $this->movement($second, $company, $actor, 'grn_in', '2.000', '0.000', '2.000');
        foreach ([[$item, $other], [$item, null], [$nonAtk, $company], [$asset, $company]] as [$sku, $pt]) {
            $this->movement($sku, $pt, $actor, 'grn_in', '99.000', '0.000', '99.000');
        }
        $this->getJson($this->url('summary', $company))->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.item_id', (int) $item->id)->assertJsonPath('data.0.qty_in', '5.375')
            ->assertJsonPath('data.0.qty_out', '2.125')->assertJsonPath('data.0.qty_net', '3.250')
            ->assertJsonPath('data.0.movement_count', 5)->assertJsonPath('data.0.neutral_count', 1)
            ->assertJsonPath('data.1.item_id', (int) $second->id)->assertJsonPath('data.1.unit', 'box')
            ->assertJsonPath('data.1.qty_net', '2.000')->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.classification_basis', 'current_item_category');
        $this->getJson($this->url('summary', $company, ['item_id' => $item->id]))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url('summary', $company, ['page' => 2, 'per_page' => 1]))->assertOk()
            ->assertJsonPath('data.0.item_id', (int) $second->id)->assertJsonPath('meta.pagination.total', 2);
    }

    public function test_wib_date_boundaries_and_deterministic_movement_order(): void
    {
        $actor = $this->actor(self::READ);
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        $this->movement($item, $company, $actor, 'grn_in', '1.000', '0.000', '1.000', '2026-12-14 16:59:59');
        $first = $this->movement($item, $company, $actor, 'grn_in', '1.000', '1.000', '2.000', '2026-12-14 17:00:00');
        $second = $this->movement($item, $company, $actor, 'distribution_out', '-0.500', '2.000', '1.500', '2026-12-15 16:59:59');
        $third = $this->movement($item, $company, $actor, 'adjustment', '0.250', '1.500', '1.750', '2026-12-15 16:59:59');
        $this->movement($item, $company, $actor, 'grn_in', '10.000', '1.750', '11.750', '2026-12-15 17:00:00');
        $response = $this->getJson($this->url('movements', $company))->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', (int) $third->id)->assertJsonPath('data.1.id', (int) $second->id)
            ->assertJsonPath('data.2.id', (int) $first->id)->assertJsonPath('meta.timezone', 'Asia/Jakarta')
            ->assertJsonMissingPath('data.0.operation_key');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson($this->url('summary', $company))->assertOk()->assertJsonPath('data.0.qty_net', '0.750');
        $this->getJson($this->url('movements', $company, ['per_page' => 1, 'page' => 2]))->assertOk()
            ->assertJsonPath('data.0.id', (int) $second->id)->assertJsonPath('meta.pagination.total', 3);
    }

    public function test_direction_uses_quantity_sign_not_movement_type(): void
    {
        $actor = $this->actor(self::READ);
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        $in = $this->movement($item, $company, $actor, 'adjustment', '2.000', '0.000', '2.000');
        $out = $this->movement($item, $company, $actor, 'adjustment', '-1.000', '2.000', '1.000');
        $zero = $this->movement($item, $company, $actor, 'adjustment', '0.000', '1.000', '1.000');
        foreach (['in' => $in, 'out' => $out, 'neutral' => $zero] as $direction => $row) {
            $this->getJson($this->url('movements', $company, ['direction' => $direction]))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (int) $row->id);
        }
    }

    public function test_current_mapping_includes_inactive_history_but_denies_soft_deleted_company(): void
    {
        $actor = $this->actor(self::READ);
        $company = $this->company();
        $category = $this->category();
        $item = $this->sku($category, ['is_active' => false]);
        $this->movement($item, $company, $actor, 'grn_in', '2.000', '0.000', '2.000');
        $url = $this->url('summary', $company);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $category->update(['is_atk' => true, 'is_active' => false]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_active', false);
        $company->delete();
        $this->getJson($url)->assertForbidden();
        $company->restore();
        $category->update(['is_atk' => false]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_report_is_read_only_on_real_stock_service_rows(): void
    {
        $actor = $this->actor(self::READ);
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 03:00:00', 'UTC'));
        try {
            app(StockService::class)->adjustTo($item->id, '0.000', '5.125', 'Opening count', $actor->id, (string) Str::uuid(), $company->id);
            app(StockService::class)->adjustTo($item->id, '5.125', '3.000', 'Recount', $actor->id, (string) Str::uuid(), $company->id);
            $snapshot = fn () => [$item->fresh()->getAttributes(),
                DB::table('inventory_balances')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
                DB::table('stock_movements')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
                DB::table('stock_adjustments')->where('item_id', $item->id)->orderBy('id')->get()->toArray()];
            $before = $snapshot();
            $this->getJson($this->url('summary', $company))->assertOk()->assertJsonPath('data.0.qty_in', '5.125')
                ->assertJsonPath('data.0.qty_out', '2.125')->assertJsonPath('data.0.qty_net', '3.000');
            $this->getJson($this->url('movements', $company))->assertOk()->assertJsonCount(2, 'data');
            $this->assertEquals($before, $snapshot());
        } finally {
            $this->travelBack();
        }
    }

    public function test_strict_query_validation_and_required_company_and_date_range(): void
    {
        $this->actor(self::READ);
        $company = $this->company();
        $this->getJson(self::BASE.'/summary')->assertUnprocessable();
        foreach ([
            ['date_from' => '2026-02-30'], ['date_to' => '2026-12-14'], ['date_to' => '2028-01-01'],
            ['page' => 0], ['per_page' => 101], ['company_id' => 0], ['item_id' => 0], ['direction' => 'in'],
            ['balance' => '1.000'],
        ] as $changes) {
            $this->getJson($this->url('summary', $company, $changes))->assertUnprocessable();
        }
        $this->getJson($this->url('movements', $company, ['direction' => 'invalid']))->assertUnprocessable();
        $this->getJson($this->url('summary', $company, ['company_id' => 999999999]))->assertNotFound();
        $this->json('GET', $this->url('movements', $company), ['direction' => 'in'])->assertUnprocessable();
    }
}
