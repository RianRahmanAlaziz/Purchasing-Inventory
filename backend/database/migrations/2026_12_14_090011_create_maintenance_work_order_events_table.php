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
            throw new RuntimeException('Driver ledger Work Order tidak didukung.');
        }
        $sqlite = $driver === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $id = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
        $seq = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
        $binary = $sqlite ? 'COLLATE BINARY' : 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $len = $sqlite ? 'LENGTH' : 'CHAR_LENGTH';
        $engine = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        // The original header records creation; events start at sequence 1.
        // Row-level checks do not enforce chronological/cross-row workflow.
        DB::statement("CREATE TABLE maintenance_work_order_events (
            id {$pk},
            work_order_id {$id} NOT NULL,
            sequence_no {$seq} NOT NULL,
            event_type VARCHAR(32) {$binary} NOT NULL,
            from_status VARCHAR(24) {$binary} NOT NULL,
            to_status VARCHAR(24) {$binary} NOT NULL,
            actor_id {$id} NOT NULL,
            assignee_id {$id} NULL,
            planned_at DATETIME NULL,
            execution_mode VARCHAR(16) {$binary} NULL,
            reason TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            idempotency_key CHAR(36) {$binary} NOT NULL,
            fingerprint CHAR(64) {$binary} NOT NULL,
            CONSTRAINT maint_woe_seq_uq UNIQUE (work_order_id, sequence_no),
            CONSTRAINT maint_woe_idem_uq UNIQUE (idempotency_key),
            CONSTRAINT maint_woe_wo_fk FOREIGN KEY (work_order_id) REFERENCES maintenance_work_orders(id) ON DELETE RESTRICT,
            CONSTRAINT maint_woe_actor_fk FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_woe_assignee_fk FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT maint_woe_path_chk CHECK (
                (event_type = 'assign' AND from_status = 'draft' AND to_status = 'assigned')
                OR (event_type = 'reassign' AND from_status = 'assigned' AND to_status = 'assigned')
                OR (event_type = 'start' AND from_status = 'assigned' AND to_status = 'in_progress')
                OR (event_type = 'complete' AND from_status = 'in_progress' AND to_status = 'completed')
                OR (event_type = 'return_for_rework' AND from_status = 'completed' AND to_status = 'in_progress')
                OR (event_type = 'close' AND from_status = 'completed' AND to_status = 'closed')
                OR (event_type = 'cancel' AND from_status IN ('draft', 'assigned') AND to_status = 'cancelled')
            ),
            CONSTRAINT maint_woe_assignment_chk CHECK (
                (event_type IN ('assign', 'reassign') AND assignee_id IS NOT NULL
                    AND planned_at IS NOT NULL AND execution_mode IS NOT NULL
                    AND execution_mode IN ('internal', 'vendor') AND {$len}(TRIM(execution_mode)) = {$len}(execution_mode))
                OR (event_type NOT IN ('assign', 'reassign') AND assignee_id IS NULL
                    AND planned_at IS NULL AND execution_mode IS NULL)
            ),
            CONSTRAINT maint_woe_content_chk CHECK (
                sequence_no > 0 AND {$len}(TRIM(reason)) > 0
                AND {$len}(idempotency_key) = 36 AND {$len}(fingerprint) = 64
                AND {$len}(TRIM(event_type)) = {$len}(event_type)
                AND {$len}(TRIM(from_status)) = {$len}(from_status)
                AND {$len}(TRIM(to_status)) = {$len}(to_status)
            )
        ) {$engine}");
        DB::statement('CREATE INDEX maint_woe_assignee_idx ON maintenance_work_order_events(assignee_id, work_order_id)');
    }

    public function down(): void
    {
        if (DB::table('maintenance_work_order_events')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori event Work Order sudah tersedia.');
        }
        Schema::dropIfExists('maintenance_work_order_events');
    }
};
