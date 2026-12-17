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
        $columns = array_map(
            static fn (string $column): string => 'NEW."' . str_replace('"', '""', $column) . '" AS "' . str_replace('"', '""', $column) . '"',
            Schema::getColumnListing($table)
        );
        $projection = implode(', ', $columns);

        foreach (['INSERT', 'UPDATE'] as $operation) {
            $trigger = $name . '_' . strtolower($operation);
            DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$operation} ON {$table}
                FOR EACH ROW WHEN (SELECT NOT ({$expression}) FROM (SELECT {$projection}))
                BEGIN SELECT RAISE(ABORT, '{$name}'); END");
        }
    }
}
