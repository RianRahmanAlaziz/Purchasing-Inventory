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

        $seq = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
        // Sequence is bounded because this SOP has no reopen or rebooking.
        // Actual handover/return time is the server-created event timestamp.
        DB::statement("CREATE TABLE maintenance_vehicle_loan_events (
            id {$pk},
            vehicle_loan_id {$id} NOT NULL,
            sequence_no {$seq} NOT NULL,
            event_type VARCHAR(24) {$binary} NOT NULL,
            from_status VARCHAR(24) {$binary} NOT NULL,
            to_status VARCHAR(24) {$binary} NOT NULL,
            actor_id {$id} NOT NULL,
            reason TEXT NOT NULL,
            odometer_km DECIMAL(18,3) NULL,
            condition_note TEXT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_vle_seq_uq UNIQUE (vehicle_loan_id, sequence_no),
            CONSTRAINT maint_vle_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_vle_loan_fk FOREIGN KEY (vehicle_loan_id) REFERENCES maintenance_vehicle_loans(id) ON DELETE RESTRICT,
            CONSTRAINT maint_vle_actor_fk FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_vle_path_chk CHECK (
                (sequence_no = 1 AND event_type = 'approve' AND from_status = 'requested' AND to_status = 'approved')
                OR (sequence_no = 1 AND event_type = 'reject' AND from_status = 'requested' AND to_status = 'rejected')
                OR (sequence_no = 1 AND event_type = 'cancel' AND from_status = 'requested' AND to_status = 'cancelled')
                OR (sequence_no = 2 AND event_type = 'cancel' AND from_status = 'approved' AND to_status = 'cancelled')
                OR (sequence_no = 2 AND event_type = 'handover' AND from_status = 'approved' AND to_status = 'handed_over')
                OR (sequence_no = 3 AND event_type = 'return' AND from_status = 'handed_over' AND to_status = 'returned')
            ),
            CONSTRAINT maint_vle_physical_chk CHECK (
                (event_type IN ('handover', 'return') AND odometer_km IS NOT NULL AND odometer_km >= 0
                    AND condition_note IS NOT NULL AND {$len}(TRIM(condition_note)) > 0)
                OR (event_type NOT IN ('handover', 'return') AND odometer_km IS NULL AND condition_note IS NULL)
            ),
            CONSTRAINT maint_vle_content_chk CHECK (
                {$len}(TRIM(reason)) > 0 AND {$len}(idempotency_key) = 36 AND {$len}(fingerprint) = 64
                AND {$len}(TRIM(event_type)) = {$len}(event_type)
                AND {$len}(TRIM(from_status)) = {$len}(from_status)
                AND {$len}(TRIM(to_status)) = {$len}(to_status)
            )
        ) {$engine}");
    }

    public function down(): void
    {
        if (DB::table('maintenance_vehicle_loan_events')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori event peminjaman kendaraan sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_vehicle_loan_events');
    }
};
