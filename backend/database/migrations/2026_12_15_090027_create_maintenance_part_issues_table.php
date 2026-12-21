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
            throw new RuntimeException('Driver spare part tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        // One row per physical handover or accepted return. Positive quantity
        // for both; movement direction belongs to Inventory StockService.
        DB::statement("CREATE TABLE maintenance_part_issues (
            id {$pk},
            work_order_part_id {$id} NOT NULL,
            transaction_type VARCHAR(16) {$binary} NOT NULL,
            original_issue_id {$id} NULL,
            quantity DECIMAL(18,3) NOT NULL,
            created_by {$id} NOT NULL,
            reason TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_pi_part_fk FOREIGN KEY (work_order_part_id) REFERENCES maintenance_work_order_parts(id) ON DELETE RESTRICT,
            CONSTRAINT maint_pi_actor_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_pi_id_part_uq UNIQUE (id, work_order_part_id),
            CONSTRAINT maint_pi_original_fk FOREIGN KEY (original_issue_id, work_order_part_id)
                REFERENCES maintenance_part_issues(id, work_order_part_id) ON DELETE RESTRICT,
            CONSTRAINT maint_pi_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_pi_qty_chk CHECK (quantity > 0),
            CONSTRAINT maint_pi_kind_chk CHECK (
                (transaction_type = 'issue' AND original_issue_id IS NULL)
                OR (transaction_type = 'return' AND original_issue_id IS NOT NULL)
            ),
            CONSTRAINT maint_pi_content_chk CHECK (
                LENGTH(TRIM(reason)) > 0 AND LENGTH(idempotency_key) = 36 AND LENGTH(fingerprint) = 64
                AND LENGTH(TRIM(transaction_type)) = LENGTH(transaction_type)
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_pi_part_history_idx ON maintenance_part_issues(work_order_part_id, id)');
        DB::statement('CREATE INDEX maint_pi_original_idx ON maintenance_part_issues(original_issue_id, work_order_part_id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_part_issues')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori pengeluaran atau retur spare part sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_part_issues');
    }
};
