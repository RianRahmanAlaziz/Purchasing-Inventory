<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Item\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InventoryAuditCommandTest extends TestCase
{
    use DatabaseTransactions;

    private Item $item;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);

        $suffix = substr((string) Str::uuid(), 0, 8);
        $this->company = Company::query()->create(['name' => 'PT Audit '.$suffix]);
        $category = Category::query()->create([
            'code' => 'AUD-'.$suffix, 'name' => 'Kategori Audit '.$suffix, 'is_active' => true,
        ]);
        $this->item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'AUD-'.$suffix,
            'name' => 'Mouse Audit '.$suffix, 'unit' => 'pcs',
            'item_type' => 'office_asset', 'minimum_stock' => '0.000', 'is_active' => true,
        ]);
        $actor = User::factory()->create(['is_active' => true]);
        app(StockService::class)->adjustTo(
            (int) $this->item->id, '0.000', '2.000', 'Saldo awal pengujian audit',
            (int) $actor->id, (string) Str::uuid(), (int) $this->company->id,
        );
    }

    public function test_consistent_stock_and_asset_units_pass(): void
    {
        $this->artisan('inventory:audit')->expectsOutputToContain('Audit lulus')->assertExitCode(0);
    }

    public function test_wrong_projection_is_reported_without_changing_stock(): void
    {
        // Simulasi korupsi data hanya pada fixture purchasing_test.
        DB::table('items')->where('id', $this->item->id)->update(['stock_quantity' => '9.000']);

        $this->artisan('inventory:audit')->expectsOutputToContain('stock_projection_mismatch')->assertExitCode(1);

        $this->assertSame('9.000', (string) $this->item->fresh()->stock_quantity);
    }

    public function test_missing_available_unit_is_reported_without_repair(): void
    {
        DB::table('inventory_balances')->where('item_id', $this->item->id)
            ->where('company_id', $this->company->id)->update(['quantity' => '3.000']);
        DB::table('items')->where('id', $this->item->id)->update(['stock_quantity' => '3.000']);

        $this->artisan('inventory:audit')->expectsOutputToContain('asset_available_mismatch')->assertExitCode(1);

        $this->assertSame('3.000', (string) $this->item->fresh()->stock_quantity);
        $this->assertSame(2, DB::table('office_assets')->where('item_id', $this->item->id)->count());
    }

    public function test_asset_in_transit_without_document_is_reported(): void
    {
        $assetId = DB::table('office_assets')->where('item_id', $this->item->id)->value('id');
        DB::table('office_assets')->where('id', $assetId)->update(['status' => 'in_transit']);
        DB::table('inventory_balances')->where('item_id', $this->item->id)
            ->where('company_id', $this->company->id)->update(['quantity' => '1.000']);
        DB::table('items')->where('id', $this->item->id)->update(['stock_quantity' => '1.000']);

        $this->artisan('inventory:audit')->expectsOutputToContain('asset_transit_mismatch')->assertExitCode(1);
    }
}
