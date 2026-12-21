<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::transaction(function (): void {
                DB::statement('ALTER TABLE stock_movements ADD COLUMN maintenance_part_issue_id INTEGER NULL REFERENCES maintenance_part_issues(id) ON DELETE RESTRICT');
                DB::statement('CREATE UNIQUE INDEX sm_maint_part_issue_uq ON stock_movements(maintenance_part_issue_id)');
            });
            return;
        }
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Driver link mutasi spare part tidak didukung.');
        }
        // Single ALTER: retain all existing movement columns and identities.
        DB::statement('ALTER TABLE stock_movements
            ADD COLUMN maintenance_part_issue_id BIGINT UNSIGNED NULL,
            ADD CONSTRAINT sm_maint_part_issue_uq UNIQUE (maintenance_part_issue_id),
            ADD CONSTRAINT sm_maint_part_issue_fk FOREIGN KEY (maintenance_part_issue_id)
                REFERENCES maintenance_part_issues(id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        if (DB::table('maintenance_part_issues')->exists()
            || DB::table('stock_movements')->whereNotNull('maintenance_part_issue_id')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori mutasi spare part harus dipertahankan.');
        }
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::transaction(function (): void {
                DB::statement('DROP INDEX sm_maint_part_issue_uq');
                DB::statement('ALTER TABLE stock_movements DROP COLUMN maintenance_part_issue_id');
            });
            return;
        }
        DB::statement('ALTER TABLE stock_movements DROP FOREIGN KEY sm_maint_part_issue_fk,
            DROP INDEX sm_maint_part_issue_uq, DROP COLUMN maintenance_part_issue_id');
    }
};
