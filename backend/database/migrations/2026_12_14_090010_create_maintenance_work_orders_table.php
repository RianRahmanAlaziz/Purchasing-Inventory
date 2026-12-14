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
            throw new RuntimeException('Driver Work Order tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $len = $sqlite ? 'LENGTH' : 'CHAR_LENGTH';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        // Inline checks work on both databases; a generated nullable key
        // releases a request only when its WO is cancelled, not when closed.
        DB::statement("CREATE TABLE maintenance_work_orders (
            id {$pk},
            work_order_no VARCHAR(80) {$binary} NOT NULL,
            request_id {$id} NULL,
            asset_id {$id} NOT NULL,
            company_id {$id} NOT NULL,
            work_type VARCHAR(24) {$binary} NOT NULL,
            status VARCHAR(24) {$binary} NOT NULL DEFAULT 'draft',
            scope_description TEXT NOT NULL,
            created_by {$id} NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            non_cancelled_request_id {$id} GENERATED ALWAYS AS
                (CASE WHEN status <> 'cancelled' THEN request_id ELSE NULL END) STORED,
            CONSTRAINT maint_wo_no_uq UNIQUE (work_order_no),
            CONSTRAINT maint_wo_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_wo_live_req_uq UNIQUE (non_cancelled_request_id),
            CONSTRAINT maint_wo_req_fk FOREIGN KEY (request_id) REFERENCES maintenance_requests(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wo_asset_fk FOREIGN KEY (asset_id) REFERENCES maintenance_assets(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wo_company_fk FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wo_creator_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_wo_status_chk CHECK (
                status IN ('draft', 'assigned', 'in_progress', 'completed', 'closed', 'cancelled')
                AND {$len}(TRIM(status)) = {$len}(status)
            ),
            CONSTRAINT maint_wo_type_chk CHECK (
                work_type IN ('corrective', 'preventive', 'inspection')
                AND {$len}(TRIM(work_type)) = {$len}(work_type)
            ),
            CONSTRAINT maint_wo_content_chk CHECK (
                {$len}(TRIM(work_order_no)) > 0 AND {$len}(TRIM(scope_description)) > 0
                AND {$len}(idempotency_key) = 36 AND {$len}(fingerprint) = 64
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_wo_request_history_idx ON maintenance_work_orders(request_id, id)');
        DB::statement('CREATE INDEX maint_wo_asset_history_idx ON maintenance_work_orders(asset_id, id)');
        DB::statement('CREATE INDEX maint_wo_company_status_idx ON maintenance_work_orders(company_id, status, id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_work_orders')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori Work Order sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_work_orders');
    }
};
