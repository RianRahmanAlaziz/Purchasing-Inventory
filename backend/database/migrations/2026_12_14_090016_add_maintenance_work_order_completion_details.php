<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'maintenance_work_order_events';

    public function up(): void
    {
        // There was no operational completion API before this migration.
        // Refuse to fabricate missing results for any out-of-band history.
        if (DB::table(self::TABLE)->where('event_type', 'complete')->exists()) {
            throw new RuntimeException('Migrasi ditolak: histori penyelesaian lama memerlukan audit.');
        }

        $driver = DB::connection()->getDriverName();
        $check = "((event_type = 'complete' AND actual_work IS NOT NULL AND work_result IS NOT NULL
            AND LENGTH(TRIM(actual_work)) > 0 AND LENGTH(TRIM(work_result)) > 0)
            OR (event_type <> 'complete' AND actual_work IS NULL AND work_result IS NULL))";
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE maintenance_work_order_events
                ADD COLUMN actual_work TEXT NULL,
                ADD COLUMN work_result TEXT NULL,
                ADD CONSTRAINT maint_woe_completion_chk CHECK ({$check})");
            return;
        }
        if ($driver !== 'sqlite') {
            throw new RuntimeException('Driver ledger Work Order tidak didukung.');
        }

        DB::transaction(function () use ($check): void {
            DB::statement('ALTER TABLE maintenance_work_order_events ADD COLUMN actual_work TEXT NULL');
            DB::statement("ALTER TABLE maintenance_work_order_events ADD COLUMN work_result TEXT NULL
                CONSTRAINT maint_woe_completion_chk CHECK ({$check})");
        });
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->where('event_type', 'complete')
            ->orWhereNotNull('actual_work')->orWhereNotNull('work_result')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori penyelesaian Work Order sudah tersedia.');
        }
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
            $drop = $driver === 'mariadb' || stripos($version, 'MariaDB') !== false
                ? 'DROP CONSTRAINT' : 'DROP CHECK';
            DB::statement("ALTER TABLE maintenance_work_order_events
                {$drop} maint_woe_completion_chk, DROP COLUMN work_result, DROP COLUMN actual_work");
            return;
        }
        if ($driver !== 'sqlite') {
            throw new RuntimeException('Driver ledger Work Order tidak didukung.');
        }
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE maintenance_work_order_events DROP COLUMN work_result');
            DB::statement('ALTER TABLE maintenance_work_order_events DROP COLUMN actual_work');
        });
    }
};
