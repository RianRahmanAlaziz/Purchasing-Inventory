<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'maintenance_request_transitions';

    public function up(): void
    {
        $this->replacePath(true);
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->whereNotNull('work_order_id')->orWhere('to_status', 'converted_to_work_order')->exists()) {
            throw new RuntimeException('Rollback ditolak: histori konversi maintenance request sudah tersedia.');
        }

        $this->replacePath(false);
    }

    private function path(bool $allowConversion): string
    {
        $third = $allowConversion ? "IN ('closed_without_wo', 'cancelled', 'converted_to_work_order')" : "IN ('closed_without_wo', 'cancelled')";

        return "(sequence_no = 1 AND from_status = 'requested' AND to_status IN ('reviewed', 'cancelled'))
            OR (sequence_no = 2 AND from_status = 'reviewed' AND to_status IN ('approved', 'rejected', 'cancelled'))
            OR (sequence_no = 3 AND from_status = 'approved' AND to_status {$third})";
    }

    private function linkCheck(): string
    {
        return "((to_status = 'converted_to_work_order' AND work_order_id IS NOT NULL)
            OR (to_status <> 'converted_to_work_order' AND work_order_id IS NULL))";
    }

    private function replacePath(bool $allowConversion): void
    {
        $driver = DB::connection()->getDriverName();
        $path = $this->path($allowConversion);
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
            $drop = $driver === 'mariadb' || stripos($version, 'MariaDB') !== false
                ? 'DROP CONSTRAINT' : 'DROP CHECK';

            // One ALTER preserves checks and link integrity during the change.
            $link = $this->linkCheck();
            if ($allowConversion) {
                DB::statement("ALTER TABLE maintenance_request_transitions
                    {$drop} maint_rt_path_chk,
                    ADD COLUMN work_order_id BIGINT UNSIGNED NULL,
                    ADD CONSTRAINT maint_rt_wo_fk FOREIGN KEY (work_order_id) REFERENCES maintenance_work_orders(id) ON DELETE RESTRICT,
                    ADD CONSTRAINT maint_rt_wo_status_uq UNIQUE (work_order_id, to_status),
                    ADD CONSTRAINT maint_rt_wo_link_chk CHECK ({$link}),
                    ADD CONSTRAINT maint_rt_path_chk CHECK ({$path})");
            } else {
                DB::statement("ALTER TABLE maintenance_request_transitions
                    {$drop} maint_rt_path_chk,
                    {$drop} maint_rt_wo_link_chk,
                    DROP FOREIGN KEY maint_rt_wo_fk,
                    DROP INDEX maint_rt_wo_status_uq,
                    DROP COLUMN work_order_id,
                    ADD CONSTRAINT maint_rt_path_chk CHECK ({$path})");
            }
            return;
        }

        if ($driver !== 'sqlite') {
            throw new RuntimeException('Driver database ledger tidak didukung.');
        }

        // SQLite cannot replace CHECK constraints with ALTER TABLE. Rebuild
        // from the existing schema, retaining other constraints, indexes and IDs.
        DB::transaction(function () use ($path, $allowConversion): void {
            $table = self::TABLE;
            $temporary = 'maintenance_request_transitions_path_tmp';
            $definition = DB::selectOne(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]
            );
            if ($definition === null || ! is_string($definition->sql)) {
                throw new RuntimeException('Skema ledger SQLite tidak ditemukan.');
            }

            $sql = $definition->sql;
            if (! preg_match('/\bCONSTRAINT\s+["`\[]?maint_rt_path_chk["`\]]?\s+CHECK\s*\(/i', $sql, $matches, PREG_OFFSET_CAPTURE)) {
                throw new RuntimeException('Constraint path ledger SQLite tidak ditemukan.');
            }
            $start = $matches[0][1] + strlen($matches[0][0]);
            $depth = 1;
            $end = $start;
            // The existing expression uses only fixed status literals without
            // parentheses in strings; scan its balanced CHECK expression.
            for (; $end < strlen($sql) && $depth > 0; $end++) {
                if ($sql[$end] === '(') {
                    $depth++;
                } elseif ($sql[$end] === ')') {
                    $depth--;
                }
            }
            if ($depth !== 0) {
                throw new RuntimeException('Constraint path ledger SQLite tidak valid.');
            }

            $sql = substr($sql, 0, $start).$path.substr($sql, $end - 1);
            $column = ', "work_order_id" INTEGER NULL';
            $suffix = ", CONSTRAINT maint_rt_wo_fk FOREIGN KEY (work_order_id) REFERENCES maintenance_work_orders(id) ON DELETE RESTRICT, CONSTRAINT maint_rt_wo_status_uq UNIQUE (work_order_id, to_status), CONSTRAINT maint_rt_wo_link_chk CHECK (".$this->linkCheck().")";
            if ($allowConversion) {
                // Laravel creates the fingerprint column before table-level
                // constraints. Keep the added column in the column list.
                $sql = preg_replace('/(["`\[]?fingerprint["`\]]?\s+(?:varchar|char|text)(?:\s*\(64\))?\s+not\s+null)/i', '$1'.$column, $sql, 1, $added);
                if ($added !== 1 || $sql === null) {
                    throw new RuntimeException('Kolom fingerprint ledger SQLite tidak dikenali.');
                }
                $position = strrpos($sql, ')');
                if ($position === false) {
                    throw new RuntimeException('Definisi tabel ledger SQLite tidak valid.');
                }
                $sql = substr($sql, 0, $position).$suffix.substr($sql, $position);
            } else {
                if (substr_count($sql, $suffix) !== 1) {
                    throw new RuntimeException('Definisi link ledger SQLite tidak dikenali.');
                }
                $sql = str_replace([$suffix, $column], '', $sql);
            }
            $sql = preg_replace('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"maintenance_request_transitions"|`maintenance_request_transitions`|\[maintenance_request_transitions\]|maintenance_request_transitions)(?=\s*\()/i',
                'CREATE TABLE "'.$temporary.'"', $sql, 1, $count);
            if ($count !== 1 || $sql === null) {
                throw new RuntimeException('Definisi tabel ledger SQLite tidak dikenali.');
            }

            $indexes = DB::select(
                "SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]
            );
            // No dependent tables in the pre-WO schema. Fail rather than
            // risk dropping referenced history if a later schema is present.
            foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $other) {
                foreach (DB::select('PRAGMA foreign_key_list("'.str_replace('"', '""', $other->name).'")') as $fk) {
                    if ($fk->table === $table) {
                        throw new RuntimeException('Ledger SQLite masih direferensikan oleh tabel lain.');
                    }
                }
            }
            $sequence = DB::selectOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]);
            $columns = 'id, request_id, sequence_no, from_status, to_status, reviewed_asset_id, reviewed_company_id, actor_id, reason, resolution_note, created_at, idempotency_key, fingerprint';
            DB::statement($sql);
            DB::statement("INSERT INTO {$temporary} ({$columns}) SELECT {$columns} FROM {$table}");
            DB::statement("DROP TABLE {$table}");
            DB::statement("ALTER TABLE {$temporary} RENAME TO {$table}");
            foreach ($indexes as $index) {
                DB::statement($index->sql);
            }
            if ($sequence !== null) {
                $current = DB::selectOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]);
                if ($current === null) {
                    DB::insert('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$table, $sequence->seq]);
                } elseif ((int) $current->seq < (int) $sequence->seq) {
                    DB::update('UPDATE sqlite_sequence SET seq = ? WHERE name = ?', [$sequence->seq, $table]);
                }
            }
            if (DB::select('PRAGMA foreign_key_check("'.$table.'")') !== []) {
                throw new RuntimeException('Integritas FK ledger SQLite tidak valid.');
            }
        });
    }
};
