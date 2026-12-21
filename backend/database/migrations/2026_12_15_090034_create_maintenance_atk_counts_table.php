<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Driver stock opname tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        DB::statement("CREATE TABLE maintenance_atk_counts (
            id {$pk},
            item_id {$id} NOT NULL,
            company_id {$id} NOT NULL,
            counted_by {$id} NOT NULL,
            count_type VARCHAR(16) {$binary} NOT NULL,
            unit_snapshot VARCHAR(100) NOT NULL,
            expected_quantity DECIMAL(18,3) NOT NULL,
            counted_quantity DECIMAL(18,3) NOT NULL,
            stock_adjustment_id {$id} NULL,
            reason TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_atkc_item_fk FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkc_company_fk FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkc_actor_fk FOREIGN KEY (counted_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkc_adjustment_fk FOREIGN KEY (stock_adjustment_id) REFERENCES stock_adjustments(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkc_adjustment_uq UNIQUE (stock_adjustment_id),
            CONSTRAINT maint_atkc_key_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_atkc_qty_chk CHECK (expected_quantity >= 0 AND counted_quantity >= 0),
            CONSTRAINT maint_atkc_result_chk CHECK (
                (expected_quantity = counted_quantity AND stock_adjustment_id IS NULL)
                OR (expected_quantity <> counted_quantity AND stock_adjustment_id IS NOT NULL)
            ),
            CONSTRAINT maint_atkc_content_chk CHECK (
                count_type IN ('monthly', 'ad_hoc') AND LENGTH(TRIM(count_type)) = LENGTH(count_type)
                AND LENGTH(TRIM(unit_snapshot)) > 0 AND LENGTH(TRIM(reason)) > 0
                AND LENGTH(idempotency_key) = 36 AND LENGTH(fingerprint) = 64
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_atkc_pt_date_idx ON maintenance_atk_counts(company_id, created_at, id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_atk_counts')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori stock opname ATK sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_atk_counts');
    }
};
