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
            throw new RuntimeException('Driver peminjaman kendaraan tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $len = $sqlite ? 'LENGTH' : 'CHAR_LENGTH';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        // Booking windows may overlap while requested. Approval conflict
        // checks require the future authorized Action and an asset row lock.
        // This generated key provides an additional physical custody invariant.
        DB::statement("CREATE TABLE maintenance_vehicle_loans (
            id {$pk},
            loan_no VARCHAR(80) {$binary} NOT NULL,
            asset_id {$id} NOT NULL,
            company_id {$id} NOT NULL,
            borrower_id {$id} NOT NULL,
            planned_start_at DATETIME NOT NULL,
            planned_end_at DATETIME NOT NULL,
            purpose TEXT NOT NULL,
            status VARCHAR(24) {$binary} NOT NULL DEFAULT 'requested',
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            outstanding_asset_id {$id} GENERATED ALWAYS AS
                (CASE WHEN status = 'handed_over' THEN asset_id ELSE NULL END) STORED,
            CONSTRAINT maint_vl_no_uq UNIQUE (loan_no),
            CONSTRAINT maint_vl_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_vl_custody_uq UNIQUE (outstanding_asset_id),
            CONSTRAINT maint_vl_asset_fk FOREIGN KEY (asset_id) REFERENCES maintenance_assets(id) ON DELETE RESTRICT,
            CONSTRAINT maint_vl_company_fk FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT maint_vl_borrower_fk FOREIGN KEY (borrower_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_vl_status_chk CHECK (
                status IN ('requested', 'approved', 'handed_over', 'returned', 'rejected', 'cancelled')
                AND {$len}(TRIM(status)) = {$len}(status)
            ),
            CONSTRAINT maint_vl_window_chk CHECK (planned_start_at > created_at AND planned_end_at > planned_start_at),
            CONSTRAINT maint_vl_content_chk CHECK (
                {$len}(TRIM(loan_no)) > 0 AND {$len}(TRIM(purpose)) > 0
                AND {$len}(idempotency_key) = 36 AND {$len}(fingerprint) = 64
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_vl_booking_idx ON maintenance_vehicle_loans(asset_id, status, planned_start_at, planned_end_at)');
        DB::statement('CREATE INDEX maint_vl_owner_idx ON maintenance_vehicle_loans(borrower_id, created_at, id)');
        DB::statement('CREATE INDEX maint_vl_pt_idx ON maintenance_vehicle_loans(company_id, status, id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_vehicle_loans')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori peminjaman kendaraan sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_vehicle_loans');
    }
};
