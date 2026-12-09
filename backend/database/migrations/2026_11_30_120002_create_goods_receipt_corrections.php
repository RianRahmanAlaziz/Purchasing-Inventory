<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('goods_receipt_corrections')) {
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
        }
        if (! Schema::hasTable('goods_receipt_correction_items')) {
            Schema::create('goods_receipt_correction_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('goods_receipt_correction_id');
                $table->unsignedBigInteger('goods_receipt_item_id');
                $table->decimal('qty_received_before', 18, 3)->unsigned();
                $table->decimal('qty_damaged_before', 18, 3)->unsigned();
                $table->decimal('qty_received_after', 18, 3)->unsigned();
                $table->decimal('qty_damaged_after', 18, 3)->unsigned();
                $table->decimal('quantity_change', 18, 3);
            });
        }
        if (! Schema::hasColumn('stock_movements', 'goods_receipt_correction_item_id')) {
            Schema::table('stock_movements', fn (Blueprint $table) => $table->unsignedBigInteger('goods_receipt_correction_item_id')->nullable());
        }
        $this->ensureUnique('goods_receipt_corrections', ['operation_key'], 'grn_correction_operation_unique');
        $this->ensureUnique('goods_receipt_correction_items', ['goods_receipt_correction_id', 'goods_receipt_item_id'], 'grn_correction_line_unique');
        $this->ensureUnique('stock_movements', ['goods_receipt_correction_item_id'], 'sm_grn_correction_line_unique');
        foreach ([
            ['goods_receipt_corrections', 'goods_receipt_id', 'goods_receipts', 'grn_correction_receipt_fk'],
            ['goods_receipt_corrections', 'created_by', 'users', 'grn_correction_actor_fk'],
            ['goods_receipt_correction_items', 'goods_receipt_correction_id', 'goods_receipt_corrections', 'grn_correction_item_header_fk'],
            ['goods_receipt_correction_items', 'goods_receipt_item_id', 'goods_receipt_items', 'grn_correction_item_source_fk'],
            ['stock_movements', 'goods_receipt_correction_item_id', 'goods_receipt_correction_items', 'sm_grn_correction_line_fk'],
        ] as [$table, $column, $target, $name]) {
            $this->ensureForeignKey($table, $column, $target, $name);
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('goods_receipt_corrections') && DB::table('goods_receipt_corrections')->exists())
            || (Schema::hasTable('goods_receipt_correction_items') && DB::table('goods_receipt_correction_items')->exists())) {
            throw new RuntimeException('Rollback ditolak: audit koreksi penerimaan harus dipertahankan. Gunakan forward fix atau backup yang konsisten.');
        }
        if (Schema::hasColumn('stock_movements', 'goods_receipt_correction_item_id')) {
            foreach (Schema::getForeignKeys('stock_movements') as $foreignKey) {
                if ($foreignKey['columns'] === ['goods_receipt_correction_item_id']) {
                    Schema::table('stock_movements', fn (Blueprint $table) => $table->dropForeign($foreignKey['name'] ?? ['goods_receipt_correction_item_id']));
                }
            }
            foreach (Schema::getIndexes('stock_movements') as $index) {
                if ($index['unique'] && $index['columns'] === ['goods_receipt_correction_item_id']) {
                    Schema::table('stock_movements', fn (Blueprint $table) => $table->dropUnique($index['name']));
                }
            }
            Schema::table('stock_movements', fn (Blueprint $table) => $table->dropColumn('goods_receipt_correction_item_id'));
        }
        Schema::dropIfExists('goods_receipt_correction_items');
        Schema::dropIfExists('goods_receipt_corrections');
    }

    /** @param list<string> $columns */
    private function ensureUnique(string $name, array $columns, string $indexName): void
    {
        foreach (Schema::getIndexes($name) as $index) {
            if ($index['unique'] && $index['columns'] === $columns) {
                return;
            }
        }
        Schema::table($name, fn (Blueprint $table) => $table->unique($columns, $indexName));
    }

    private function ensureForeignKey(string $name, string $column, string $target, string $constraintName): void
    {
        foreach (Schema::getForeignKeys($name) as $foreignKey) {
            if ($foreignKey['columns'] === [$column]) {
                if ($foreignKey['foreign_table'] !== $target || $foreignKey['foreign_columns'] !== ['id']) {
                    throw new RuntimeException('Konfigurasi foreign key koreksi penerimaan tidak sesuai: '.$name.'.'.$column);
                }

                return;
            }
        }
        Schema::table($name, fn (Blueprint $table) => $table->foreign($column, $constraintName)->references('id')->on($target)->restrictOnDelete());
    }
};
