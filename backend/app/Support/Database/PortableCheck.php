<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class PortableCheck
{
    public static function add(string $sql): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement($sql);
            return;
        }

        if (! preg_match('/^ALTER TABLE ([a-z_][a-z_0-9]*) ADD CONSTRAINT ([a-z_][a-z_0-9]*) CHECK\s*\((.*)\)\s*$/is', $sql, $matches)) {
            throw new InvalidArgumentException('Unsupported CHECK definition.');
        }

        [, $table, $name, $expression] = $matches;
        $expression = str_ireplace('CHAR_LENGTH(', 'LENGTH(', $expression);
        // The transition ledger has later migrations that replace named
        // native CHECK constraints. Install these on the empty initial table.
        if ($table === 'maintenance_request_transitions') {
            DB::transaction(function () use ($table, $name, $expression): void {
                if (DB::table($table)->exists()) {
                    throw new InvalidArgumentException('Expected empty transition ledger.');
                }
                $definition = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])->sql;
                $indexes = DB::select("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]);
                $end = strrpos($definition, ')');
                $definition = substr($definition, 0, $end) . ", CONSTRAINT {$name} CHECK ({$expression})" . substr($definition, $end);
                DB::statement("DROP TABLE {$table}");
                DB::statement($definition);
                foreach ($indexes as $index) {
                    DB::statement($index->sql);
                }
            });
            return;
        }

        $columns = array_map(
            static fn(string $column): string => 'NEW."' . str_replace('"', '""', $column) . '" AS "' . str_replace('"', '""', $column) . '"',
            Schema::getColumnListing($table)
        );
        $projection = implode(', ', $columns);

        foreach (['INSERT', 'UPDATE'] as $operation) {
            $trigger = $name . '_' . strtolower($operation);

            DB::unprepared("CREATE TRIGGER {$trigger}
        BEFORE {$operation} ON {$table}
        FOR EACH ROW
        WHEN (SELECT NOT ({$expression}) FROM (SELECT {$projection}))
        BEGIN
            SELECT RAISE(ABORT, 'CHECK constraint failed: {$name}');
        END");
        }
    }
}
