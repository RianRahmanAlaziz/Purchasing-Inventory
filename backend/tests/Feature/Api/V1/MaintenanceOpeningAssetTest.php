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
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MaintenanceOpeningAssetTest extends TestCase
{
    use DatabaseTransactions;

    private const ENDPOINT = '/api/v1/maintenance/asset-registrations/opening';
    private const CANDIDATES = '/api/v1/maintenance/opening-asset-candidates';
    private const PERMISSIONS = [
        'maintenance.assets.register-existing',
        'maintenance.assets.manage-all-companies',
        'maintenance.assets.view',
        'maintenance.assets.view-all-companies',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);

        app(ModulePermissionRegistrar::class)->register(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(bool $allowed = true, bool $scope = true): User
    {
        $role = Role::findOrCreate('hr', 'web');
        $role->syncPermissions($allowed ? self::PERMISSIONS : []);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole($role);
        if ($scope) {
            $this->maintenanceAllCompaniesFixture($actor);
        }
        Sanctum::actingAs($actor, ['*']);

        return $actor;
    }

    private function company(): Company
    {
        return Company::query()->create(['name' => 'PT Opening '.Str::random(12)]);
    }

    private function payload(Company $company): array
    {
        return [
            'method' => 'manual',
            'company_id' => $company->id,
            'legacy_reference' => 'TAG-'.Str::upper(Str::random(12)),
            'asset_name' => 'Kendaraan Existing',
            'asset_type' => 'vehicle',
            'serial_number' => 'SN-'.Str::upper(Str::random(16)),
            'reason' => 'Pendataan fisik kendaraan existing.',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    public function test_manual_registration_has_audit_and_does_not_mutate_stock(): void
    {
        $actor = $this->actor();
        $company = $this->company();
        $body = $this->payload($company);
        $counts = $this->inventoryCounts();

        $response = $this->postJson(self::ENDPOINT, $body)->assertCreated();
        $id = $response->json('data.id');

        $this->assertDatabaseHas('maintenance_assets', [
            'id' => $id,
            'company_id' => $company->id,
            'registration_source' => 'legacy_manual',
            'office_asset_id' => null,
            'source_goods_receipt_item_id' => null,
        ]);
        $this->assertDatabaseHas('maintenance_opening_registrations', [
            'asset_id' => $id, 'registered_by' => $actor->id, 'method' => 'manual',
        ]);
        $this->assertDatabaseHas('maintenance_asset_change_events', [
            'asset_id' => $id, 'changed_by' => $actor->id,
        ]);
        $this->postJson(self::ENDPOINT, $body)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson(self::ENDPOINT, array_replace($body, ['asset_name' => 'Changed']))->assertConflict();
        $this->postJson(self::ENDPOINT, array_replace($body, [
            'idempotency_key' => (string) Str::uuid(),
        ]))->assertConflict();
        $this->assertSame($counts, $this->inventoryCounts());
    }

    public function test_duplicate_reference_cannot_register_second_manual_asset(): void
    {
        $this->actor();
        $body = $this->payload($this->company());
        $this->postJson(self::ENDPOINT, $body)->assertCreated();
        $this->postJson(self::ENDPOINT, array_replace($body, [
            'legacy_reference' => strtolower($body['legacy_reference']),
            'serial_number' => 'DIFFERENT-'.Str::random(16),
            'idempotency_key' => (string) Str::uuid(),
        ]))->assertConflict();
    }

    public function test_forbidden_without_permissions(): void
    {
        $this->actor(false);
        $this->postJson(self::ENDPOINT, $this->payload($this->company()))->assertForbidden();
        $this->getJson(self::CANDIDATES)->assertForbidden();
    }

    public function test_forbidden_without_company_scope(): void
    {
        $this->actor(true, false);
        $this->postJson(self::ENDPOINT, $this->payload($this->company()))->assertForbidden();
    }

    public function test_rejects_spoofed_identity_and_receipt(): void
    {
        $this->actor();
        $body = $this->payload($this->company());
        $body['asset_code'] = 'FAKE';
        $body['source_goods_receipt_item_id'] = 1;
        $this->postJson(self::ENDPOINT, $body)->assertUnprocessable();
    }

    public function test_inventory_opening_links_existing_unit_once_without_stock_change(): void
    {
        $actor = $this->actor();
        $company = $this->company();
        $category = Category::query()->create([
            'code' => 'OA'.Str::upper(Str::random(8)),
            'name' => 'Aset Opening '.Str::random(8), 'is_active' => true,
        ]);
        $item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'OA-'.Str::upper(Str::random(12)),
            'name' => 'Kendaraan dari stok awal', 'unit' => 'pcs', 'minimum_stock' => '0.000',
            'is_active' => true, 'item_type' => 'office_asset',
        ]);
        $item->forceFill(['is_asset_trackable' => true])->save();
        $adjustment = app(StockService::class)->adjustTo(
            (int) $item->id, '0.000', '1.000', 'Synthetic opening stock fixture',
            (int) $actor->id, (string) Str::uuid(), (int) $company->id,
        );
        $office = DB::table('office_assets')->where('source_type', 'stock_adjustment')
            ->where('source_id', $adjustment->id)->first();
        $this->assertNotNull($office);

        $url = self::CANDIDATES.'?company_id='.$company->id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.office_asset_id', (int) $office->id);
        $counts = $this->inventoryCounts();
        $body = [
            'method' => 'inventory', 'company_id' => $company->id,
            'office_asset_id' => $office->id, 'asset_name' => 'Unit existing',
            'asset_type' => 'vehicle', 'reason' => 'Link verified existing inventory unit.',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson(self::ENDPOINT, $body)->assertCreated()->assertJsonPath('data.asset_code', $office->asset_code);
        $this->postJson(self::ENDPOINT, $body)->assertOk();
        $this->postJson(self::ENDPOINT, array_replace($body, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('maintenance_assets', [
            'office_asset_id' => $office->id, 'company_id' => $company->id,
            'item_id' => $item->id, 'asset_code' => $office->asset_code,
            'source_goods_receipt_item_id' => null,
        ]);
        $this->assertSame($counts, $this->inventoryCounts());
    }

    private function inventoryCounts(): array
    {
        return array_map(fn (string $table): int => DB::table($table)->count(), [
            'purchase_orders', 'goods_receipts', 'stock_movements', 'stock_adjustments', 'office_assets', 'asset_events',
        ]);
    }
}
