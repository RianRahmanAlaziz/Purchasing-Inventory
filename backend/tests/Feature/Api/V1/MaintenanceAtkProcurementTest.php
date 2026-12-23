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
use App\Domain\Maintenance\Models\MaintenanceAtkProcurementProposal;
use RuntimeException;
use LogicException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAtkProcurementTest extends TestCase
{
    use DatabaseTransactions;

    private const READ = ['inventory.view', 'maintenance.atk.view', 'maintenance.atk.view-all-companies'];
    private const BASE = '/api/v1/maintenance/atk';
    private const WRITE = [...self::READ, 'maintenance.atk.procurement.propose', 'maintenance.atk.procurement.propose-all-companies'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['inventory.view', 'po.create']);
        (require database_path('migrations/2026_12_15_090033_register_maintenance_atk_report_permissions.php'))->up();
        (require database_path('migrations/2026_12_15_090037_register_maintenance_atk_procurement_permissions.php'))->up();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('atk_procure_'.Str::lower(Str::random(12)), 'web'));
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

    private function stock(Item $item, Company $company, User $actor, string $before, string $after): void
    {
        app(StockService::class)->adjustTo($item->id, $before, $after, 'Synthetic physical stock',
            $actor->id, (string) Str::uuid(), $company->id);
    }

    private function ready(): array
    {
        $actor = $this->actor(self::WRITE);
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        $this->stock($item, $company, $actor, '0.000', '2.000');
        return [$item, $company, $actor];
    }

    private function payload(Item $item, Company $company): array
    {
        return ['item_id' => (int) $item->id, 'company_id' => (int) $company->id,
            'expected_stock' => '2.000', 'quantity' => '10.000', 'proposal_type' => 'monthly',
            'reason' => 'Review kebutuhan ATK bulanan', 'idempotency_key' => (string) Str::uuid()];
    }

    private function url(): string
    {
        return self::BASE.'/procurement-proposals';
    }

    private function history(Company $company, array $filters = []): string
    {
        return $this->url().'?'.http_build_query(array_replace(['company_id' => $company->id,
            'month' => now('Asia/Jakarta')->format('Y-m')], $filters));
    }

    private function snapshot(Item $item): array
    {
        return [$item->fresh()->getAttributes(),
            DB::table('inventory_balances')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_movements')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_adjustments')->where('item_id', $item->id)->count(),
            DB::table('purchase_orders')->count(), DB::table('purchase_order_items')->count(),
            DB::table('goods_receipts')->count(), DB::table('orders')->count()];
    }

    public function test_low_stock_uses_recorded_pt_locations_and_inclusive_minimum(): void
    {
        [$item, $company, $actor] = $this->ready();
        $other = $this->company();
        $this->stock($item, $other, $actor, '0.000', '10.000');
        $empty = $this->sku($item->category);
        $this->stock($empty, $company, $actor, '0.000', '1.000');
        $this->stock($empty, $company, $actor, '1.000', '0.000');
        $this->sku($item->category); // No recorded location, not assumed zero.
        $normal = $this->sku($item->category);
        $this->stock($normal, $company, $actor, '0.000', '3.000');
        $nonAtk = $this->sku($this->category());
        $this->stock($nonAtk, $company, $actor, '0.000', '1.000');
        $inactive = $this->sku($item->category, ['is_active' => false]);
        $this->stock($inactive, $company, $actor, '0.000', '1.000');
        $url = self::BASE.'/low-stock?company_id='.$company->id;
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.item_id', (int) $item->id)->assertJsonPath('data.0.stock_quantity', '2.000')
            ->assertJsonPath('data.1.item_id', (int) $empty->id)->assertJsonPath('data.1.stock_quantity', '0.000')
            ->assertJsonPath('meta.balance_basis', 'recorded_company_locations');
        $this->getJson($url.'&page=2&per_page=1')->assertOk()->assertJsonPath('data.0.item_id', (int) $empty->id);
        $this->getJson(self::BASE.'/low-stock?company_id='.$other->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_proposal_is_read_only_for_inventory_and_purchasing_and_replays_exactly(): void
    {
        [$item, $company, $actor] = $this->ready();
        $before = $this->snapshot($item);
        $data = $this->payload($item, $company);
        $first = $this->postJson($this->url(), $data)->assertCreated()
            ->assertJsonPath('data.stock_snapshot', '2.000')->assertJsonPath('data.minimum_snapshot', '2.000')
            ->assertJsonPath('data.quantity', '10.000')->assertJsonPath('data.proposed_by', (int) $actor->id)
            ->assertJsonPath('data.po_line_hint.item_id', (int) $item->id)->assertJsonPath('data.po_line_hint.quantity', '10.000')
            ->assertJsonMissingPath('data.fingerprint')->assertJsonMissingPath('data.idempotency_key');
        $this->assertSame('ATK-PROP-'.$first->json('data.id'), $first->json('data.po_line_hint.notes'));
        $this->assertSame($first->json('data'), $this->postJson($this->url(), $data)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->postJson($this->url(), array_replace($data, ['quantity' => '11.000']))->assertConflict();
        $this->assertEquals($before, $this->snapshot($item));
        $this->assertSame(1, MaintenanceAtkProcurementProposal::query()->where('item_id', $item->id)->count());
        $this->assertFalse($actor->can('po.create'));
    }

    public function test_stale_stock_non_low_and_unregistered_location_rejected_but_receipt_survives(): void
    {
        [$item, $company, $actor] = $this->ready();
        $data = $this->payload($item, $company);
        $this->postJson($this->url(), array_replace($data, ['expected_stock' => '1.000']))->assertConflict();
        $first = $this->postJson($this->url(), $data)->assertCreated();
        $this->stock($item, $company, $actor, '2.000', '3.000');
        $this->postJson($this->url(), array_replace($this->payload($item, $company), ['expected_stock' => '3.000']))->assertConflict();
        $other = $this->company();
        $this->postJson($this->url(), array_replace($this->payload($item, $other), ['expected_stock' => '0']))->assertConflict();
        $this->assertSame($first->json('data'), $this->postJson($this->url(), $data)->assertOk()->json('data'));
    }

    public function test_permissions_separate_proposal_from_po_creation_and_no_automatic_grants(): void
    {
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        $data = $this->payload($item, $company);
        $this->postJson($this->url(), $data)->assertUnauthorized();
        $this->getJson(self::BASE.'/low-stock?company_id='.$company->id)->assertUnauthorized();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090037_register_maintenance_atk_procurement_permissions.php'))->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        foreach (self::WRITE as $permission) {
            $this->actor(array_values(array_diff(self::WRITE, [$permission])));
            $this->postJson($this->url(), $data)->assertForbidden();
        }
        $this->actor(['po.create']);
        $this->getJson($this->history($company))->assertForbidden();
        $this->postJson($this->url(), $data)->assertForbidden();
        [$item, $company, $actor] = $this->ready();
        $payload = $this->payload($item, $company);
        $this->postJson($this->url(), $payload)->assertCreated();
        $actor->revokePermissionTo('maintenance.atk.procurement.propose');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson($this->url(), $payload)->assertForbidden();
        $reader = $this->actor([...self::READ, 'po.create']);
        $this->getJson($this->history($company))->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($this->url(), $payload)->assertForbidden();
        $this->assertTrue($reader->can('po.create'));
    }

    public function test_rejects_ineligible_sku_company_and_spoofed_input(): void
    {
        [$item, $company] = $this->ready();
        $payload = $this->payload($item, $company);
        foreach (['supplier_id', 'status', 'stock_snapshot', 'proposed_by', 'purchase_order_id', 'created_at'] as $field) {
            $this->postJson($this->url(), $payload + [$field => 1])->assertUnprocessable();
        }
        foreach ([['quantity' => '0'], ['quantity' => 1], ['quantity' => '1.0001'],
            ['item_id' => (string) $item->id], ['proposal_type' => 'automatic'], ['reason' => ' ']] as $changes) {
            $this->postJson($this->url(), array_replace($payload, $changes))->assertUnprocessable();
        }
        $item->category->update(['is_atk' => false]);
        $this->postJson($this->url(), $payload)->assertConflict();
        $item->category->update(['is_atk' => true]);
        $item->forceFill(['awaiting_first_receipt' => true])->save();
        $this->postJson($this->url(), $payload)->assertConflict();
        $item->forceFill(['awaiting_first_receipt' => false])->save();
        $company->delete();
        $this->postJson($this->url(), $payload)->assertForbidden();
    }

    public function test_monthly_and_urgent_history_preserve_snapshots_and_pt_boundaries(): void
    {
        [$item, $company, $actor] = $this->ready();
        $other = $this->company();
        $this->stock($item, $other, $actor, '0.000', '2.000');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 16:59:59', 'UTC'));
        try {
            $this->postJson($this->url(), $this->payload($item, $company))->assertCreated();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 17:00:00', 'UTC'));
            $id = $this->postJson($this->url(), $this->payload($item, $company))->assertCreated()->json('data.id');
            $this->postJson($this->url(), array_replace($this->payload($item, $company), ['proposal_type' => 'urgent']))->assertCreated();
            $this->postJson($this->url(), $this->payload($item, $other))->assertCreated();
            $item->category->update(['is_atk' => false]);
            $this->actor(self::READ);
            $url = $this->history($company, ['month' => '2026-12']);
            $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.timezone', 'Asia/Jakarta');
            $this->getJson($url.'&proposal_type=monthly')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
            $this->getJson($url.'&page=2&per_page=1')->assertOk()->assertJsonPath('data.0.id', $id);
        } finally {
            $this->travelBack();
        }
    }

    public function test_history_immutable_and_query_validation(): void
    {
        [$item, $company] = $this->ready();
        $id = $this->postJson($this->url(), $this->payload($item, $company))->assertCreated()->json('data.id');
        $row = MaintenanceAtkProcurementProposal::query()->findOrFail($id);
        foreach ([fn () => $row->forceFill(['reason' => 'Changed'])->save(), fn () => $row->delete()] as $operation) {
            try {
                $operation();
                $this->fail('Expected immutable history.');
            } catch (LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        try {
            (require database_path('migrations/2026_12_15_090036_create_maintenance_atk_procurement_proposals_table.php'))->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }
        $this->getJson(self::BASE.'/low-stock')->assertUnprocessable();
        $this->getJson(self::BASE.'/low-stock?company_id='.$company->id.'&per_page=101')->assertUnprocessable();
        $this->getJson($this->history($company, ['month' => '2026-13']))->assertUnprocessable();
        $this->getJson($this->history($company, ['status' => 'approved']))->assertUnprocessable();
        $this->assertDatabaseHas('maintenance_atk_procurement_proposals', ['id' => $id]);
    }
}
