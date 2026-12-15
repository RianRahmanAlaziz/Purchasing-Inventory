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

        // Planning/authorized quantity only: no inventory balance is stored here.
        DB::statement("CREATE TABLE maintenance_work_order_parts (
            id {$pk},
            work_order_id {$id} NOT NULL,
            item_id {$id} NOT NULL,
            qty_requested DECIMAL(18,3) NOT NULL,
            unit_snapshot VARCHAR(100) NOT NULL,
            authorized_by {$id} NOT NULL,
            reason TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_wop_wo_item_uq UNIQUE (work_order_id, item_id),
            CONSTRAINT maint_wop_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_wop_wo_fk FOREIGN KEY (work_order_id) REFERENCES maintenance_work_orders(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wop_item_fk FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wop_actor_fk FOREIGN KEY (authorized_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wop_qty_chk CHECK (qty_requested > 0),
            CONSTRAINT maint_wop_content_chk CHECK (
                LENGTH(TRIM(unit_snapshot)) > 0 AND LENGTH(TRIM(reason)) > 0
                AND LENGTH(idempotency_key) = 36 AND LENGTH(fingerprint) = 64
            )
        ) {$engine}");
    }

    public function down(): void
    {
        if (DB::table('maintenance_work_order_parts')->exists()) {
            throw new RuntimeException('Rollback ditolak: kebutuhan spare part WO sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_work_order_parts');
    }
};
