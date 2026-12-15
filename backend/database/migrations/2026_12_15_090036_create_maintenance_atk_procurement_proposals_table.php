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
            throw new RuntimeException('Driver usulan ATK tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        DB::statement("CREATE TABLE maintenance_atk_procurement_proposals (
            id {$pk},
            item_id {$id} NOT NULL,
            company_id {$id} NOT NULL,
            proposed_by {$id} NOT NULL,
            proposal_type VARCHAR(16) {$binary} NOT NULL,
            sku_snapshot VARCHAR(100) NOT NULL,
            unit_snapshot VARCHAR(100) NOT NULL,
            stock_snapshot DECIMAL(18,3) NOT NULL,
            minimum_snapshot DECIMAL(18,3) NOT NULL,
            quantity DECIMAL(18,3) NOT NULL,
            reason TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_atkp_item_fk FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkp_pt_fk FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkp_actor_fk FOREIGN KEY (proposed_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_atkp_key_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_atkp_qty_chk CHECK (stock_snapshot >= 0 AND minimum_snapshot >= stock_snapshot AND quantity > 0),
            CONSTRAINT maint_atkp_content_chk CHECK (
                proposal_type IN ('monthly', 'urgent') AND LENGTH(TRIM(proposal_type)) = LENGTH(proposal_type)
                AND LENGTH(TRIM(sku_snapshot)) > 0 AND LENGTH(TRIM(unit_snapshot)) > 0
                AND LENGTH(TRIM(reason)) > 0 AND LENGTH(idempotency_key) = 36 AND LENGTH(fingerprint) = 64
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_atkp_pt_date_idx ON maintenance_atk_procurement_proposals(company_id, created_at, id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_atk_procurement_proposals')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori usulan pengadaan ATK sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_atk_procurement_proposals');
    }
};
