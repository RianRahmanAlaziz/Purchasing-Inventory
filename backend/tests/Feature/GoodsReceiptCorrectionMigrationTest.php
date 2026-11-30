<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class GoodsReceiptCorrectionMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        config(['database.connections.correction_migration' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('correction_migration');
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });
        Schema::create('goods_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->decimal('qty_received', 18, 3);
        });
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->decimal('quantity_change', 18, 3);
        });
        DB::table('users')->insert(['id' => 1]);
        DB::table('goods_receipts')->insert(['id' => 1, 'status' => 'fully_received']);
        DB::table('goods_receipt_items')->insert(['id' => 1, 'qty_received' => '10.000']);
        DB::table('stock_movements')->insert(['id' => 1, 'quantity_change' => '10.000']);
    }

    protected function tearDown(): void
    {
        DB::purge('correction_migration');
        DB::setDefaultConnection('mysql');
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_30_120002_create_goods_receipt_corrections.php');
    }

    public function test_unused_migration_rolls_back_without_changing_existing_receipt_or_ledger(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasTable('goods_receipt_corrections'));
        $this->assertFalse(Schema::hasColumn('stock_movements', 'goods_receipt_correction_item_id'));
        $this->assertSame('fully_received', DB::table('goods_receipts')->sole()->status);
        $this->assertSame('10', (string) DB::table('goods_receipt_items')->sole()->qty_received);
        $this->assertSame('10', (string) DB::table('stock_movements')->sole()->quantity_change);
    }

    public function test_partial_table_creation_is_repaired_and_can_be_retried_without_data_loss(): void
    {
        Schema::create('goods_receipt_corrections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('created_by');
            $table->text('reason');
            $table->uuid('operation_key');
            $table->string('request_fingerprint', 64);
            $table->string('status_before', 40);
            $table->string('status_after', 40);
            $table->string('order_status_before', 40);
            $table->string('order_status_after', 40);
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('goods_receipt_correction_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('goods_receipt_correction_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            foreach (['qty_received_before', 'qty_damaged_before', 'qty_received_after', 'qty_damaged_after', 'quantity_change'] as $name) {
                $table->decimal($name, 18, 3);
            }
        });
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertCount(2, Schema::getForeignKeys('goods_receipt_corrections'));
        $this->assertCount(2, Schema::getForeignKeys('goods_receipt_correction_items'));
        $this->assertCount(1, Schema::getForeignKeys('stock_movements'));
        $indexes = Schema::getIndexes('stock_movements');
        $this->assertNotEmpty(array_filter($indexes, fn (array $index): bool => $index['unique'] && $index['columns'] === ['goods_receipt_correction_item_id']));
        $this->assertSame('10', (string) DB::table('stock_movements')->sole()->quantity_change);
    }

    public function test_rollback_refuses_to_remove_a_used_correction_audit(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('goods_receipt_corrections')->insert([
            'id' => 1, 'goods_receipt_id' => 1, 'created_by' => 1, 'reason' => 'Koreksi yang harus dipertahankan',
            'operation_key' => '793b5712-a83a-445b-ac1a-e3cb25fd4222', 'request_fingerprint' => str_repeat('a', 64),
            'status_before' => 'fully_received', 'status_after' => 'partially_received',
            'order_status_before' => 'completed', 'order_status_after' => 'partially_received',
        ]);
        try {
            $migration->down();
            $this->fail('Audit koreksi yang dipakai harus memblokir rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('goods_receipt_corrections')->count());
        $this->assertTrue(Schema::hasColumn('stock_movements', 'goods_receipt_correction_item_id'));
        $this->assertSame('10', (string) DB::table('stock_movements')->sole()->quantity_change);
    }
}
