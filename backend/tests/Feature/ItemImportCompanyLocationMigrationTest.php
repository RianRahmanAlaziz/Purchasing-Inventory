<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ItemImportCompanyLocationMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.import_company_migration' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('import_company_migration');
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
        });
        Schema::create('items', function (Blueprint $table): void {
            $table->id();
            $table->decimal('stock_quantity', 18, 3);
            $table->timestamps();
        });
        Schema::create('inventory_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('company_id')->nullable()->constrained();
            $table->unsignedBigInteger('location_key');
            $table->decimal('quantity', 18, 3);
            $table->timestamps();
            $table->unique(['item_id', 'location_key']);
        });
        Schema::create('item_imports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('status');
            $table->text('item_ids');
            $table->timestamps();
        });
        foreach (['stock_movements', 'stock_adjustments', 'office_assets'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('reference');
            });
            DB::table($name)->insert(['id' => 1, 'reference' => 'Existing '.$name]);
        }
        DB::table('companies')->insert([
            ['id' => 1, 'deleted_at' => null], ['id' => 2, 'deleted_at' => null],
            ['id' => 3, 'deleted_at' => '2026-11-01 00:00:00'],
        ]);
        foreach ([1 => '0.000', 2 => '10.000', 3 => '5.500', 4 => '0.000'] as $id => $quantity) {
            DB::table('items')->insert([
                'id' => $id, 'stock_quantity' => $quantity,
                'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
            ]);
        }
        foreach ([[1, 2, '0.000'], [2, 1, '10.000'], [3, null, '5.500']] as [$itemId, $companyId, $quantity]) {
            DB::table('inventory_balances')->insert([
                'item_id' => $itemId, 'company_id' => $companyId, 'location_key' => $companyId ?? 0, 'quantity' => $quantity,
                'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        DB::purge('import_company_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_03_120001_restore_imported_item_company_locations.php');
    }

    private function record(?int $companyId, string $itemIds, string $status = 'completed'): void
    {
        DB::table('item_imports')->insert([
            'company_id' => $companyId, 'status' => $status, 'item_ids' => $itemIds,
            'created_at' => '2026-11-02 00:00:00', 'updated_at' => '2026-11-02 00:00:00',
        ]);
    }

    private function snapshot(array $tables): array
    {
        $result = [];
        foreach ($tables as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $result;
    }

    public function test_restores_only_missing_pt_membership_without_changing_stock_or_history(): void
    {
        $this->record(1, '[1,1,2,3,9999]');
        $preservedTables = ['items', 'item_imports', 'stock_movements', 'stock_adjustments', 'office_assets'];
        $before = $this->snapshot($preservedTables);
        $balances = $this->snapshot(['inventory_balances'])['inventory_balances'];
        $migration = $this->migration();
        $migration->up();

        $this->assertDatabaseHas('inventory_balances', ['item_id' => 1, 'company_id' => 1, 'location_key' => 1, 'quantity' => 0]);
        $this->assertDatabaseHas('inventory_balances', ['item_id' => 3, 'company_id' => 1, 'location_key' => 1, 'quantity' => 0]);
        $this->assertDatabaseMissing('inventory_balances', ['item_id' => 4]);
        $this->assertSame(5, DB::table('inventory_balances')->count());
        $this->assertEquals(15.5, DB::table('inventory_balances')->sum('quantity'));
        $this->assertSame($before, $this->snapshot($preservedTables));
        $this->assertSame($balances, DB::table('inventory_balances')->whereIn('id', array_column($balances, 'id'))
            ->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());

        $restored = $this->snapshot(['inventory_balances']);
        $migration->up();
        $migration->down();
        $this->assertSame($restored, $this->snapshot(['inventory_balances']));
        $this->assertSame($before, $this->snapshot($preservedTables));
    }

    public function test_skips_missing_or_deleted_pt_incomplete_imports_and_invalid_metadata(): void
    {
        $this->record(null, '[1]');
        $this->record(3, '[2]');
        $this->record(9999, '[3]');
        $this->record(1, '[4]', 'processing');
        $this->record(1, '[4]', 'failed');
        $this->record(2, '[9999]');
        $this->record(2, '[broken');
        $this->record(2, '{"item":4}');
        $this->record(2, 'null');
        $this->record(2, '[0,-1,1.5,true,"2foo","9223372036854775808",{"id":4}]');
        $before = $this->snapshot(['inventory_balances', 'items', 'item_imports']);

        $this->migration()->up();

        $this->assertSame($before, $this->snapshot(['inventory_balances', 'items', 'item_imports']));
    }

    public function test_accepts_existing_numeric_item_ids_and_preserves_later_stock_on_rollback(): void
    {
        $this->record(1, '["1","1"]');
        $migration = $this->migration();
        $migration->up();
        DB::table('inventory_balances')->where('item_id', 1)->where('company_id', 1)->update(['quantity' => '3.000']);
        DB::table('items')->where('id', 1)->update(['stock_quantity' => '3.000']);
        $before = $this->snapshot(['inventory_balances', 'items', 'item_imports']);

        $migration->up();
        $migration->down();

        $this->assertSame($before, $this->snapshot(['inventory_balances', 'items', 'item_imports']));
    }
}
