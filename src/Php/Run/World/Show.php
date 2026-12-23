<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** SHOW and DESCRIBE of MySQL, which frameworks ask what a table is like. */
final class Show
{
    private const string TABLE = '(?:from|in)\s+(?:[`"]?[\w-]+[`"]?\s*\.\s*)?[`"]?([\w$-]+)[`"]?(?:\s+(?:from|in)\s+[`"]?[\w-]+[`"]?)?';
    private const string REST = '(?:\s+like\s+\'((?:[^\'\\\\]|\\\\.|\'\')*)\'|\s+where\s+(.+?))?\s*;?\s*$';

    public static function isOne(string $sql): bool
    {
        return preg_match('/^\s*(?:show\s+(?:full\s+|extended\s+)*(?:tables|columns|fields|index|indexes|keys|create\s+table|table\s+status|databases|schemas|(?:session\s+|global\s+)?variables|warnings)\b|(?:describe|desc)\s+[`"\w])/i', $sql) === 1;
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public static function read(Database $database, string $sql, string $name, array $parameters = []): array
    {
        $sql = self::bind($sql, $parameters);
        $ask = static fn (string $query): array => Catalog::read($database, $query, [], $name);
        $schema = self::quote($name);
        if (preg_match('/^\s*(?:describe|desc)\s+[`"]?([\w$-]+)[`"]?\s*;?\s*$/i', $sql, $match) === 1) {
            return self::columns($database, $match[1], false, $ask, $schema);
        }
        if (preg_match('/^\s*show\s+(?:extended\s+)?(full\s+)?(?:columns|fields)\s+' . self::TABLE . self::REST . '/is', $sql, $match) === 1) {
            return self::filter(self::columns($database, $match[2], trim($match[1]) !== '', $ask, $schema), 'Field', $match[3] ?? '', $match[4] ?? '', $sql);
        }
        if (preg_match('/^\s*show\s+(?:extended\s+)?(?:index|indexes|keys)\s+' . self::TABLE . self::REST . '/is', $sql, $match) === 1) {
            self::need($database, $match[1]);
            $rows = $ask("select table_name as `Table`, non_unique as `Non_unique`, index_name as `Key_name`, seq_in_index as `Seq_in_index`, column_name as `Column_name`, collation as `Collation`, nullable as `Null` from information_schema.statistics where table_schema = {$schema} and table_name = " . self::quote($match[1]));
            $rows = array_map(static fn (array $row) => array_slice($row, 0, 6) + ['Cardinality' => 0, 'Sub_part' => null, 'Packed' => null, 'Null' => $row['Null'], 'Index_type' => 'BTREE', 'Comment' => '', 'Index_comment' => '', 'Visible' => 'YES', 'Expression' => null], $rows);
            return self::filter($rows, 'Key_name', $match[2] ?? '', $match[3] ?? '', $sql);
        }
        if (preg_match('/^\s*show\s+create\s+table\s+(?:[`"]?[\w-]+[`"]?\s*\.\s*)?[`"]?([\w$-]+)[`"]?\s*;?\s*$/i', $sql, $match) === 1) {
            return [['Table' => $match[1], 'Create Table' => self::create($database, $match[1], $ask, $schema)]];
        }
        if (preg_match('/^\s*show\s+(full\s+)?tables(?:\s+(?:from|in)\s+[`"]?[\w-]+[`"]?)?' . self::REST . '/is', $sql, $match) === 1) {
            $rows = $ask("select table_name as `t`, table_type as `k` from information_schema.tables where table_schema = {$schema} order by table_name");
            // Its column is named after what is asked for.
            $title = "Tables_in_{$name}" . (($match[2] ?? '') === '' ? '' : " ({$match[2]})");
            $rows = array_map(static fn (array $row) => [$title => $row['t']] + (trim($match[1] ?? '') === '' ? [] : ['Table_type' => $row['k']]), $rows);
            return self::filter($rows, $title, $match[2] ?? '', $match[3] ?? '', $sql);
        }
        if (preg_match('/^\s*show\s+table\s+status(?:\s+(?:from|in)\s+[`"]?[\w-]+[`"]?)?' . self::REST . '/is', $sql, $match) === 1) {
            $rows = $ask("select table_name as `Name`, engine as `Engine`, table_rows as `Rows`, data_length as `Data_length`, index_length as `Index_length`, auto_increment as `Auto_increment`, table_collation as `Collation`, table_comment as `Comment` from information_schema.tables where table_schema = {$schema} order by table_name");
            return self::filter($rows, 'Name', $match[1] ?? '', $match[2] ?? '', $sql);
        }
        if (preg_match('/^\s*show\s+(?:databases|schemas)' . self::REST . '/is', $sql, $match) === 1) {
            return self::filter([['Database' => 'information_schema'], ['Database' => $name]], 'Database', $match[1] ?? '', $match[2] ?? '', $sql);
        }
        if (preg_match('/^\s*show\s+warnings\s*;?\s*$/i', $sql) === 1) {
            return [];
        }
        if (preg_match('/^\s*show\s+(?:session\s+|global\s+)?variables' . self::REST . '/is', $sql, $match) === 1) {
            $rows = [];
            foreach (['character_set_client' => 'utf8mb4', 'character_set_connection' => 'utf8mb4', 'character_set_database' => 'utf8mb4', 'collation_connection' => 'utf8mb4_unicode_ci', 'collation_database' => 'utf8mb4_0900_ai_ci', 'lower_case_table_names' => '0', 'sql_mode' => 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', 'time_zone' => 'SYSTEM', 'version' => '8.4.0'] as $variable => $value) {
                $rows[] = ['Variable_name' => $variable, 'Value' => $value];
            }
            return self::filter($rows, 'Variable_name', $match[1] ?? '', $match[2] ?? '', $sql);
        }
        throw new NotModelled("This statement is not modelled: {$sql}");
    }

    /** @return list<string> the columns, which there are without rows too */
    public static function listNames(string $sql, string $name): array
    {
        $isFull = preg_match('/^\s*show\s+(?:extended\s+)?full\b/i', $sql) === 1;
        return match (true) {
            preg_match('/^\s*show\s+(?:full\s+)?tables\b/i', $sql) === 1 => ["Tables_in_{$name}" . (preg_match('/\slike\s+\'((?:[^\'\\\\]|\\\\.|\'\')*)\'/i', $sql, $match) === 1 ? " ({$match[1]})" : ''), ...($isFull ? ['Table_type'] : [])],
            preg_match('/^\s*show\s+(?:extended\s+)?(?:index|indexes|keys)\b/i', $sql) === 1 => ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment', 'Index_comment', 'Visible', 'Expression'],
            preg_match('/^\s*show\s+create\b/i', $sql) === 1 => ['Table', 'Create Table'],
            preg_match('/^\s*show\s+table\s+status\b/i', $sql) === 1 => ['Name', 'Engine', 'Rows', 'Data_length', 'Index_length', 'Auto_increment', 'Collation', 'Comment'],
            preg_match('/^\s*show\s+(?:databases|schemas)\b/i', $sql) === 1 => ['Database'],
            preg_match('/^\s*show\s+warnings\b/i', $sql) === 1 => ['Level', 'Code', 'Message'],
            preg_match('/^\s*show\s+(?:session\s+|global\s+)?variables\b/i', $sql) === 1 => ['Variable_name', 'Value'],
            default => $isFull ? ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra', 'Privileges', 'Comment'] : ['Field', 'Type', 'Null', 'Key', 'Default', 'Extra'],
        };
    }

    /** @param array<int|string, mixed> $parameters by their place, or by their name with or without the colon */
    private static function bind(string $sql, array $parameters): string
    {
        if ($parameters === []) {
            return $sql;
        }
        $at = 0;
        $places = array_values(array_filter($parameters, is_int(...), ARRAY_FILTER_USE_KEY));
        return (string) preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"[^"]*"|`[^`]*`|\?|(?<![:\w]):(\w+)/', static function (array $match) use (&$at, $places, $parameters): string {
            $value = match (true) {
                $match[0] === '?' => $places[$at++] ?? null,
                isset($match[1]) => $parameters[$match[1]] ?? $parameters[$match[0]] ?? null,
                default => null,
            };
            return $value === null ? $match[0] : self::quote((string) $value);
        }, $sql);
    }

    private static function quote(string $text): string
    {
        return "'" . str_replace("'", "''", $text) . "'";
    }

    private static function need(Database $database, string $table): void
    {
        if (!isset($database->schema[$table])) {
            throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$table}' doesn't exist", '42S02');
        }
    }

    /**
     * @param \Closure(string): list<array<string, mixed>> $ask
     * @return list<array<string, mixed>>
     */
    private static function columns(Database $database, string $table, bool $isFull, \Closure $ask, string $schema): array
    {
        self::need($database, $table);
        $rows = $ask("select column_name as `Field`, column_type as `Type`, collation_name as `Collation`, is_nullable as `Null`, column_key as `Key`, column_default as `Default`, extra as `Extra`, column_comment as `Comment` from information_schema.columns where table_schema = {$schema} and table_name = " . self::quote($table) . ' order by ordinal_position');
        return array_map(static fn (array $row) => $isFull ? array_slice($row, 0, 7) + ['Privileges' => 'select,insert,update,references', 'Comment' => $row['Comment']] : array_diff_key($row, ['Collation' => 1, 'Comment' => 1]), $rows);
    }

    /**
     * What `like` and `where column = value` leave.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function filter(array $rows, string $column, string $like, string $where, string $sql): array
    {
        if ($like !== '') {
            $pattern = '';
            foreach (preg_split('/(\\\\.|[%_])/', str_replace("''", "'", $like), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $pattern .= $part === '%' ? '.*' : ($part === '_' ? '.' : preg_quote($part[0] === '\\' && strlen($part) === 2 ? $part[1] : $part, '~'));
            }
            return array_values(array_filter($rows, static fn (array $row) => preg_match("~^{$pattern}$~is", (string) $row[$column]) === 1));
        }
        foreach ($where === '' ? [] : (preg_split('/\s+and\s+/i', $where) ?: []) as $condition) {
            if (preg_match('/^[`"]?(\w+)[`"]?\s*(=|!=|<>)\s*(?:\'([^\']*)\'|"([^"]*)"|(\d+))$/', trim($condition), $match) !== 1) {
                throw new NotModelled("This condition is not modelled: {$sql}");
            }
            $value = ($match[3] ?? '') !== '' ? $match[3] : (($match[4] ?? '') !== '' ? $match[4] : $match[5] ?? '');
            $rows = array_values(array_filter($rows, static function (array $row) use ($match, $value): bool {
                $row = array_change_key_case($row);
                return (strcasecmp((string) ($row[strtolower($match[1])] ?? ''), $value) === 0) === ($match[2] === '=');
            }));
        }
        return $rows;
    }

    /** @param \Closure(string): list<array<string, mixed>> $ask */
    private static function create(Database $database, string $table, \Closure $ask, string $schema): string
    {
        $lines = [];
        foreach (self::columns($database, $table, true, $ask, $schema) as $column) {
            $column['Extra'] ??= '';
            $column['Comment'] ??= '';
            $isPlain = preg_match('/^(CURRENT_TIMESTAMP|NOW)\b/i', (string) $column['Default']) === 1;
            $lines[] = "`{$column['Field']}` {$column['Type']}" . ($column['Null'] === 'NO' ? ' NOT NULL' : '')
                . ($column['Default'] !== null ? ' DEFAULT ' . ($isPlain ? $column['Default'] : self::quote((string) $column['Default'])) : ($column['Null'] === 'YES' && preg_match('/text|blob|json/', $column['Type']) !== 1 ? ' DEFAULT NULL' : ''))
                . match (true) {
                    str_contains($column['Extra'], 'auto_increment') => ' AUTO_INCREMENT',
                    preg_match('/on update (\S+)/i', $column['Extra'], $match) === 1 => ' ON UPDATE ' . strtoupper($match[1]),
                    default => '',
                } . ($column['Comment'] === '' ? '' : ' COMMENT ' . self::quote($column['Comment']));
        }
        $keys = [];
        foreach ($ask("select index_name as `k`, non_unique as `n`, column_name as `c` from information_schema.statistics where table_schema = {$schema} and table_name = " . self::quote($table)) as $part) {
            $keys[$part['k']] = [(int) $part['n'], [...$keys[$part['k']][1] ?? [], "`{$part['c']}`"]];
        }
        uasort($keys, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        foreach ($keys as $key => [$isPlain, $columns]) {
            $lines[] = ($key === 'PRIMARY' ? 'PRIMARY KEY' : ($isPlain === 1 ? "KEY `{$key}`" : "UNIQUE KEY `{$key}`")) . ' (' . implode(',', $columns) . ')';
        }
        foreach ($ask("select u.constraint_name as `k`, u.column_name as `c`, u.referenced_table_name as `t`, u.referenced_column_name as `r`, d.delete_rule as `d` from information_schema.key_column_usage u join information_schema.referential_constraints d on d.constraint_name = u.constraint_name and d.table_name = u.table_name where u.table_schema = {$schema} and u.table_name = " . self::quote($table) . ' and u.referenced_table_name is not null') as $one) {
            $lines[] = "CONSTRAINT `{$one['k']}` FOREIGN KEY (`{$one['c']}`) REFERENCES `{$one['t']}` (`{$one['r']}`)" . ($one['d'] === 'NO ACTION' ? '' : " ON DELETE {$one['d']}");
        }
        return "CREATE TABLE `{$table}` (\n  " . implode(",\n  ", $lines) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=" . ($database->schema[$table]['shown']['collation'] ?? 'utf8mb4_unicode_ci');
    }
}
