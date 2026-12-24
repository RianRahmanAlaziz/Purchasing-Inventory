<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Authorization\Services\ModulePermissionRegistrar;
use App\Domain\Company\Models\Company;
use App\Domain\Category\Models\Category;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Import\OpeningAssetWorkbook;
use App\Domain\Maintenance\Import\ReadOpeningAssetWorkbook;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

final class MaintenanceOpeningWorkbookTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/maintenance';
    private const PERMISSIONS = [
        'maintenance.assets.register-existing', 'maintenance.assets.manage-all-companies',
        'maintenance.assets.view', 'maintenance.assets.view-all-companies',
        'maintenance.assets.import-existing', 'maintenance.assets.export',
    ];

    private array $files = [];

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
        foreach ($this->files as $file) {
            @unlink($file);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(bool $allowed = true, bool $scope = true): User
    {
        $role = Role::findOrCreate('hr', 'web');
        $role->syncPermissions($allowed ? self::PERMISSIONS : array_slice(self::PERMISSIONS, 0, 4));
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
        return Company::query()->create(['name' => 'PT Workbook '.Str::random(12)]);
    }

    private function row(Company $company, string $name = 'Kendaraan Existing'): array
    {
        return ['Manual', (string) $company->id, 'TAG-'.Str::upper(Str::random(12)), '', $name,
            'Kendaraan', 'SN-'.Str::upper(Str::random(12)), '', '', '2020-01-01', 'Pendataan fisik awal perusahaan.'];
    }

    private function workbook(array $rows): string
    {
        $path = app(OpeningAssetWorkbook::class)->write(['Data Aset' => [
            array_values(ReadOpeningAssetWorkbook::LABELS), ...$rows,
        ]]);
        $this->files[] = $path;

        return $path;
    }

    private function file(string $path): UploadedFile
    {
        return new UploadedFile($path, 'opening.xlsx', OpeningAssetWorkbook::MIME, null, true);
    }

    private function upload(string $endpoint, string $path, array $fields = [])
    {
        return $this->post(self::BASE.$endpoint, ['file' => $this->file($path)] + $fields, ['Accept' => 'application/json']);
    }

    public function test_preview_and_atomic_import_across_companies_then_replay(): void
    {
        $this->actor();
        $a = $this->company();
        $b = $this->company();
        $file = $this->workbook([$this->row($a), $this->row($b)]);
        $assets = DB::table('maintenance_assets')->count();
        $movements = DB::table('stock_movements')->count();
        $preview = $this->upload('/opening-assets/import/preview', $file)->assertOk()->assertJsonPath('data.valid_count', 2);
        $this->assertSame($assets, DB::table('maintenance_assets')->count());
        $fields = ['file_sha256' => $preview->json('data.file_sha256'), 'idempotency_key' => (string) Str::uuid()];
        $this->upload('/opening-assets/import', $file, $fields)->assertCreated()->assertJsonPath('data.created_count', 2);
        $this->upload('/opening-assets/import', $file, $fields)->assertOk()->assertJsonPath('data.replayed', true);
        $this->upload('/opening-assets/import', $file, array_replace($fields, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $this->assertSame($assets + 2, DB::table('maintenance_assets')->count());
        $this->assertSame($movements, DB::table('stock_movements')->count());
    }

    public function test_duplicate_rows_block_entire_file(): void
    {
        $this->actor();
        $a = $this->row($this->company());
        $file = $this->workbook([$a, $a]);
        $before = DB::table('maintenance_assets')->count();
        $preview = $this->upload('/opening-assets/import/preview', $file)->assertOk()->assertJsonPath('data.invalid_count', 1);
        $this->upload('/opening-assets/import', $file, [
            'file_sha256' => $preview->json('data.file_sha256'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable();
        $this->assertSame($before, DB::table('maintenance_assets')->count());
    }

    public function test_preview_hash_must_match_commit(): void
    {
        $this->actor();
        $file = $this->workbook([$this->row($this->company())]);
        $this->upload('/opening-assets/import', $file, [
            'file_sha256' => str_repeat('0', 64), 'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable();
    }

    public function test_permissions_for_template_preview_and_export(): void
    {
        $this->actor(false);
        $this->getJson(self::BASE.'/opening-assets/import/template')->assertForbidden();
        $file = $this->workbook([$this->row($this->company())]);
        $this->upload('/opening-assets/import/preview', $file)->assertForbidden();
        $this->getJson(self::BASE.'/assets/export')->assertForbidden();
    }

    public function test_no_company_scope_cannot_export_or_preview(): void
    {
        $this->actor(true, false);
        $company = $this->company();
        $file = $this->workbook([$this->row($company)]);
        $this->getJson(self::BASE.'/assets/export?company_id='.$company->id)->assertForbidden();
        $this->upload('/opening-assets/import/preview', $file)->assertForbidden();
    }

    public function test_inventory_row_links_existing_stock_adjustment_unit(): void
    {
        $actor = $this->actor();
        $company = $this->company();
        $category = Category::query()->create([
            'code' => 'OW'.Str::upper(Str::random(8)), 'name' => 'Opening Workbook '.Str::random(8), 'is_active' => true,
        ]);
        $item = Item::query()->create([
            'category_id' => $category->id, 'sku' => 'OW-'.Str::upper(Str::random(12)),
            'name' => 'Unit Inventory existing', 'unit' => 'pcs', 'minimum_stock' => '0.000',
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
        $file = $this->workbook([[
            'Inventory', (string) $company->id, '', $office->asset_code, 'Unit Existing',
            'Kendaraan', '', '', '', '', 'Registrasi unit Inventory existing.',
        ]]);
        $before = DB::table('stock_movements')->count();
        $preview = $this->upload('/opening-assets/import/preview', $file)->assertOk()->assertJsonPath('data.valid_count', 1);
        $this->upload('/opening-assets/import', $file, [
            'file_sha256' => $preview->json('data.file_sha256'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.assets.0.asset_code', $office->asset_code);
        $this->assertDatabaseHas('maintenance_assets', [
            'office_asset_id' => $office->id, 'asset_code' => $office->asset_code,
            'company_id' => $company->id,
        ]);
        $this->assertSame($before, DB::table('stock_movements')->count());
    }

    public function test_export_respects_company_filter_and_uses_literal_text(): void
    {
        $this->actor();
        $a = $this->company();
        $b = $this->company();
        $file = $this->workbook([$this->row($a, '=1+1'), $this->row($b, 'Excluded Company Asset')]);
        $preview = $this->upload('/opening-assets/import/preview', $file)->assertOk();
        $this->upload('/opening-assets/import', $file, [
            'file_sha256' => $preview->json('data.file_sha256'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $response = $this->get(self::BASE.'/assets/export?company_id='.$a->id)
            ->assertOk()->assertDownload('master-aset.xlsx');
        $path = $response->baseResponse->getFile()->getPathname();
        $this->files[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertIsString($sheet);
            $this->assertStringContainsString('=1+1', $sheet);
            $this->assertStringNotContainsString('<f>', $sheet);
            $this->assertStringNotContainsString('Excluded Company Asset', $sheet);
        } finally {
            $zip->close();
        }
    }

    public function test_template_is_real_xlsx(): void
    {
        $this->actor();
        $this->company();
        $response = $this->get(self::BASE.'/opening-assets/import/template')
            ->assertOk()->assertDownload('template-opening-asset.xlsx');
        $path = $response->baseResponse->getFile()->getPathname();
        $this->files[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $this->assertStringContainsString('Data Aset', $zip->getFromName('xl/workbook.xml'));
            $this->assertStringContainsString('dataValidations', $zip->getFromName('xl/worksheets/sheet1.xml'));
        } finally {
            $zip->close();
        }
    }
}
