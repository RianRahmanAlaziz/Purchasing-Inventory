<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Receiving\Actions\ConfirmGoodsReceipt;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Committed, isolated fixtures for independent MySQL sessions.
 * No DatabaseTransactions: child processes must see the fixture.
 */
final class MaintenanceAssetRegistrationConcurrencyTest extends TestCase
{
    private array $fixture = [];

    private array $rolesBefore = [];

    private array $permissionsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());

        $permissions = [
            'maintenance.assets.register-from-receipt',
            'maintenance.assets.manage-all-companies',
        ];
        // The production seeder intentionally skips partially initialized RBAC.
        // Remember the exact pre-test state; no committed fixture role may leak.
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();

        $this->fixture = DB::transaction(function () use ($permissions): array {
            $suffix = Str::upper(Str::random(12));
            $createdPermissionIds = [];
            foreach ($permissions as $name) {
                $permission = Permission::query()->firstOrCreate([
                    'name' => $name, 'guard_name' => 'web',
                ]);
                if ($permission->wasRecentlyCreated) {
                    $createdPermissionIds[] = (int) $permission->id;
                }
            }
            $role = Role::query()->firstOrCreate(['name' => 'hr', 'guard_name' => 'web']);
            $createdRoleId = $role->wasRecentlyCreated ? (int) $role->id : null;

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $actor = User::factory()->create(['is_active' => true]);
            $actor->assignRole($role);
        $this->maintenanceAllCompaniesFixture($actor);
            // Direct permissions: never alter grants of the shared HR role.
            $actor->givePermissionTo($permissions);

            $company = Company::query()->create(['name' => 'PT Concurrent MGA '.$suffix]);
            DB::table('maintenance_asset_sequences')->insert([
                'company_id' => $company->id,
                'prefix' => 'C'.substr($suffix, 0, 9),
                'last_sequence' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $category = Category::query()->create([
                'code' => 'CC-'.$suffix, 'name' => 'Concurrent MGA '.$suffix, 'is_active' => true,
            ]);
            $item = Item::query()->create([
                'category_id' => $category->id, 'sku' => 'CC-'.$suffix,
                'name' => 'Concurrent MGA asset', 'unit' => 'pcs',
                'item_type' => 'office_asset', 'minimum_stock' => '0.000', 'is_active' => true,
            ]);
            $item->is_asset_trackable = true;
            $item->save();

            $supplierCode = 'SUP-'.$suffix;
            $supplierId = DB::table('suppliers')->insertGetId([
                'code' => $supplierCode, 'name' => 'Concurrent MGA '.$suffix,
                'normalized_name' => strtolower($supplierCode), 'is_active' => true,
            ]);
            $poId = DB::table('purchase_orders')->insertGetId([
                'po_number' => 'PO-CC-'.$suffix, 'company_id' => $company->id,
                'supplier_id' => $supplierId, 'created_by' => $actor->id,
                'supplier_name_snapshot' => 'Concurrent MGA '.$suffix,
                'supplier_code_snapshot' => $supplierCode,
                'order_date' => today()->toDateString(), 'status' => 'sent',
            ]);
            $orderId = DB::table('orders')->insertGetId([
                'purchase_order_id' => $poId, 'status' => 'pending',
            ]);
            $poItemId = DB::table('purchase_order_items')->insertGetId([
                'purchase_order_id' => $poId, 'item_id' => $item->id,
                'item_sku_snapshot' => $item->sku, 'item_name_snapshot' => $item->name,
                'unit_snapshot' => 'pcs', 'quantity' => '3.000',
                'unit_price' => '100000.00', 'line_subtotal' => '300000.00',
            ]);
            $grnId = DB::table('goods_receipts')->insertGetId([
                'grn_number' => 'GRN-CC-'.$suffix, 'purchase_order_id' => $poId,
                'company_id' => $company->id, 'created_by' => $actor->id,
                'received_date' => today()->toDateString(), 'status' => 'pending',
            ]);
            $lineId = DB::table('goods_receipt_items')->insertGetId([
                'goods_receipt_id' => $grnId, 'purchase_order_item_id' => $poItemId,
                'qty_received' => '3.000', 'qty_damaged' => '0.000',
            ]);

            app(ConfirmGoodsReceipt::class)->execute(
                GoodsReceipt::query()->findOrFail($grnId), (int) $actor->id
            );

            return [
                'actor' => (int) $actor->id, 'company' => (int) $company->id,
                'created_role_id' => $createdRoleId,
                'created_permission_ids' => $createdPermissionIds,
                'category' => (int) $category->id, 'item' => (int) $item->id,
                'supplier' => (int) $supplierId, 'po' => (int) $poId,
                'order' => (int) $orderId, 'po_item' => (int) $poItemId,
                'grn' => (int) $grnId, 'line' => (int) $lineId,
                'office_ids' => DB::table('office_assets')->where('item_id', $item->id)
                    ->orderBy('source_unit')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ];
        });

        $this->assertCount(3, $this->fixture['office_ids']);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixture !== []) {
                $f = $this->fixture;
                // Only delete IDs created by this test, with all FK checks enabled.
                DB::transaction(function () use ($f): void {
                    DB::table('maintenance_assets')->where('source_goods_receipt_item_id', $f['line'])->delete();
                    DB::table('maintenance_asset_registrations')->where('goods_receipt_item_id', $f['line'])->delete();
                    DB::table('maintenance_asset_sequences')->where('company_id', $f['company'])->delete();
                    DB::table('asset_events')->whereIn('office_asset_id', $f['office_ids'])->delete();
                    DB::table('office_assets')->whereIn('id', $f['office_ids'])->delete();
                    DB::table('stock_movements')->where('item_id', $f['item'])->delete();
                    DB::table('inventory_balances')->where('item_id', $f['item'])->delete();
                    DB::table('goods_receipt_items')->where('id', $f['line'])->delete();
                    DB::table('goods_receipts')->where('id', $f['grn'])->delete();
                    DB::table('orders')->where('id', $f['order'])->delete();
                    DB::table('purchase_order_events')->where('purchase_order_id', $f['po'])->delete();
                    DB::table('purchase_order_items')->where('id', $f['po_item'])->delete();
                    DB::table('purchase_orders')->where('id', $f['po'])->delete();
                    DB::table('items')->where('id', $f['item'])->delete();
                    DB::table('categories')->where('id', $f['category'])->delete();
                    DB::table('suppliers')->where('id', $f['supplier'])->delete();
                    $actor = User::query()->findOrFail($f['actor']);
                    $actor->syncRoles([]);
                    $actor->syncPermissions([]);
                    $this->forgetMaintenanceScopeFixture((int) $f['actor']);
                    DB::table('users')->where('id', $f['actor'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();

                    // Preserve pre-existing RBAC records. Remove only records
                    // created by this fixture, after removing the fixture actor.
                    if ($f['created_role_id'] !== null) {
                        Role::query()->findOrFail($f['created_role_id'])->delete();
                    }
                    foreach ($f['created_permission_ids'] as $permissionId) {
                        Permission::query()->findOrFail($permissionId)->delete();
                    }
                });

                $this->assertSame($this->rolesBefore, Role::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame($this->permissionsBefore, Permission::query()->orderBy('id')->pluck('id')->all());
            }
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function payload(array $indexes): array
    {
        return [
            'goods_receipt_item_id' => $this->fixture['line'],
            'idempotency_key' => (string) Str::uuid(),
            'units' => array_map(fn (int $index): array => [
                'office_asset_id' => $this->fixture['office_ids'][$index],
                'asset_name' => 'Asset '.($index + 1),
                'asset_type' => 'office_equipment',
            ], $indexes),
        ];
    }

    private function registerTogether(array $payloads): array
    {
        $connection = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => $connection['password'],
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
        ];

        // Both workers announce readiness after bootstrapping and wait for a
        // shared start signal. The parent never holds an open fixture transaction.
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/register_maintenance_asset.php'),
                    (string) $this->fixture['actor'],
                    $barrier, (string) $index,
                ], base_path(), $environment, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 35);
                $processes[] = $process;
                $process->start();
            }

            $deadline = microtime(true) + 20;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Registration worker exited early: '.$process->getErrorOutput());
                    }
                    $ready = $ready && is_file($barrier.'.ready.'.$index);
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);

            $this->assertTrue($ready, 'Registration workers did not reach the barrier.');
            $this->assertNotFalse(file_put_contents($barrier.'.go', 'go'));

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $index => $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                if (is_file($barrier.'.ready.'.$index)) {
                    unlink($barrier.'.ready.'.$index);
                }
            }
            if (is_file($barrier.'.go')) {
                unlink($barrier.'.go');
            }
        }
    }

    private function assertIntegrity(int $profiles, int $batches): void
    {
        $f = $this->fixture;
        $assets = DB::table('maintenance_assets')->where('source_goods_receipt_item_id', $f['line']);
        $this->assertSame($profiles, (clone $assets)->count());
        $this->assertSame($profiles, (clone $assets)->distinct()->count('office_asset_id'));
        $this->assertSame($profiles, (clone $assets)->distinct()->count('sequence_number'));
        $this->assertSame($batches, DB::table('maintenance_asset_registrations')->where('goods_receipt_item_id', $f['line'])->count());
        $this->assertSame($profiles, (int) DB::table('maintenance_asset_sequences')->where('company_id', $f['company'])->value('last_sequence'));
        foreach ((clone $assets)->get() as $asset) {
            $office = DB::table('office_assets')->where('id', $asset->office_asset_id)->sole();
            $this->assertSame($office->asset_code, $asset->asset_code);
            $this->assertSame((int) $office->source_unit, (int) $asset->receipt_unit_ordinal);
        }
        $this->assertSame(3, DB::table('office_assets')->where('item_id', $f['item'])->count());
        $this->assertSame(3, DB::table('asset_events')->whereIn('office_asset_id', $f['office_ids'])->count());
        $this->assertSame(1, DB::table('stock_movements')->where('item_id', $f['item'])->count());
        $this->assertSame('3.000', Item::query()->findOrFail($f['item'])->stock_quantity);
        $this->assertSame('3.000', (string) DB::table('inventory_balances')->where('item_id', $f['item'])->sum('quantity'));
    }

    public function test_parallel_same_key_replays_one_registration(): void
    {
        $payload = $this->payload([0, 1]);
        $results = $this->registerTogether([$payload, $payload]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 201], $statuses);
        $this->assertSame($results[0]['registration_id'], $results[1]['registration_id']);
        $this->assertSame($results[0]['asset_ids'], $results[1]['asset_ids']);
        $this->assertIntegrity(2, 1);
    }

    public function test_parallel_competing_batches_cannot_link_the_same_unit(): void
    {
        $results = $this->registerTogether([$this->payload([0, 1]), $this->payload([1, 2])]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $this->assertIntegrity(2, 1);
    }

    public function test_parallel_disjoint_units_keep_unique_sequence_and_links(): void
    {
        $results = $this->registerTogether([$this->payload([0]), $this->payload([1, 2])]);
        $this->assertSame([201, 201], array_column($results, 'status'));
        $this->assertIntegrity(3, 2);
    }
}
