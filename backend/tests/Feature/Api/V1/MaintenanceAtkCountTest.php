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
use App\Domain\Maintenance\Models\MaintenanceAtkCount;
use RuntimeException;
use LogicException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceAtkCountTest extends TestCase
{
    use DatabaseTransactions;

    private const READ = ['inventory.view', 'maintenance.atk.view', 'maintenance.atk.view-all-companies'];
    private const BASE = '/api/v1/maintenance/atk/counts';
    private const WRITE = ['inventory.adjust', 'maintenance.atk.opname', 'maintenance.atk.opname-all-companies'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        app(ModulePermissionRegistrar::class)->register(['inventory.view', 'inventory.adjust']);
        (require database_path('migrations/2026_12_15_090033_register_maintenance_atk_report_permissions.php'))->up();
        (require database_path('migrations/2026_12_15_090035_register_maintenance_atk_count_permissions.php'))->up();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('atk_count_'.Str::lower(Str::random(12)), 'web'));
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

    private function ready(string $stock = '5.125'): array
    {
        $actor = $this->actor(self::WRITE);
        $company = $this->company();
        $item = $this->sku($this->category(['is_atk' => true]));
        if ($stock !== '0.000') {
            app(StockService::class)->adjustTo($item->id, '0.000', $stock, 'Opening physical stock',
                $actor->id, (string) Str::uuid(), $company->id);
        }
        return [$item, $company, $actor];
    }

    private function payload(Item $item, Company $company, string $expected = '5.125', string $counted = '3.000'): array
    {
        return ['item_id' => (int) $item->id, 'company_id' => (int) $company->id,
            'expected_quantity' => $expected, 'counted_quantity' => $counted, 'count_type' => 'monthly',
            'reason' => 'Physical count by Warehouse', 'idempotency_key' => (string) Str::uuid()];
    }

    private function snapshot(Item $item): array
    {
        return [$item->fresh()->getAttributes(),
            DB::table('inventory_balances')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_adjustments')->where('item_id', $item->id)->orderBy('id')->get()->toArray(),
            DB::table('stock_movements')->where('item_id', $item->id)->orderBy('id')->get()->toArray()];
    }

    private function history(Company $company, array $filters = []): string
    {
        return self::BASE.'?'.http_build_query(array_replace(['company_id' => $company->id,
            'month' => now('Asia/Jakarta')->format('Y-m')], $filters));
    }

    public function test_discrepancies_use_existing_adjustment_and_exact_replay(): void
    {
        [$item, $company, $actor] = $this->ready();
        $other = $this->company();
        app(StockService::class)->adjustTo($item->id, '0.000', '2.500', 'Other PT stock', $actor->id, (string) Str::uuid(), $other->id);
        $data = $this->payload($item, $company);
        $first = $this->postJson(self::BASE, $data)->assertCreated()->assertJsonPath('data.result', 'adjusted')
            ->assertJsonPath('data.quantity_difference', '-2.125')->assertJsonPath('data.counted_by', (int) $actor->id)
            ->assertJsonPath('meta.replayed', false)->assertJsonMissingPath('data.idempotency_key')->assertJsonMissingPath('data.fingerprint');
        $id = $first->json('data.stock_adjustment_id');
        $this->assertDatabaseHas('stock_adjustments', ['id' => $id, 'item_id' => $item->id, 'company_id' => $company->id, 'stock_after' => '3.000']);
        $this->assertDatabaseHas('stock_movements', ['id' => $first->json('data.movement_id'), 'stock_adjustment_id' => $id,
            'movement_type' => 'adjustment', 'quantity_change' => '-2.125']);
        $this->assertSame($first->json('data'), $this->postJson(self::BASE, $data)->assertOk()->assertJsonPath('meta.replayed', true)->json('data'));
        $this->postJson(self::BASE, array_replace($data, ['counted_quantity' => '4.000']))->assertConflict();
        $this->assertSame('5.500', $item->fresh()->stock_quantity);
        $plus = $this->payload($item, $company, '3.000', '4.125');
        $plus['count_type'] = 'ad_hoc';
        $this->postJson(self::BASE, $plus)->assertCreated()->assertJsonPath('data.quantity_difference', '1.125');
        $this->assertSame('6.625', $item->fresh()->stock_quantity);
        $this->assertSame(2, MaintenanceAtkCount::query()->where('item_id', $item->id)->count());
    }

    public function test_matched_count_records_evidence_without_any_inventory_write(): void
    {
        [$item, $company] = $this->ready();
        $before = $this->snapshot($item);
        $payload = $this->payload($item, $company, '5.125', '5.125');
        $first = $this->postJson(self::BASE, $payload)->assertCreated()->assertJsonPath('data.result', 'matched')
            ->assertJsonPath('data.stock_adjustment_id', null)->assertJsonPath('data.movement_id', null)
            ->assertJsonPath('data.quantity_difference', '0.000');
        $this->assertSame($first->json('data'), $this->postJson(self::BASE, $payload)->assertOk()->json('data'));
        $this->assertEquals($before, $this->snapshot($item));
        [$empty, $pt] = $this->ready('0.000');
        $before = $this->snapshot($empty);
        $this->postJson(self::BASE, $this->payload($empty, $pt, '0', '0'))->assertCreated()->assertJsonPath('data.result', 'matched');
        $this->assertEquals($before, $this->snapshot($empty));
    }

    public function test_stale_expected_balance_conflicts_even_for_matched_input(): void
    {
        [$item, $company] = $this->ready();
        $before = $this->snapshot($item);
        foreach (['3.000', '4.000'] as $counted) {
            $this->postJson(self::BASE, $this->payload($item, $company, '3.000', $counted))->assertConflict();
        }
        $this->assertSame(0, MaintenanceAtkCount::query()->where('item_id', $item->id)->count());
        $this->assertEquals($before, $this->snapshot($item));
    }

    public function test_permissions_are_explicit_and_report_read_does_not_grant_adjustment(): void
    {
        $item = $this->sku($this->category(['is_atk' => true]));
        $company = $this->company();
        $data = $this->payload($item, $company, '0', '1');
        $this->postJson(self::BASE, $data)->assertUnauthorized();
        $this->getJson($this->history($company))->assertUnauthorized();
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        (require database_path('migrations/2026_12_15_090035_register_maintenance_atk_count_permissions.php'))->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
        foreach (self::WRITE as $permission) {
            $this->actor(array_values(array_diff(self::WRITE, [$permission])));
            $this->postJson(self::BASE, $data)->assertForbidden();
        }
        $this->actor(self::READ);
        $this->postJson(self::BASE, $data)->assertForbidden();
        $this->getJson($this->history($company))->assertOk();
        $actor = $this->actor(self::WRITE);
        $this->postJson(self::BASE, $data)->assertCreated();
        $this->getJson($this->history($company))->assertForbidden();
        $actor->revokePermissionTo('maintenance.atk.opname');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson(self::BASE, $data)->assertForbidden();
    }

    public function test_rejects_non_atk_inactive_pending_asset_and_deleted_company(): void
    {
        [$item, $company] = $this->ready();
        $category = $item->category;
        foreach ([
            $this->sku($this->category()),
            $this->sku($category, ['item_type' => 'office_asset']),
            $this->sku($category, ['is_active' => false]),
        ] as $invalid) {
            $this->postJson(self::BASE, $this->payload($invalid, $company, '0', '1'))->assertConflict();
        }
        $pending = $this->sku($category);
        $pending->forceFill(['awaiting_first_receipt' => true])->save();
        $this->postJson(self::BASE, $this->payload($pending, $company, '0', '1'))->assertConflict();
        $category->update(['is_active' => false]);
        $this->postJson(self::BASE, $this->payload($item, $company))->assertConflict();
        $category->update(['is_active' => true]);
        $company->delete();
        $this->postJson(self::BASE, $this->payload($item, $company))->assertForbidden();
    }

    public function test_strict_input_and_cross_actor_key_conflict(): void
    {
        [$item, $company] = $this->ready();
        $payload = $this->payload($item, $company);
        foreach (['counted_by', 'stock_adjustment_id', 'quantity_difference', 'created_at'] as $field) {
            $this->postJson(self::BASE, $payload + [$field => 1])->assertUnprocessable();
        }
        foreach ([['item_id' => (string) $item->id], ['counted_quantity' => '-1'], ['counted_quantity' => 1],
            ['expected_quantity' => '5.1251'], ['count_type' => 'weekly'], ['reason' => ' '], ['idempotency_key' => 'bad']] as $changes) {
            $this->postJson(self::BASE, array_replace($payload, $changes))->assertUnprocessable();
        }
        $this->postJson(self::BASE.'?company_id=1', $payload)->assertUnprocessable();
        $this->postJson(self::BASE, $payload)->assertCreated();
        $this->actor(self::WRITE);
        $this->postJson(self::BASE, $payload)->assertConflict();
    }

    public function test_monthly_history_uses_wib_and_survives_reclassification(): void
    {
        [$item, $company] = $this->ready();
        $other = $this->company();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 16:59:59', 'UTC'));
        try {
            $this->postJson(self::BASE, $this->payload($item, $company, '5.125', '5.125'))->assertCreated();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 17:00:00', 'UTC'));
            $id = $this->postJson(self::BASE, $this->payload($item, $company))->assertCreated()->json('data.id');
            $this->postJson(self::BASE, $this->payload($item, $other, '0', '0'))->assertCreated();
            $payload = $this->payload($item, $company, '3.000', '3.000');
            $payload['count_type'] = 'ad_hoc';
            $this->postJson(self::BASE, $payload)->assertCreated();
            $item->category->update(['is_atk' => false]);
            $this->actor(self::READ);
            $url = $this->history($company, ['month' => '2026-12']);
            $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.timezone', 'Asia/Jakarta');
            $this->getJson($url.'&count_type=monthly')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
            $this->getJson($url.'&page=2&per_page=1')->assertOk()->assertJsonPath('data.0.id', $id);
            $this->getJson($this->history($company, ['month' => '2026-13']))->assertUnprocessable();
        } finally {
            $this->travelBack();
        }
    }

    public function test_failure_after_adjustment_rolls_back_count_and_inventory(): void
    {
        [$item, $company] = $this->ready();
        $before = $this->snapshot($item);
        $payload = $this->payload($item, $company);
        $dispatcher = MaintenanceAtkCount::getEventDispatcher();
        MaintenanceAtkCount::setEventDispatcher(clone $dispatcher);
        MaintenanceAtkCount::created(static function (): void { throw new RuntimeException('Synthetic count failure'); });
        try {
            $this->withoutExceptionHandling();
            try {
                $this->postJson(self::BASE, $payload);
                $this->fail('Expected synthetic failure.');
            } catch (RuntimeException $e) {
                $this->assertSame('Synthetic count failure', $e->getMessage());
            }
        } finally {
            MaintenanceAtkCount::setEventDispatcher($dispatcher);
            $this->withExceptionHandling();
        }
        $this->assertEquals($before, $this->snapshot($item));
        $this->assertSame(0, MaintenanceAtkCount::query()->where('item_id', $item->id)->count());
        $this->postJson(self::BASE, $payload)->assertCreated();
    }

    public function test_corrupt_link_fails_read_and_replay_and_immutable_history_is_protected(): void
    {
        [$item, $company] = $this->ready();
        $payload = $this->payload($item, $company);
        $receipt = $this->postJson(self::BASE, $payload)->assertCreated();
        $row = MaintenanceAtkCount::query()->findOrFail($receipt->json('data.id'));
        foreach ([fn () => $row->forceFill(['reason' => 'Changed'])->save(), fn () => $row->delete()] as $operation) {
            try {
                $operation();
                $this->fail('Expected immutable history.');
            } catch (LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        try {
            (require database_path('migrations/2026_12_15_090034_create_maintenance_atk_counts_table.php'))->down();
            $this->fail('Expected rollback guard.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }
        DB::table('stock_movements')->where('id', $receipt->json('data.movement_id'))->update(['quantity_change' => '-1.000']);
        $this->postJson(self::BASE, $payload)->assertConflict();
        $this->actor(self::READ);
        $this->getJson($this->history($company))->assertConflict();
    }
}
