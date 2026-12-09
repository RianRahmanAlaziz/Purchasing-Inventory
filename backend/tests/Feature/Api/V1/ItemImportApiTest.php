<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Import\ReadItemWorkbook;
use App\Domain\Item\Models\Item;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Phar;
use PharData;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class ItemImportApiTest extends TestCase
{
    use DatabaseTransactions;

    private Category $category;

    private Company $company;

    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        foreach (['items.create', 'items.manage', 'items.view', 'inventory.view', 'inventory.adjust', 'assets.manage'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->category = Category::query()->create(['code' => 'IMP', 'name' => 'Kategori Impor', 'is_active' => true]);
        $this->company = Company::query()->create(['name' => 'PT Impor', 'address' => 'Alamat pengujian']);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function actor(array $permissions = ['items.create'], string $roleName = 'staff_hr_ga'): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['is_active' => true])->assignRole($role);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function row(array $overrides = []): array
    {
        return array_replace(['sku' => 'IMP-001', 'nama_barang' => 'Kertas Impor', 'kode_kategori' => 'IMP', 'satuan' => 'rim',
            'jenis_barang' => 'consumable', 'stok_awal' => '0', 'harga' => '15000.50', 'stok_minimum' => '2', 'stok_maksimum' => '20'], $overrides);
    }

    private function xmlRows(array $rows, bool $shared = false, ?array $headers = null): array
    {
        $headers ??= array_combine(ReadItemWorkbook::HEADERS, ReadItemWorkbook::HEADERS);
        $strings = [];
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach (array_merge([$headers], $rows) as $offset => $row) {
            $number = $offset + 1;
            $xml .= '<row r="'.$number.'">';
            foreach (array_keys($headers) as $index => $header) {
                $reference = chr(65 + $index).$number;
                $value = $row[$header] ?? '';
                if (is_array($value)) {
                    $xml .= '<c r="'.$reference.'"><f>'.htmlspecialchars($value['formula'], ENT_XML1).'</f><v>2</v></c>';
                } elseif ($shared) {
                    $strings[] = (string) $value;
                    $xml .= '<c r="'.$reference.'" t="s"><v>'.(count($strings) - 1).'</v></c>';
                } else {
                    $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars((string) $value, ENT_XML1).'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        return [$xml.'</sheetData></worksheet>', $strings];
    }

    private function workbook(array $rows, array $extraEntries = [], bool $shared = false, ?string $sheetXml = null, ?array $headers = null): UploadedFile
    {
        $path = sys_get_temp_dir().'/item-import-test-'.Str::uuid().'.xlsx';
        $this->temporaryFiles[] = $path;
        [$worksheet, $strings] = $this->xmlRows($rows, $shared, $headers);
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $entries = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Data Barang" sheetId="1" r:id="rId1"/><sheet name="Contoh" sheetId="2" r:id="rId2"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"/><Relationship Id="rId2" Target="worksheets/sheet2.xml" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"/></Relationships>',
            'xl/worksheets/sheet1.xml' => $sheetXml ?? $worksheet,
            'xl/worksheets/sheet2.xml' => $this->xmlRows([$this->row(['sku' => 'EXAMPLE-NEVER-IMPORT'])])[0],
        ];
        if ($shared) {
            $entries['xl/sharedStrings.xml'] = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(static fn (string $value): string => '<si><t>'.htmlspecialchars($value, ENT_XML1).'</t></si>', $strings)).'</sst>';
        }
        foreach (array_replace($entries, $extraEntries) as $name => $content) {
            $archive->addFromString($name, $content);
        }
        unset($archive);

        return new UploadedFile($path, 'barang.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function upload(UploadedFile $file, array $data = [])
    {
        return $this->post('/api/v1/items/import', ['file' => $file, 'idempotency_key' => (string) Str::uuid(), ...$data], ['Accept' => 'application/json']);
    }

    public function test_guest_and_roles_outside_item_create_policy_cannot_import(): void
    {
        $file = $this->workbook([$this->row()]);
        $this->upload($file)->assertUnauthorized();
        $this->actor(['items.create'], 'general_manager');
        $this->upload($file)->assertForbidden();
        $this->actor([], 'staff_hr_ga');
        $this->upload($file)->assertForbidden();
    }

    public function test_staff_can_import_zero_stock_items_and_shared_strings_without_importing_examples(): void
    {
        $this->actor();
        $response = $this->upload($this->workbook([$this->row(), $this->row(['sku' => '', 'nama_barang' => 'Mouse Kantor', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs'])], shared: true))
            ->assertCreated()->assertJsonPath('data.created_count', 2)->assertJsonPath('data.replayed', false);
        $this->assertSame(2, Item::query()->count());
        $this->assertSame(0, DB::table('stock_movements')->count());
        $this->assertSame(0, DB::table('office_assets')->count());
        $this->assertDatabaseMissing('items', ['sku' => 'EXAMPLE-NEVER-IMPORT']);
        $automatic = Item::query()->findOrFail($response->json('data.item_ids.1'));
        $this->assertSame(sprintf('SKU-%06d', $automatic->id), $automatic->sku);
        $this->assertSame('0.000', $automatic->stock_quantity);
        $this->assertNull($automatic->specification);
    }

    private function extendedHeaders(): array
    {
        return array_combine(ReadItemWorkbook::HEADERS, ReadItemWorkbook::HEADERS)
            + ['specification' => 'Spesifikasi (Opsional)', 'holder_name' => 'PIC (Opsional)'];
    }

    public function test_import_specification_and_pic_assigns_only_new_asset_units_with_audit_and_retry_safety(): void
    {
        $this->actor(['items.create', 'inventory.adjust', 'assets.manage']);
        $file = $this->workbook([
            $this->row(['sku' => 'ASSET-PIC', 'nama_barang' => 'Mouse Budi', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs',
                'stok_awal' => '3', 'specification' => "Logitech M170\nWireless, hitam", 'holder_name' => ' Budi   Santoso ']),
            $this->row(['sku' => 'ASSET-AVAILABLE', 'nama_barang' => 'Mouse Cadangan', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs',
                'stok_awal' => '2', 'holder_name' => '   ']),
            $this->row(['sku' => 'CONSUMABLE-SPEC', 'nama_barang' => 'Kertas A4', 'stok_awal' => '2.500', 'specification' => '80 gsm, putih']),
        ], headers: $this->extendedHeaders());
        $data = ['company_id' => $this->company->id, 'idempotency_key' => (string) Str::uuid()];
        $this->preview($file, ['company_id' => $this->company->id])->assertOk()
            ->assertJsonPath('data.can_import', true)->assertJsonPath('data.rows.0.holder_name', 'Budi Santoso')
            ->assertJsonPath('data.rows.0.specification', "Logitech M170\nWireless, hitam")
            ->assertJsonPath('data.rows.0.assigned_asset_units', 3)->assertJsonPath('data.rows.1.holder_name', null)
            ->assertJsonPath('data.totals.asset_units', 5)->assertJsonPath('data.totals.assigned_asset_units', 3)
            ->assertJsonPath('data.totals.available_asset_units', 2);
        foreach (['items', 'inventory_balances', 'office_assets', 'asset_events', 'stock_movements', 'stock_adjustments', 'item_imports'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), 'Pratinjau tidak boleh mengubah '.$table);
        }
        $response = $this->upload($file, $data)->assertCreated()->assertJsonPath('data.created_count', 3);
        $assigned = Item::query()->where('sku', 'ASSET-PIC')->sole();
        $available = Item::query()->where('sku', 'ASSET-AVAILABLE')->sole();
        $this->assertSame("Logitech M170\nWireless, hitam", $assigned->specification);
        $this->assertSame('0.000', $assigned->stock_quantity);
        $this->assertSame('2.000', $available->stock_quantity);
        $this->assertSame('0.000', DB::table('inventory_balances')->where('item_id', $assigned->id)->where('company_id', $this->company->id)->value('quantity'));
        $this->assertSame(3, DB::table('office_assets')->where('item_id', $assigned->id)->where('company_id', $this->company->id)
            ->where('status', 'in_use')->where('holder_name', 'Budi Santoso')->count());
        $this->assertSame(2, DB::table('office_assets')->where('item_id', $available->id)->where('status', 'available')->whereNull('holder_name')->count());
        $this->assertSame(3, DB::table('asset_events')->where('action', 'assign')->count());
        $this->assertSame(5, DB::table('asset_events')->where('action', 'registered')->count());
        $this->assertSame(3, DB::table('stock_movements')->where('movement_type', 'asset_assign')->count());
        $this->assertSame('-3.000', (string) DB::table('stock_movements')->where('movement_type', 'asset_assign')->sum('quantity_change'));
        $this->assertSame('80 gsm, putih', Item::query()->where('sku', 'CONSUMABLE-SPEC')->sole()->specification);
        $snapshots = [];
        foreach (['items', 'inventory_balances', 'office_assets', 'asset_events', 'stock_movements', 'stock_adjustments', 'item_imports'] as $table) {
            $snapshots[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }
        $this->upload($file, $data)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.item_ids', $response->json('data.item_ids'));
        foreach ($snapshots as $table => $rows) {
            $this->assertEquals($rows, DB::table($table)->orderBy('id')->get()->toArray(), 'Retry tidak boleh mengubah '.$table);
        }
    }

    public function test_pic_import_requires_asset_permission_and_valid_positive_asset_stock(): void
    {
        $file = $this->workbook([$this->row(['jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '1', 'holder_name' => 'Budi'])], headers: $this->extendedHeaders());
        $this->actor(['items.create', 'inventory.adjust']);
        $this->preview($file, ['company_id' => $this->company->id])->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['holder_name']]]);
        $this->upload($file, ['company_id' => $this->company->id])->assertForbidden();
        $this->actor(['items.create', 'inventory.adjust', 'assets.manage']);
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['company_id']]]);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('company_id');
        foreach ([
            ['jenis_barang' => 'consumable', 'stok_awal' => '1'],
            ['jenis_barang' => 'office_asset', 'stok_awal' => '0'],
            ['jenis_barang' => 'office_asset', 'stok_awal' => '1', 'holder_name' => str_repeat('A', 201)],
        ] as $overrides) {
            $invalid = $this->workbook([$this->row(['satuan' => 'pcs', 'holder_name' => 'Budi', ...$overrides])], headers: $this->extendedHeaders());
            $this->preview($invalid, ['company_id' => $this->company->id])->assertOk()->assertJsonPath('data.can_import', false)
                ->assertJsonPath('data.rows.0.valid', false)->assertJsonStructure(['data' => ['errors' => ['rows.2.holder_name']]]);
            $this->upload($invalid, ['company_id' => $this->company->id])->assertUnprocessable()->assertJsonValidationErrors('rows.2.holder_name');
        }
        $this->assertSame(0, Item::query()->count());
        $this->assertSame(0, DB::table('office_assets')->count());
        $this->assertSame(0, DB::table('item_imports')->count());
    }

    public function test_optional_specification_accepts_unicode_and_rejects_excess_length_without_changing_existing_items(): void
    {
        $this->actor();
        $specification = str_repeat('🖱', 2000);
        $file = $this->workbook([$this->row(['specification' => $specification])], headers: $this->extendedHeaders());
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', true)->assertJsonPath('data.rows.0.specification', $specification);
        $this->upload($file)->assertCreated();
        $item = Item::query()->sole();
        $this->assertSame($specification, $item->specification);
        $invalid = $this->workbook([$this->row(['sku' => 'TOO-LONG', 'specification' => str_repeat('A', 2001)])], headers: $this->extendedHeaders());
        $this->preview($invalid)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['rows.2.specification']]]);
        $this->upload($invalid)->assertUnprocessable()->assertJsonValidationErrors('rows.2.specification');
        $existingSku = $this->workbook([$this->row(['specification' => 'Mengganti spesifikasi lama'])], headers: $this->extendedHeaders());
        $this->upload($existingSku)->assertUnprocessable()->assertJsonValidationErrors('rows.2.sku');
        $this->assertSame($specification, $item->fresh()->specification);
        $this->assertSame(1, Item::query()->count());
    }

    public function test_failure_after_pic_assignment_rolls_back_assignments_stock_and_import_together(): void
    {
        $this->actor(['items.create', 'inventory.adjust', 'assets.manage']);
        $lateCategory = Category::query()->create(['code' => 'PIC-LATE', 'name' => 'Kategori Berubah', 'is_active' => true]);
        $changed = false;
        DB::listen(static function (QueryExecuted $query) use (&$changed, $lateCategory): void {
            if (! $changed && str_starts_with($query->sql, 'insert into `asset_events`') && in_array('assign', $query->bindings, true)) {
                $changed = true;
                Category::query()->whereKey($lateCategory->id)->update(['is_active' => false]);
            }
        });
        $file = $this->workbook([
            $this->row(['sku' => 'ASSIGNED-BEFORE-FAILURE', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '2', 'holder_name' => 'Budi']),
            $this->row(['sku' => 'FAIL-AFTER-PIC', 'kode_kategori' => 'PIC-LATE']),
        ], headers: $this->extendedHeaders());
        $this->upload($file, ['company_id' => $this->company->id])->assertUnprocessable()->assertJsonValidationErrors('rows.3.kode_kategori');
        $this->assertTrue($changed);
        $this->assertTrue($lateCategory->fresh()->is_active);
        foreach (['items', 'inventory_balances', 'office_assets', 'asset_events', 'stock_movements', 'stock_adjustments', 'item_imports'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' harus rollback.');
        }
    }

    public function test_zero_and_blank_initial_stock_remain_visible_in_the_selected_pt_without_creating_stock(): void
    {
        $this->actor(['items.create', 'items.view', 'inventory.view']);
        $otherCompany = Company::query()->create(['name' => 'PT Lain', 'address' => 'Alamat pengujian']);
        $file = $this->workbook([
            $this->row(['sku' => 'ZERO-CONSUMABLE', 'stok_awal' => '0']),
            $this->row(['sku' => 'BLANK-CONSUMABLE', 'stok_awal' => '']),
            $this->row(['sku' => 'ZERO-ASSET', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '0']),
            $this->row(['sku' => 'BLANK-ASSET', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '']),
        ]);
        $data = ['company_id' => $this->company->id, 'idempotency_key' => (string) Str::uuid()];
        $response = $this->upload($file, $data)->assertCreated()->assertJsonPath('data.created_count', 4);
        $ids = $response->json('data.item_ids');

        $selected = $this->getJson('/api/v1/items?company_id='.$this->company->id)
            ->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('meta.pagination.total', 4);
        $this->assertEqualsCanonicalizing($ids, array_column($selected->json('data'), 'id'));
        foreach ($selected->json('data') as $item) {
            $this->assertSame('0.000', $item['stock_quantity']);
            $this->assertSame('0.000', $item['total_stock_quantity']);
            $this->assertTrue($item['is_low_stock']);
            $this->assertContains([
                'company_id' => $this->company->id, 'company_name' => $this->company->name, 'quantity' => '0.000',
            ], $item['company_balances']);
        }
        $this->getJson('/api/v1/items?company_id='.$otherCompany->id)
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.pagination.total', 0);
        $this->getJson('/api/v1/items?company_id='.$this->company->id.'&low_stock=1')
            ->assertOk()->assertJsonCount(4, 'data');
        foreach (['consumable', 'office_asset'] as $type) {
            $this->getJson('/api/v1/items?company_id='.$this->company->id.'&item_type='.$type)
                ->assertOk()->assertJsonCount(2, 'data');
        }
        $this->getJson('/api/v1/inventory/overview?company_id='.$this->company->id.'&summary_only=1')
            ->assertOk()->assertJsonPath('data.counts.low', 4)->assertJsonPath('data.counts.available', 0)
            ->assertJsonPath('data.totals.available', '0.000')->assertJsonPath('data.totals.assets_available', 0);
        $this->assertSame(4, DB::table('inventory_balances')->where('company_id', $this->company->id)->count());
        $this->assertSame('0.000', (string) DB::table('items')->sum('stock_quantity'));
        foreach (['stock_adjustments', 'stock_movements', 'office_assets'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' tidak boleh dibuat untuk stok awal nol.');
        }

        $balances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $this->upload($file, $data)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.item_ids', $ids);
        $this->assertSame(4, Item::query()->count());
        $this->assertEquals($balances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        $this->assertDatabaseHas('item_imports', [
            'id' => $response->json('data.import_id'), 'company_id' => $this->company->id, 'created_count' => 4,
        ]);
    }

    public function test_late_import_failure_rolls_back_zero_stock_pt_links_and_positive_stock_together(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $lateCategory = Category::query()->create(['code' => 'IMP-LATE-ZERO', 'name' => 'Kategori Berubah', 'is_active' => true]);
        $changed = false;
        DB::listen(static function (QueryExecuted $query) use (&$changed, $lateCategory): void {
            if (! $changed && str_starts_with($query->sql, 'insert into `stock_adjustments`')) {
                $changed = true;
                Category::query()->whereKey($lateCategory->id)->update(['is_active' => false]);
            }
        });
        $this->upload($this->workbook([
            $this->row(['sku' => 'ZERO-BEFORE-FAILURE', 'stok_awal' => '0']),
            $this->row(['sku' => 'STOCK-BEFORE-FAILURE', 'stok_awal' => '1']),
            $this->row(['sku' => 'LATE-FAILURE', 'kode_kategori' => 'IMP-LATE-ZERO', 'stok_awal' => '1']),
        ]), ['company_id' => $this->company->id])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.4.kode_kategori');

        $this->assertTrue($changed);
        $this->assertTrue($lateCategory->fresh()->is_active);
        foreach (['items', 'inventory_balances', 'stock_adjustments', 'stock_movements', 'office_assets', 'item_imports'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' harus rollback.');
        }
    }

    public function test_existing_import_pt_membership_is_restored_without_reimporting_or_changing_stock(): void
    {
        $this->actor(['items.create', 'items.view', 'inventory.adjust']);
        $file = $this->workbook([
            $this->row(['sku' => 'OLD-ZERO-STOCK', 'stok_awal' => '0']),
            $this->row(['sku' => 'OLD-POSITIVE-STOCK', 'stok_awal' => '5.250']),
        ]);
        $data = ['company_id' => $this->company->id, 'idempotency_key' => (string) Str::uuid()];
        $response = $this->upload($file, $data)->assertCreated();
        [$zeroItemId, $positiveItemId] = $response->json('data.item_ids');

        DB::table('inventory_balances')->where('item_id', $zeroItemId)
            ->where('company_id', $this->company->id)->delete();
        $this->getJson('/api/v1/items?company_id='.$this->company->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $positiveItemId);
        $existingBalances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $snapshots = [];
        foreach (['items', 'stock_movements', 'stock_adjustments', 'office_assets', 'item_imports'] as $table) {
            $snapshots[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }

        $migration = require database_path('migrations/2026_12_03_120001_restore_imported_item_company_locations.php');
        $migration->up();
        $restoredBalances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $migration->up();
        $this->assertEquals($restoredBalances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        foreach ($existingBalances as $balance) {
            $this->assertEquals($balance, DB::table('inventory_balances')->where('id', $balance->id)->first());
        }
        $this->assertDatabaseHas('inventory_balances', [
            'item_id' => $zeroItemId, 'company_id' => $this->company->id, 'quantity' => '0.000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'item_id' => $positiveItemId, 'company_id' => $this->company->id, 'quantity' => '5.250',
        ]);
        $selected = $this->getJson('/api/v1/items?company_id='.$this->company->id)
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing([$zeroItemId, $positiveItemId], array_column($selected->json('data'), 'id'));
        $this->upload($file, $data)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.item_ids', [$zeroItemId, $positiveItemId]);
        $this->assertEquals($restoredBalances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        foreach ($snapshots as $table => $rows) {
            $this->assertEquals($rows, DB::table($table)->orderBy('id')->get()->toArray(), $table.' harus tetap sama.');
        }
    }

    public function test_actual_downloadable_template_is_empty_and_its_filled_data_sheet_imports_only_that_sheet(): void
    {
        $template = base_path('../frontend/public/templates/template-import-stok-barang.xlsx');
        try {
            app(ReadItemWorkbook::class)->read($template);
            $this->fail('Template harus kosong dan tidak mengimpor sheet Contoh.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('minimal satu baris', implode(' ', $exception->errors()['file'] ?? []));
        }
        $path = sys_get_temp_dir().'/item-import-template-test-'.Str::uuid().'.xlsx';
        $this->temporaryFiles[] = $path;
        copy($template, $path);
        $archive = new PharData($path);
        $document = new DOMDocument;
        $document->loadXML($archive['xl/worksheets/sheet1.xml']->getContent(), LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $row = $xpath->query('//*[local-name()="row" and @r="2"]')->item(0);
        $this->assertNotNull($row);
        while ($row->firstChild !== null) {
            $row->removeChild($row->firstChild);
        }
        $values = $this->row(['sku' => 'REAL-TEMPLATE-1']);
        foreach (ReadItemWorkbook::HEADERS as $index => $header) {
            $cell = $document->createElementNS($document->documentElement->namespaceURI, 'c');
            $cell->setAttribute('r', chr(65 + $index).'2');
            $cell->setAttribute('t', 'inlineStr');
            $inline = $document->createElementNS($document->documentElement->namespaceURI, 'is');
            $text = $document->createElementNS($document->documentElement->namespaceURI, 't');
            $text->appendChild($document->createTextNode($values[$header]));
            $inline->appendChild($text);
            $cell->appendChild($inline);
            $row->appendChild($cell);
        }
        $archive['xl/worksheets/sheet1.xml'] = $document->saveXML();
        unset($archive);
        $this->actor();
        $this->upload(new UploadedFile($path, 'template-filled.xlsx', null, null, true))->assertCreated()
            ->assertJsonPath('data.created_count', 1);
        $this->assertSame(1, Item::query()->count());
        $this->assertDatabaseHas('items', ['sku' => 'REAL-TEMPLATE-1']);
    }

    public function test_positive_stock_requires_adjust_permission_and_a_destination_pt(): void
    {
        $file = $this->workbook([$this->row(['stok_awal' => '2'])]);
        $this->actor();
        $this->upload($file, ['company_id' => $this->company->id])->assertForbidden();
        $this->actor(['items.create', 'inventory.adjust']);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $this->assertSame(0, Item::query()->count());
        $this->assertSame(0, DB::table('item_imports')->count());
    }

    public function test_positive_stock_is_audited_per_pt_and_creates_one_identity_per_asset_unit(): void
    {
        $actor = $this->actor(['items.create', 'inventory.adjust']);
        $file = $this->workbook([$this->row(['stok_awal' => '2.500']), $this->row(['sku' => 'IMP-ASSET', 'nama_barang' => 'Mouse', 'satuan' => 'pcs', 'jenis_barang' => 'office_asset', 'stok_awal' => '3'])]);
        $this->upload($file, ['company_id' => $this->company->id])->assertCreated()->assertJsonPath('data.created_count', 2);
        $this->assertSame(2, DB::table('stock_adjustments')->where('adjusted_by', $actor->id)->count());
        $this->assertSame(2, DB::table('stock_movements')->where('company_id', $this->company->id)->where('movement_type', 'adjustment')->count());
        $this->assertSame(3, DB::table('office_assets')->where('company_id', $this->company->id)->where('status', 'available')->count());
        $this->assertSame('5.500', (string) DB::table('inventory_balances')->where('company_id', $this->company->id)->sum('quantity'));
        $this->assertDatabaseHas('items', ['sku' => 'IMP-001', 'reference_price' => '15000.50', 'minimum_stock' => '2.000', 'maximum_stock' => '20.000']);
    }

    public function test_same_file_key_and_pt_replay_without_creating_items_movements_or_assets_twice(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $file = $this->workbook([$this->row(['jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '2'])]);
        $data = ['company_id' => $this->company->id, 'idempotency_key' => (string) Str::uuid()];
        $first = $this->upload($file, $data)->assertCreated();
        $this->upload($file, $data)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.import_id', $first->json('data.import_id'));
        $this->assertSame(1, Item::query()->count());
        $this->assertSame(1, DB::table('item_imports')->count());
        $this->assertSame(1, DB::table('stock_movements')->count());
        $this->assertSame(2, DB::table('office_assets')->count());
    }

    public function test_reusing_import_key_with_changed_file_or_user_is_rejected(): void
    {
        $this->actor();
        $data = ['idempotency_key' => (string) Str::uuid()];
        $file = $this->workbook([$this->row()]);
        $this->upload($file, $data)->assertCreated();
        $this->upload($this->workbook([$this->row(['nama_barang' => 'Isi diubah'])]), $data)->assertStatus(409);
        $this->actor();
        $this->upload($file, $data)->assertStatus(409);
        $this->assertSame(1, Item::query()->count());
    }

    public function test_existing_sku_and_case_insensitive_duplicates_have_excel_row_errors(): void
    {
        $this->actor();
        $this->upload($this->workbook([$this->row(), $this->row(['sku' => 'imp-001'])]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.3.sku');
        $this->assertSame(0, Item::query()->count());
        $this->upload($this->workbook([$this->row()]))->assertCreated();
        $this->upload($this->workbook([$this->row(['nama_barang' => 'Nama berbeda dengan kode yang sama'])]))->assertUnprocessable()->assertJsonValidationErrors('rows.2.sku');
        $this->assertSame(1, Item::query()->count());
    }

    public function test_invalid_row_reports_actual_excel_row_and_does_not_partially_import(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $this->upload($this->workbook([$this->row(['stok_awal' => '1']), $this->row(['sku' => 'IMP-002', 'kode_kategori' => 'TIDAK-ADA', 'satuan' => 'tidak-valid'])]), ['company_id' => $this->company->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.3.kode_kategori', 'rows.3.satuan']);
        $this->assertSame(0, Item::query()->count());
        $this->assertSame(0, DB::table('stock_movements')->count());
        $this->assertSame(0, DB::table('item_imports')->count());
    }

    public function test_failure_after_first_row_stock_adjustment_rolls_back_items_stock_audit_and_import_record(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $secondCategory = Category::query()->create(['code' => 'IMP-LATE', 'name' => 'Kategori Berubah', 'is_active' => true]);
        $changed = false;
        DB::listen(static function (QueryExecuted $query) use (&$changed, $secondCategory): void {
            if (! $changed && str_starts_with($query->sql, 'insert into `stock_adjustments`')) {
                $changed = true;
                Category::query()->whereKey($secondCategory->id)->update(['is_active' => false]);
            }
        });
        $this->upload($this->workbook([$this->row(['stok_awal' => '1']), $this->row(['sku' => 'IMP-002', 'kode_kategori' => 'IMP-LATE', 'stok_awal' => '1'])]), ['company_id' => $this->company->id])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.3.kode_kategori');
        $this->assertTrue($changed);
        $this->assertTrue($secondCategory->fresh()->is_active);
        foreach (['items', 'inventory_balances', 'stock_adjustments', 'stock_movements', 'item_imports'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' harus rollback.');
        }
    }

    public function test_asset_fractional_quantities_and_excess_asset_unit_total_are_rejected(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $row = $this->row(['jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '1.500']);
        $this->upload($this->workbook([$row]), ['company_id' => $this->company->id])->assertUnprocessable()->assertJsonValidationErrors('rows.2.stok_awal');
        $this->upload($this->workbook([array_replace($row, ['stok_awal' => '1001'])]), ['company_id' => $this->company->id])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Item::query()->count());
        $this->assertSame(0, DB::table('office_assets')->count());
    }

    public function test_formulas_dtd_entities_and_zip_path_traversal_are_rejected(): void
    {
        $this->actor();
        $this->upload($this->workbook([$this->row(['harga' => ['formula' => '1+1']])]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.2.file');
        $xml = '<!DOCTYPE worksheet [<!ENTITY secret SYSTEM "file:///never-read-this-file">]><worksheet><sheetData/></worksheet>';
        $this->upload($this->workbook([], sheetXml: $xml))->assertUnprocessable()->assertJsonValidationErrors('file');
        $traversal = $this->workbook([$this->row()], ['zz/evil.xml' => '<evil/>']);
        file_put_contents($traversal->getPathname(), str_replace('zz/evil.xml', '../evil.xml', file_get_contents($traversal->getPathname())));
        $this->upload($traversal)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Item::query()->count());
    }

    public function test_more_than_500_rows_empty_data_and_oversized_zip_entries_are_rejected(): void
    {
        $this->actor();
        $rows = [];
        for ($number = 0; $number < 501; $number++) {
            $rows[] = $this->row(['sku' => 'BULK-'.$number]);
        }
        $this->upload($this->workbook($rows))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($this->workbook([]))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($this->workbook([$this->row()], ['oversized.xml' => str_repeat('x', 2 * 1024 * 1024 + 1)]))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Item::query()->count());
    }

    public function test_upload_requires_xlsx_extension_uuid_and_valid_existing_company(): void
    {
        $this->actor();
        $this->upload(UploadedFile::fake()->createWithContent('barang.csv', 'sku,nama_barang'))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $file = $this->workbook([$this->row()]);
        $this->upload($file, ['idempotency_key' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->upload($file, ['company_id' => 999999999])->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $this->company->delete();
        $this->upload($file, ['company_id' => $this->company->id])->assertUnprocessable()->assertJsonValidationErrors('company_id');
    }

    private function friendlyHeaders(): array
    {
        return ['sku' => 'Kode Barang (Opsional)', 'nama_barang' => 'Nama Barang', 'kategori' => 'Kategori',
            'satuan' => 'Satuan', 'jenis_barang' => 'Jenis Barang', 'stok_awal' => 'Stok Awal',
            'harga' => 'Harga (Rp)', 'stok_minimum' => 'Stok Minimum', 'stok_maksimum' => 'Stok Maksimum'];
    }

    private function preview(UploadedFile $file, array $data = [])
    {
        return $this->post('/api/v1/items/import/preview', ['file' => $file, ...$data], ['Accept' => 'application/json']);
    }

    public function test_friendly_headers_names_and_types_preview_without_writes_then_import_with_exact_same_mapping(): void
    {
        $this->actor(['items.create', 'inventory.adjust']);
        $file = $this->workbook([$this->row(['sku' => '', 'nama_barang' => 'Mouse Baru', 'kategori' => '  KATEGORI   IMPOR ',
            'satuan' => 'pcs', 'jenis_barang' => 'Aset Kantor', 'stok_awal' => '2'])], headers: $this->friendlyHeaders());
        $this->preview($file, ['company_id' => $this->company->id])->assertOk()
            ->assertJsonPath('data.can_import', true)->assertJsonPath('data.totals.rows', 1)
            ->assertJsonPath('data.totals.asset_units', 2)->assertJsonPath('data.rows.0.category_code', 'IMP')
            ->assertJsonPath('data.rows.0.category_name', $this->category->name)
            ->assertJsonPath('data.rows.0.item_type', 'office_asset')->assertJsonPath('data.rows.0.item_type_label', 'Aset Kantor')
            ->assertJsonPath('data.rows.0.automatic_sku', true)->assertJsonPath('data.columns.2.source', 'Kategori');
        foreach (['items', 'inventory_balances', 'stock_movements', 'stock_adjustments', 'office_assets', 'item_imports'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), 'Pratinjau tidak boleh mengubah '.$table);
        }
        $this->upload($file, ['company_id' => $this->company->id])->assertCreated()->assertJsonPath('data.created_count', 1);
        $item = Item::query()->sole();
        $this->assertSame($this->category->id, $item->category_id);
        $this->assertSame('office_asset', $item->item_type);
        $this->assertSame(2, DB::table('office_assets')->where('item_id', $item->id)->count());
    }

    public function test_preview_reports_ambiguous_names_and_accepts_explicit_code_or_dropdown_disambiguation(): void
    {
        $this->actor();
        Category::query()->create(['code' => 'IMP-OTHER', 'name' => ' Kategori   Impor ', 'is_active' => true]);
        $file = $this->workbook([$this->row(['kategori' => 'kategori impor'])], headers: $this->friendlyHeaders());
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.0.valid', false)->assertJsonPath('data.totals.invalid_rows', 1)
            ->assertJsonStructure(['data' => ['errors' => ['rows.2.kategori']]]);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('rows.2.kategori');
        $labelled = $this->workbook([$this->row(['kategori' => 'Kategori Impor [IMP]'])], headers: $this->friendlyHeaders());
        $this->preview($labelled)->assertOk()->assertJsonPath('data.can_import', true)->assertJsonPath('data.rows.0.category_code', 'IMP');
        $legacyCode = $this->workbook([$this->row()]);
        $this->preview($legacyCode)->assertOk()->assertJsonPath('data.can_import', true)->assertJsonPath('data.rows.0.category_code', 'IMP');
    }

    public function test_preview_collects_row_errors_and_distinguishes_duplicate_names_from_blocking_skus(): void
    {
        $this->actor();
        Item::query()->create(['category_id' => $this->category->id, 'sku' => 'KNOWN', 'name' => 'Kertas Impor', 'unit' => 'rim', 'is_active' => true]);
        $file = $this->workbook([$this->row(), $this->row(['sku' => 'KNOWN', 'nama_barang' => 'Baris Salah', 'satuan' => 'invalid'])]);
        $response = $this->preview($file)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.0.valid', true)->assertJsonPath('data.rows.1.valid', false)
            ->assertJsonStructure(['data' => ['warnings' => ['rows.2.nama_barang'], 'errors' => ['rows.3.sku', 'rows.3.satuan']]]);
        $this->assertContains('sku_existing', array_column($response->json('data.duplicates'), 'kind'));
        $this->assertContains('name', array_column($response->json('data.duplicates'), 'kind'));
        $nameOnly = $this->workbook([$this->row(['sku' => 'NEW-CODE'])]);
        $this->preview($nameOnly)->assertOk()->assertJsonPath('data.can_import', true)
            ->assertJsonStructure(['data' => ['warnings' => ['rows.2.nama_barang']]]);
        $this->upload($nameOnly)->assertCreated();
        $this->assertSame(2, Item::query()->where('name', 'Kertas Impor')->count());
    }

    public function test_final_import_revalidates_master_state_and_sku_after_successful_preview(): void
    {
        $this->actor();
        $file = $this->workbook([$this->row()]);
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', true);
        $this->category->update(['is_active' => false]);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('rows.2.kode_kategori');
        $this->category->update(['is_active' => true]);
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', true);
        Item::query()->create(['category_id' => $this->category->id, 'sku' => 'IMP-001', 'name' => 'Barang Disimpan Pengguna Lain', 'unit' => 'rim', 'is_active' => true]);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('rows.2.sku');
        $this->assertSame(1, Item::query()->count());
        $this->assertSame(0, DB::table('item_imports')->count());
    }

    public function test_same_file_new_dialog_or_other_actor_cannot_duplicate_stock_but_original_uuid_can_replay(): void
    {
        $firstActor = $this->actor(['items.create', 'inventory.adjust']);
        $file = $this->workbook([$this->row(['sku' => '', 'jenis_barang' => 'office_asset', 'satuan' => 'pcs', 'stok_awal' => '2'])]);
        $original = ['company_id' => $this->company->id, 'idempotency_key' => (string) Str::uuid()];
        $first = $this->upload($file, $original)->assertCreated();
        $this->upload($file, ['company_id' => $this->company->id])->assertStatus(409)->assertJsonMissingPath('data.import_id');
        $this->actor(['items.create', 'inventory.adjust']);
        $this->preview($file, ['company_id' => $this->company->id])->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['file']]]);
        $response = $this->upload($file, ['company_id' => $this->company->id])->assertStatus(409);
        $this->assertStringNotContainsString($firstActor->email, $response->getContent());
        Sanctum::actingAs($firstActor, ['*']);
        $this->upload($file, $original)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.import_id', $first->json('data.import_id'));
        $this->assertSame(1, Item::query()->count());
        $this->assertSame(1, DB::table('stock_movements')->count());
        $this->assertSame(2, DB::table('office_assets')->count());
    }

    public function test_legacy_import_without_source_fingerprint_still_blocks_same_actor_file_reimport(): void
    {
        $this->actor();
        $file = $this->workbook([$this->row(['sku' => ''])]);
        $this->upload($file)->assertCreated();
        DB::table('item_imports')->update(['source_fingerprint' => null]);
        $this->upload($file)->assertStatus(409);
        $this->assertSame(1, Item::query()->count());
    }

    public function test_dynamic_template_contains_only_active_categories_and_friendly_dropdowns(): void
    {
        $this->actor();
        $inactive = Category::query()->create(['code' => 'OFF', 'name' => 'Kategori Tidak Aktif', 'is_active' => false]);
        $response = $this->get('/api/v1/items/import/template', ['Accept' => 'application/json'])->assertOk()
            ->assertDownload('template-import-stok-barang.xlsx');
        $path = $response->baseResponse->getFile()->getPathname();
        $this->temporaryFiles[] = $path;
        $archive = new PharData($path);
        $reference = $archive['xl/worksheets/sheet2.xml']->getContent();
        $data = $archive['xl/worksheets/sheet1.xml']->getContent();
        $this->assertStringContainsString($this->category->name, $reference);
        $this->assertStringNotContainsString($inactive->name, $reference);
        $this->assertStringContainsString('KategoriAktif', $data);
        $this->assertStringContainsString('Habis Pakai,Aset Kantor', $data);
        $this->assertStringContainsString('Kode Barang (Opsional)', $data);
        $this->assertStringContainsString('Spesifikasi (Opsional)', $data);
        $this->assertStringContainsString('PIC (Opsional)', $data);
        $this->assertStringContainsString('A1:K501', $data);
        $this->assertStringContainsString('C2:C501', $data);
        $this->assertStringContainsString("'Kategori'!\$C\$2:\$C\$2", $archive['xl/workbook.xml']->getContent());
        unset($archive);
        try {
            app(ReadItemWorkbook::class)->read($path);
            $this->fail('Template unduhan tidak boleh berisi data untuk diimpor.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('minimal satu baris', implode(' ', $exception->errors()['file'] ?? []));
        }
        $this->category->update(['is_active' => false]);
        $this->getJson('/api/v1/items/import/template')->assertUnprocessable()->assertJsonValidationErrors('kategori');
    }

    public function test_preview_and_template_use_item_create_policy_and_preview_requires_no_retry_key(): void
    {
        $file = $this->workbook([$this->row()]);
        $this->preview($file)->assertUnauthorized();
        $this->getJson('/api/v1/items/import/template')->assertUnauthorized();
        $this->actor(['items.create'], 'general_manager');
        $this->preview($file)->assertForbidden();
        $this->getJson('/api/v1/items/import/template')->assertForbidden();
        $this->actor();
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', true);
        $stockFile = $this->workbook([$this->row(['stok_awal' => '1'])]);
        $this->preview($stockFile)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['stok_awal', 'company_id']]]);
        $this->assertSame(0, DB::table('item_imports')->count());
    }

    public function test_optional_columns_can_be_left_out_and_unknown_or_duplicate_alias_headers_are_not_ignored(): void
    {
        $this->actor();
        $headers = ['nama_barang' => 'Nama Barang', 'kategori' => 'Nama Kategori', 'satuan' => 'Satuan'];
        $file = $this->workbook([$this->row(['kategori' => $this->category->name])], headers: $headers);
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', true)
            ->assertJsonPath('data.rows.0.automatic_sku', true)->assertJsonPath('data.rows.0.stock_initial', '0.000')
            ->assertJsonPath('data.rows.0.item_type', 'consumable');
        $this->upload($file)->assertCreated();
        $unknown = $headers + ['not_supported' => 'Kolom Tidak Dikenal'];
        $this->preview($this->workbook([$this->row(['kategori' => $this->category->name])], headers: $unknown))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $duplicate = $headers + ['sku' => 'Kode Barang', 'duplicate_sku' => 'sku'];
        $this->preview($this->workbook([$this->row(['kategori' => $this->category->name])], headers: $duplicate))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_preview_rejects_category_name_code_disagreement_and_never_chooses_an_ambiguous_match(): void
    {
        $this->actor();
        Category::query()->create(['code' => 'OTHER', 'name' => 'Kategori Lain', 'is_active' => true]);
        $headers = $this->friendlyHeaders() + ['kode_kategori' => 'Kode Kategori'];
        $file = $this->workbook([$this->row(['kategori' => 'Kategori Lain', 'kode_kategori' => 'IMP'])], headers: $headers);
        $this->preview($file)->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonStructure(['data' => ['errors' => ['rows.2.kode_kategori']]]);
        $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('rows.2.kode_kategori');
        $this->assertSame(0, Item::query()->count());
    }
}
