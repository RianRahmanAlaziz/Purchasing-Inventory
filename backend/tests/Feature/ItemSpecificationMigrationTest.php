<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class ItemSpecificationMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.item_specification_migration' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('item_specification_migration');
        Schema::create('items', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('name');
            $table->decimal('stock_quantity', 18, 3);
            $table->timestamps();
        });
        DB::table('items')->insert([
            ['id' => 1, 'sku' => 'LEGACY-1', 'name' => 'Kertas Kantor', 'stock_quantity' => '5.250', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00'],
            ['id' => 2, 'sku' => 'LEGACY-2', 'name' => 'Mouse Kantor', 'stock_quantity' => '0.000', 'created_at' => '2026-11-02 00:00:00', 'updated_at' => '2026-11-02 00:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('item_specification_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_05_120001_add_specification_to_items.php');
    }

    private function snapshot(): array
    {
        return DB::table('items')->orderBy('id')->get(['id', 'sku', 'name', 'stock_quantity', 'created_at', 'updated_at'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    public function test_adding_optional_specification_preserves_every_existing_value_and_timestamp(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(2, DB::table('items')->whereNull('specification')->count());
        DB::table('items')->insert(['id' => 3, 'sku' => 'LEGACY-WRITER', 'name' => 'Kiriman format lama', 'stock_quantity' => '0.000']);
        $this->assertNull(DB::table('items')->where('id', 3)->value('specification'));
    }

    public function test_unused_expansion_can_roll_back_without_losing_existing_item_data(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('items', 'specification'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rollback_refuses_to_discard_specifications_that_have_been_entered(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('items')->where('id', 2)->update(['specification' => 'Logitech B100, USB, hitam']);
        $before = $this->snapshot();
        try {
            $migration->down();
            $this->fail('Rollback tidak boleh menghapus spesifikasi barang yang sudah diisi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(Schema::hasColumn('items', 'specification'));
        $this->assertSame('Logitech B100, USB, hitam', DB::table('items')->where('id', 2)->value('specification'));
    }
}
