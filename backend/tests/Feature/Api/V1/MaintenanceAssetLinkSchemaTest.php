<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceAssetLinkSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());

        $this->assertSame(
            'mysql',
            DB::getDefaultConnection()
        );

        $this->assertSame(
            'purchasing_test',
            DB::selectOne('SELECT DATABASE() AS name')->name
        );
    }

    private function company(): Company
    {
        return Company::query()->create([
            'name' => 'PT LINK ' . Str::upper(Str::random(12)),
        ]);
    }

    private function item(): Item
    {
        $suffix = Str::upper(Str::random(10));

        $category = Category::query()->create([
            'code' => 'CAT-' . $suffix,
            'name' => 'Kategori Aset ' . $suffix,
            'is_active' => true,
        ]);

        $item = Item::query()->create([
            'category_id' => $category->id,
            'sku' => 'LINK-' . $suffix,
            'name' => 'Laptop Operasional',
            'item_type' => 'office_asset',
            'unit' => 'pcs',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);

        $item->is_asset_trackable = true;
        $item->save();

        return $item->refresh();
    }

    private function officeAsset(
        Item $item,
        Company $company
    ): OfficeAsset {
        // Fixture langsung untuk pengujian schema.
        // Bukan pengganti StockService atau AssetWorkflow.

        return OfficeAsset::query()->create([
            'asset_code' => 'AST-' . Str::upper(
                Str::random(14)
            ),
            'item_id' => $item->id,
            'company_id' => $company->id,
            'status' => 'available',
            'condition' => 'good',
        ]);
    }

    private function maintenanceAsset(
        Company $owner,
        User $actor,
        int $sequence = 1,
        ?OfficeAsset $officeAsset = null,
        ?string $code = null
    ): MaintenanceAsset {
        $asset = new MaintenanceAsset();

        $asset->company_id = $owner->id;
        $asset->office_asset_id = $officeAsset?->id;
        $asset->item_id = $officeAsset?->item_id;

        $asset->sequence_number = $sequence;

        $asset->asset_code = $code
            ?? $officeAsset?->asset_code
            ?? 'MGA-' . Str::upper(Str::random(14));

        $asset->asset_name = 'Aset Pengujian Integrasi';
        $asset->asset_type = 'office_equipment';

        $asset->registration_source = $officeAsset === null
            ? 'legacy_manual'
            : 'inventory_asset';

        $asset->registered_by = $actor->id;
        $asset->registered_at = now();
        $asset->is_active = true;

        $asset->save();

        return $asset->refresh();
    }

    public function test_office_asset_link_column_exists(): void
    {
        $this->assertTrue(
            Schema::hasColumn(
                'maintenance_assets',
                'office_asset_id'
            )
        );
    }

    public function test_relationship_works_in_both_directions(): void
    {
        $company = $this->company();
        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $item = $this->item();

        $officeAsset = $this->officeAsset(
            $item,
            $company
        );

        $maintenanceAsset = $this->maintenanceAsset(
            $company,
            $actor,
            officeAsset: $officeAsset
        );

        $this->assertSame(
            $officeAsset->id,
            $maintenanceAsset->officeAsset->id
        );

        $this->assertSame(
            $maintenanceAsset->id,
            $officeAsset->fresh()->maintenanceAsset->id
        );

        $this->assertSame(
            $officeAsset->asset_code,
            $maintenanceAsset->asset_code
        );

        $this->assertSame(
            $item->id,
            $maintenanceAsset->item_id
        );
    }

    public function test_owner_and_inventory_location_can_be_different(): void
    {
        $owner = $this->company();
        $location = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $officeAsset = $this->officeAsset(
            $this->item(),
            $location
        );

        $maintenanceAsset = $this->maintenanceAsset(
            $owner,
            $actor,
            officeAsset: $officeAsset
        );

        $this->assertSame(
            $owner->id,
            $maintenanceAsset->company->id
        );

        $this->assertSame(
            $location->id,
            $maintenanceAsset->officeAsset->company->id
        );

        $this->assertNotSame(
            $maintenanceAsset->company_id,
            $officeAsset->company_id
        );
    }

    public function test_legacy_assets_can_have_null_office_asset_id(): void
    {
        $company = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $first = $this->maintenanceAsset(
            $company,
            $actor,
            1
        );

        $second = $this->maintenanceAsset(
            $company,
            $actor,
            2
        );

        $this->assertNull($first->office_asset_id);
        $this->assertNull($second->office_asset_id);

        $this->assertNull($first->officeAsset);
        $this->assertNull($second->officeAsset);

        $this->assertNotSame(
            $first->id,
            $second->id
        );
    }

    public function test_one_office_asset_cannot_have_two_maintenance_assets(): void
    {
        $company = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $officeAsset = $this->officeAsset(
            $this->item(),
            $company
        );

        $this->maintenanceAsset(
            $company,
            $actor,
            1,
            $officeAsset
        );

        try {
            $this->maintenanceAsset(
                $company,
                $actor,
                2,
                $officeAsset,
                'DIFFERENT-' . Str::upper(Str::random(12))
            );

            $this->fail(
                'OfficeAsset tidak boleh memiliki dua profil Maintenance.'
            );
        } catch (QueryException $exception) {
            // MySQL duplicate unique key.
            $this->assertSame(
                1062,
                (int) ($exception->errorInfo[1] ?? 0)
            );
        }

        $this->assertSame(
            1,
            MaintenanceAsset::query()
                ->where('office_asset_id', $officeAsset->id)
                ->count()
        );
    }

    public function test_nonexistent_office_asset_cannot_be_linked(): void
    {
        $company = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $asset = $this->maintenanceAsset(
            $company,
            $actor
        );

        $asset->office_asset_id = 9999999999;

        try {
            $asset->save();

            $this->fail(
                'Relasi ke OfficeAsset yang tidak tersedia harus ditolak.'
            );
        } catch (QueryException $exception) {
            // MySQL foreign key violation.
            $this->assertSame(
                1452,
                (int) ($exception->errorInfo[1] ?? 0)
            );
        }

        $this->assertNull(
            $asset->refresh()->office_asset_id
        );
    }

    public function test_linked_office_asset_cannot_be_hard_deleted(): void
    {
        $company = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $officeAsset = $this->officeAsset(
            $this->item(),
            $company
        );

        $this->maintenanceAsset(
            $company,
            $actor,
            officeAsset: $officeAsset
        );

        try {
            DB::table('office_assets')
                ->where('id', $officeAsset->id)
                ->delete();

            $this->fail(
                'OfficeAsset yang terhubung tidak boleh dihapus.'
            );
        } catch (QueryException $exception) {
            // MySQL restrict on delete.
            $this->assertSame(
                1451,
                (int) ($exception->errorInfo[1] ?? 0)
            );
        }

        $this->assertDatabaseHas('office_assets', [
            'id' => $officeAsset->id,
        ]);
    }

    public function test_linking_asset_does_not_mutate_inventory(): void
    {
        $company = $this->company();

        $actor = User::factory()->create([
            'is_active' => true,
        ]);

        $item = $this->item();

        $officeAsset = $this->officeAsset(
            $item,
            $company
        );

        $stockBefore = $item->fresh()->stock_quantity;
        $officeBefore = $officeAsset->fresh()->getAttributes();

        $balancesBefore = DB::table('inventory_balances')
            ->where('item_id', $item->id)
            ->orderBy('id')
            ->get()
            ->toArray();

        $movementsBefore = DB::table('stock_movements')->count();
        $assetEventsBefore = DB::table('asset_events')->count();

        $this->maintenanceAsset(
            $company,
            $actor,
            officeAsset: $officeAsset
        );

        $this->assertSame(
            $stockBefore,
            $item->fresh()->stock_quantity
        );

        $this->assertSame(
            $officeBefore,
            $officeAsset->fresh()->getAttributes()
        );

        $this->assertEquals(
            $balancesBefore,
            DB::table('inventory_balances')
                ->where('item_id', $item->id)
                ->orderBy('id')
                ->get()
                ->toArray()
        );

        $this->assertSame(
            $movementsBefore,
            DB::table('stock_movements')->count()
        );

        $this->assertSame(
            $assetEventsBefore,
            DB::table('asset_events')->count()
        );
    }
}
