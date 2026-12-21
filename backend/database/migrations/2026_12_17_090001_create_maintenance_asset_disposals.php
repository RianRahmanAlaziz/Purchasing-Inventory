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
            throw new RuntimeException('Driver disposal aset tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $seq = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $length = $sqlite ? 'LENGTH' : 'CHAR_LENGTH';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        DB::statement("CREATE TABLE maintenance_asset_disposals (
            id {$pk},
            disposal_no VARCHAR(80) {$binary} NOT NULL UNIQUE,
            asset_id {$id} NOT NULL,
            company_id {$id} NOT NULL,
            office_asset_id {$id} NULL,
            location_company_id {$id} NOT NULL,
            requested_by {$id} NOT NULL,
            disposal_type VARCHAR(16) {$binary} NOT NULL,
            reason TEXT NOT NULL,
            status VARCHAR(20) {$binary} NOT NULL DEFAULT 'requested',
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL UNIQUE,
            fingerprint CHAR(64) {$binary} NOT NULL,
            reserved_asset_id {$id} GENERATED ALWAYS AS
                (CASE WHEN status IN ('approved', 'completed') THEN asset_id ELSE NULL END) STORED UNIQUE,
            CONSTRAINT mad_asset_fk FOREIGN KEY (asset_id) REFERENCES maintenance_assets(id) ON DELETE RESTRICT,
            CONSTRAINT mad_company_fk FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT mad_office_fk FOREIGN KEY (office_asset_id) REFERENCES office_assets(id) ON DELETE RESTRICT,
            CONSTRAINT mad_location_fk FOREIGN KEY (location_company_id) REFERENCES companies(id) ON DELETE RESTRICT,
            CONSTRAINT mad_actor_fk FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT mad_type_chk CHECK (disposal_type IN ('sale', 'scrap')),
            CONSTRAINT mad_status_chk CHECK (status IN ('requested', 'approved', 'rejected', 'cancelled', 'completed')),
            CONSTRAINT mad_content_chk CHECK ({$length}(TRIM(reason)) > 0
                AND {$length}(idempotency_key) = 36 AND {$length}(fingerprint) = 64)
        ) {$engine}");
        DB::statement('CREATE INDEX mad_scope_idx ON maintenance_asset_disposals(company_id, status, id)');
        DB::statement('CREATE INDEX mad_asset_idx ON maintenance_asset_disposals(asset_id, status, id)');

        DB::statement("CREATE TABLE maintenance_asset_disposal_events (
            id {$pk},
            disposal_id {$id} NOT NULL,
            sequence_no {$seq} NOT NULL,
            event_type VARCHAR(20) {$binary} NOT NULL,
            from_status VARCHAR(20) {$binary} NOT NULL,
            to_status VARCHAR(20) {$binary} NOT NULL,
            actor_id {$id} NOT NULL,
            reason TEXT NOT NULL,
            release_reference VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL UNIQUE,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT made_seq_uq UNIQUE (disposal_id, sequence_no),
            CONSTRAINT made_parent_fk FOREIGN KEY (disposal_id) REFERENCES maintenance_asset_disposals(id) ON DELETE RESTRICT,
            CONSTRAINT made_actor_fk FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT made_path_chk CHECK (
                (sequence_no = 1 AND from_status = 'requested' AND
                    ((event_type = 'approve' AND to_status = 'approved') OR
                     (event_type = 'reject' AND to_status = 'rejected') OR
                     (event_type = 'cancel' AND to_status = 'cancelled')))
                OR (sequence_no = 2 AND from_status = 'approved' AND
                    ((event_type = 'complete' AND to_status = 'completed') OR
                     (event_type = 'cancel' AND to_status = 'cancelled')))
            ),
            CONSTRAINT made_evidence_chk CHECK (
                (event_type = 'complete' AND release_reference IS NOT NULL AND {$length}(TRIM(release_reference)) > 0)
                OR (event_type <> 'complete' AND release_reference IS NULL)
            ),
            CONSTRAINT made_content_chk CHECK ({$length}(TRIM(reason)) > 0
                AND {$length}(idempotency_key) = 36 AND {$length}(fingerprint) = 64)
        ) {$engine}");
    }

    public function down(): void
    {
        if (DB::table('maintenance_asset_disposals')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori disposal aset sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_asset_disposal_events');
        Schema::dropIfExists('maintenance_asset_disposals');
    }
};

