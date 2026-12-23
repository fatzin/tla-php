<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * What a database says of its own tables: information_schema, and the part of pg_catalog that frameworks read.
 * The tables of it are made from the schema for each question, which is then one more SELECT.
 */
final class Catalog
{
    /** Whether a query asks about the tables, and not about what is in them. */
    public static function isAbout(string $sql): bool
    {
        return preg_match('/^\s*(?:select|with)\b/i', $sql) === 1 && preg_match('/\binformation_schema\s*[.`"]|\bpg_(?:catalog|class|namespace|attribute|type|attrdef|collation|index|indexes|tables|views|am|constraint|depend|sequences?)\b/i', $sql) === 1;
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @param string $name what the connection calls its database
     * @return list<array<string, mixed>>
     */
    public static function read(Database $database, string $sql, array $parameters, string $name): array
    {
        $isPostgres = $database instanceof PostgresDatabase;
        $catalog = $isPostgres ? new PostgresDatabase() : new Database();
        foreach ($isPostgres ? self::ofPostgres($database, $name) : self::ofMySql($database, $name) as $table => [$columns, $rows]) {
            $catalog->declare($table, array_fill_keys($columns, ['type' => 'string', 'unsigned' => false, 'scale' => 0, 'nullable' => true, 'default' => null]), null);
            foreach ($rows as $index => $row) {
                $catalog->state['tables'][$table][$index + 1] = array_combine($columns, $row);
            }
            foreach ($columns as $at => $column) {
                if ($rows !== [] && array_filter($rows, static fn (array $row) => !is_int($row[$at]) && $row[$at] !== null) === []) {
                    $catalog->schema[$table]['columns'][$column]['type'] = 'int';
                }
            }
        }
        $sql = self::translate($sql, $isPostgres, $name);
        $rows = $catalog->run(1, Sql::parse($sql, $parameters));
        if ($isPostgres) {
            return $rows;
        }
        // MySQL writes the names of these columns in capitals, unless the query names them.
        $known = array_merge([], ...array_map(static fn (array $schema) => array_keys($schema['columns']), array_values($catalog->schema)));
        return array_map(static function (array $row) use ($known, $sql): array {
            $shown = [];
            foreach ($row as $column => $value) {
                $isNamed = !in_array($column, $known, true) || preg_match('/\bas\s+[`"\']?' . preg_quote((string) $column, '/') . '\b/i', $sql) === 1;
                $shown[$isNamed ? $column : strtoupper((string) $column)] = $value;
            }
            return $shown;
        }, $rows);
    }

    /** The query with what the parser lacks written in another way. */
    private static function translate(string $sql, bool $isPostgres, string $name): string
    {
        $quoted = "'" . str_replace("'", "''", $name) . "'";
        $parts = preg_split("/('(?:[^'\\\\]|''|\\\\.)*'|\"[^\"]*\"|`[^`]*`)/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $isTable = in_array(strtolower(substr($part, 1, -1)), ['information_schema', 'tables', 'columns', 'statistics', 'views', 'schemata', 'key_column_usage', 'referential_constraints', 'table_constraints', 'check_constraints'], true);
                $isColumn = !$isPostgres && preg_match('/^`[A-Z_]+`$/', $part) === 1 && preg_match('/\bas\s*$/i', $parts[$index - 1]) !== 1;
                $parts[$index] = $isColumn || $part[0] !== "'" && $isTable && preg_match('/(?:from|join|\.)\s*$/i', $parts[$index - 1]) === 1 ? strtolower($part) : $part;
                continue;
            }
            $part = $isPostgres ? $part : (string) preg_replace('/\b(?:schema|database)\s*\(\s*\)/i', $quoted, (string) preg_replace_callback('/(?<!:):\w+|[^:]+|:/', static fn (array $match) => $match[0][0] === ':' ? $match[0] : strtolower($match[0]), $part));
            $parts[$index] = $isPostgres ? (string) preg_replace(['/\bcurrent_database\s*\(\s*\)/i', '/::reg(?:class|proc|type)\b/i'], [$quoted, ''], $part) : $part;
        }
        $sql = implode('', $parts);
        if (!$isPostgres) {
            return (string) preg_replace('/((?:`?\w+`?\.)?`?non_unique`?)\s*\^\s*1\b/i', '1 - $1', $sql);
        }
        return (string) preg_replace([
            '/\bformat_type\s*\(\s*(\w+)\.atttypid\s*,\s*\1\.atttypmod\s*\)/i',
            '/\bpg_get_expr\s*\(\s*((?:\w+\.)?adbin)\s*,[^)]*\)/i',
            '/\b(?:col_description|obj_description|shobj_description)\s*\([^)]*\)/i',
            '/\bpg_(?:total_)?relation_size\s*\([^)]*\)/i',
            '/\bjoin\s+lateral\s+unnest\s*\(\s*(\w+)\.indkey\s*\)\s*with\s+ordinality\s+as\s+(\w+)\s*\(\s*num\s*,\s*ord\s*\)\s+on\s+true/i',
            '/\bjoin\s+lateral\s+unnest\s*\(\s*(\w+)\.conkey\s*\)\s*with\s+ordinality\s+as\s+(\w+)\s*\(\s*num\s*,\s*ord\s*\)\s+on\s+true/i',
            '/\b\w+\.confkey\s*\[\s*(\w+)\.ord\s*\]/i',
        ], [
            '$1.type_text',
            '$1',
            'null',
            '16384',
            'join index_columns $2 on $2.indexrelid = $1.indexrelid',
            'join constraint_columns $2 on $2.conoid = $1.oid',
            '$1.fnum',
        ], $sql);
    }

    /** @return array<string, array{list<string>, list<list<mixed>>}> the columns and rows of each table */
    private static function ofMySql(Database $database, string $name): array
    {
        $tables = $columns = $statistics = $usage = $references = $constraints = [];
        foreach ($database->schema as $table => $schema) {
            $table = (string) $table;
            $tables[] = [$name, $table, 'BASE TABLE', 'InnoDB', count($database->getCommitted($table)), 16384, 0, $schema['shown']['collation'] ?? 'utf8mb4_unicode_ci', $schema['shown']['comment'] ?? '', $database->state['next'][$table] ?? null];
            $keys = [];
            foreach (self::getKeys($table, $schema) as $key => [$kind, $of]) {
                $kind === 'foreign' || $keys[$key] = [$kind, $of];
            }
            foreach (self::getKeys($table, $schema) as $key => [$kind, $of]) {
                // InnoDB makes an index for a foreign key when no other one begins with its column.
                if ($kind === 'foreign' && array_filter($keys, static fn (array $other) => $other[1][0] === $of[0]) === []) {
                    $keys[$key] = ['index', [$of[0]]];
                }
            }
            $position = 0;
            foreach ($schema['columns'] ?? [] as $column => $about) {
                $shown = self::show((string) $column, $about, $schema['id'] === $column);
                $isIn = static fn (string $wanted) => array_filter($keys, static fn (array $key) => $key[0] === $wanted && $key[1][0] === (string) $column) !== [];
                $key = array_filter($keys, static fn (array $key) => $key[0] === 'primary' && in_array((string) $column, $key[1], true)) !== [] ? 'PRI' : ($isIn('unique') ? (array_filter($keys, static fn (array $key) => $key === ['unique', [(string) $column]]) !== [] ? 'UNI' : 'MUL') : ($isIn('index') ? 'MUL' : ''));
                $isText = $about['type'] === 'string' && preg_match('/char|text|enum|set/', $shown['name']) === 1;
                $columns[] = [$name, $table, (string) $column, ++$position, $shown['default'], $about['nullable'] ?? true ? 'YES' : 'NO', $shown['name'], $isText ? $shown['length'] : null, $about['type'] === 'decimal' ? $about['size'] ?? 10 : null, $about['type'] === 'decimal' ? $about['scale'] : null, $isText ? 'utf8mb4' : null, $isText ? $about['shown']['collation'] ?? $schema['shown']['collation'] ?? 'utf8mb4_unicode_ci' : null, $shown['type'], $key, $shown['extra'], $about['shown']['comment'] ?? '', ''];
            }
            foreach ($keys as $key => [$kind, $of]) {
                foreach ($of as $at => $column) {
                    $statistics[] = [$name, $table, $kind === 'index' ? 1 : 0, (string) $key, $at + 1, $column, 'A', $schema['columns'][$column]['nullable'] ?? true ? 'YES' : '', 'BTREE', null];
                    $kind === 'index' || $usage[] = [$name, (string) $key, $name, $table, $column, $at + 1, null, null, null, null];
                }
                $kind === 'index' || $constraints[] = [$name, (string) $key, $name, $table, $kind === 'primary' ? 'PRIMARY KEY' : 'UNIQUE'];
            }
            foreach (self::getKeys($table, $schema) as $key => [$kind, $of]) {
                foreach ($kind === 'foreign' ? $schema['foreign'] : [] as $foreign) {
                    if ($foreign['column'] === $of[0] && $foreign['table'] === $of[1]) {
                        $usage[] = [$name, (string) $key, $name, $table, $foreign['column'], 1, 1, $name, $foreign['table'], $foreign['on']];
                        $references[] = [$name, (string) $key, 'PRIMARY', 'NO ACTION', strtoupper($foreign['delete'] ?? 'no action'), $table, $foreign['table']];
                        $constraints[] = [$name, (string) $key, $name, $table, 'FOREIGN KEY'];
                        break;
                    }
                }
            }
        }
        usort($tables, static fn (array $a, array $b) => $a[1] <=> $b[1]);
        $known = [
            'information_schema.schemata' => [['schema_name', 'default_character_set_name', 'default_collation_name'], [['information_schema', 'utf8mb3', 'utf8mb3_general_ci'], [$name, 'utf8mb4', 'utf8mb4_0900_ai_ci']]],
            'information_schema.tables' => [['table_schema', 'table_name', 'table_type', 'engine', 'table_rows', 'data_length', 'index_length', 'table_collation', 'table_comment', 'auto_increment'], $tables],
            'information_schema.views' => [['table_schema', 'table_name', 'view_definition'], []],
            'information_schema.columns' => [['table_schema', 'table_name', 'column_name', 'ordinal_position', 'column_default', 'is_nullable', 'data_type', 'character_maximum_length', 'numeric_precision', 'numeric_scale', 'character_set_name', 'collation_name', 'column_type', 'column_key', 'extra', 'column_comment', 'generation_expression'], $columns],
            'information_schema.statistics' => [['table_schema', 'table_name', 'non_unique', 'index_name', 'seq_in_index', 'column_name', 'collation', 'nullable', 'index_type', 'sub_part'], $statistics],
            'information_schema.key_column_usage' => [['constraint_schema', 'constraint_name', 'table_schema', 'table_name', 'column_name', 'ordinal_position', 'position_in_unique_constraint', 'referenced_table_schema', 'referenced_table_name', 'referenced_column_name'], $usage],
            'information_schema.referential_constraints' => [['constraint_schema', 'constraint_name', 'unique_constraint_name', 'update_rule', 'delete_rule', 'table_name', 'referenced_table_name'], $references],
            'information_schema.table_constraints' => [['constraint_schema', 'constraint_name', 'table_schema', 'table_name', 'constraint_type'], $constraints],
            // Checks are not modelled, which a note says where the table is read
            'information_schema.check_constraints' => [['constraint_catalog', 'constraint_schema', 'constraint_name', 'check_clause'], []],
        ];
        // What is the same in every row, or what the tables here do not say.
        $same = [
            'schemata' => ['catalog_name' => 'def', 'sql_path' => null, 'default_encryption' => 'NO'],
            'tables' => ['table_catalog' => 'def', 'version' => 10, 'row_format' => 'Dynamic', 'avg_row_length' => 0, 'max_data_length' => 0, 'data_free' => 0, 'create_time' => '2024-01-01 00:00:00', 'update_time' => null, 'check_time' => null, 'checksum' => null, 'create_options' => ''],
            'views' => ['table_catalog' => 'def'],
            'columns' => ['table_catalog' => 'def', 'datetime_precision' => static fn (array $row) => preg_match('/^(?:datetime|timestamp|time)(?:\((\d)\))?/', $row['column_type'], $match) === 1 ? (int) ($match[1] ?? 0) : null, 'character_octet_length' => static fn (array $row) => $row['character_maximum_length'] === null ? null : min(4294967295, $row['character_maximum_length'] * (preg_match('/text/', $row['column_type']) === 1 ? 1 : 4)), 'privileges' => 'select,insert,update,references', 'srs_id' => null],
            'statistics' => ['table_catalog' => 'def', 'index_schema' => $name, 'cardinality' => 0, 'packed' => null, 'comment' => '', 'index_comment' => '', 'is_visible' => 'YES', 'expression' => null],
            'key_column_usage' => ['constraint_catalog' => 'def', 'table_catalog' => 'def'],
            'referential_constraints' => ['constraint_catalog' => 'def', 'unique_constraint_catalog' => 'def', 'unique_constraint_schema' => $name, 'match_option' => 'NONE'],
            'table_constraints' => ['constraint_catalog' => 'def', 'enforced' => 'YES'],
        ];
        foreach ($known as $table => [$names, $rows]) {
            $more = $same[substr($table, 19)] ?? [];
            $known[$table] = [[...$names, ...array_keys($more)], array_map(static function (array $row) use ($names, $more): array {
                $about = array_combine($names, $row);
                return [...$row, ...array_map(static fn (mixed $value) => $value instanceof \Closure ? $value($about) : $value, array_values($more))];
            }, $rows)];
        }
        return $known;
    }

    /** @return array<string, array{list<string>, list<list<mixed>>}> the columns and rows of each table */
    private static function ofPostgres(Database $database, string $name): array
    {
        $classes = $attributes = $types = $defaults = $indexes = $indexed = $constraints = $constrained = [];
        $tables = $columns = $named = $listed = [];
        [$oid, $oids] = [16384, []];
        foreach ($database->schema as $table => $_) {
            $oids[$table] = $oid++;
        }
        foreach ($database->schema as $table => $schema) {
            $table = (string) $table;
            $classes[] = [$oids[$table], $table, 2200, 'r', 2];
            $named[] = ['public', $table, 'app'];
            $tables[] = [$name, 'public', $table, 'BASE TABLE'];
            $numbers = [];
            foreach ($schema['columns'] ?? [] as $column => $about) {
                $numbers[$column] = $number = count($numbers) + 1;
                $shown = self::show((string) $column, $about, false);
                $type = ['int' => 'int4', 'integer' => 'int4', 'bigint' => 'int8', 'smallint' => 'int2', 'tinyint' => 'int2', 'boolean' => 'bool', 'char' => 'bpchar', 'decimal' => 'numeric', 'double' => 'float8', 'real' => 'float4', 'datetime' => 'timestamp', 'serial' => 'int4', 'bigserial' => 'int8', 'character' => 'bpchar'][$shown['name']] ?? $shown['name'];
                $long = ['int4' => 'integer', 'int8' => 'bigint', 'int2' => 'smallint', 'bool' => 'boolean', 'bpchar' => 'character', 'varchar' => 'character varying', 'float8' => 'double precision', 'float4' => 'real', 'timestamp' => 'timestamp without time zone', 'timestamptz' => 'timestamp with time zone', 'time' => 'time without time zone'][$type] ?? $type;
                $sizes = preg_match('/\(([\d,]+)\)/', $shown['type'], $match) === 1 ? $match[1] : null;
                $text = $sizes === null ? $long : (str_starts_with($type, 'timestamp') || $type === 'time' ? preg_replace('/^(timestamp|time)/', "$1({$sizes})", $long) : "{$long}({$sizes})");
                $types[$type] ??= [10_000 + crc32($type) % 6_000, $type, 11, 'b', 0, 0];
                $default = str_contains($shown['name'], 'serial') ? "nextval('{$table}_{$column}_seq'::regclass)" : $shown['default'];
                $isText = in_array($type, ['varchar', 'text', 'bpchar'], true);
                $default = $default !== null && ($about['shown']['isTextDefault'] ?? false) ? "'{$default}'::{$long}" : $default;
                $attributes[] = [$oids[$table], (string) $column, $number, $types[$type][0], $text, $about['nullable'] ?? true ? 0 : 1, '', '', 0, $isText ? 100 : 0, $default === null ? 0 : 1];
                $default === null || $defaults[] = [$oids[$table], $number, $default];
                $columns[] = [$name, 'public', $table, (string) $column, $number, $default, $about['nullable'] ?? true ? 'YES' : 'NO', $long, $type, $isText && $sizes !== null ? (int) $sizes : null, $type === 'numeric' ? $about['size'] ?? null : null, $type === 'numeric' ? $about['scale'] : null, 'NO'];
            }
            foreach (self::getKeys($table, $schema) as $key => [$kind, $of]) {
                $key = $kind === 'primary' ? "{$table}_pkey" : (string) $key;
                if ($kind !== 'foreign') {
                    $classes[] = [++$oid, $key, 2200, 'i', 403];
                    $indexes[] = [$oid, $oids[$table], $kind === 'index' ? 0 : 1, $kind === 'primary' ? 1 : 0];
                    $listed[] = ['public', $table, $key, 'CREATE ' . ($kind === 'index' ? '' : 'UNIQUE ') . "INDEX {$key} ON public.{$table} USING btree (" . implode(', ', $of) . ')'];
                    foreach ($of as $at => $column) {
                        $indexed[] = [$oid, $numbers[$column] ?? 0, $at + 1];
                    }
                    continue;
                }
                foreach ($schema['foreign'] as $foreign) {
                    if ($foreign['column'] === $of[0] && $foreign['table'] === $of[1]) {
                        $constraints[] = [++$oid, $key, 'f', $oids[$table], $oids[$foreign['table']] ?? 0, 'a', ['cascade' => 'c', 'set null' => 'n', 'restrict' => 'r', 'set default' => 'd'][$foreign['delete'] ?? ''] ?? 'a'];
                        $constrained[] = [$oid, $numbers[$foreign['column']] ?? 0, 1, (int) array_search($foreign['on'], array_map(strval(...), array_keys($database->schema[$foreign['table']]['columns'] ?? [])), true) + 1];
                        break;
                    }
                }
            }
        }
        return [
            'pg_namespace' => [['oid', 'nspname'], [[11, 'pg_catalog'], [2200, 'public'], [13000, 'information_schema']]],
            'pg_class' => [['oid', 'relname', 'relnamespace', 'relkind', 'relam'], $classes],
            'pg_attribute' => [['attrelid', 'attname', 'attnum', 'atttypid', 'type_text', 'attnotnull', 'attgenerated', 'attidentity', 'attisdropped', 'attcollation', 'atthasdef'], $attributes],
            'pg_type' => [['oid', 'typname', 'typnamespace', 'typtype', 'typrelid', 'typelem'], array_values($types)],
            'pg_attrdef' => [['adrelid', 'adnum', 'adbin'], $defaults],
            'pg_collation' => [['oid', 'collname', 'collcollate'], [[100, 'default', null]]],
            'pg_am' => [['oid', 'amname'], [[2, 'heap'], [403, 'btree']]],
            'pg_index' => [['indexrelid', 'indrelid', 'indisunique', 'indisprimary'], $indexes],
            'index_columns' => [['indexrelid', 'num', 'ord'], $indexed],
            'pg_constraint' => [['oid', 'conname', 'contype', 'conrelid', 'confrelid', 'confupdtype', 'confdeltype'], $constraints],
            'constraint_columns' => [['conoid', 'num', 'ord', 'fnum'], $constrained],
            'pg_depend' => [['objid', 'deptype'], []],
            'pg_tables' => [['schemaname', 'tablename', 'tableowner'], $named],
            'pg_indexes' => [['schemaname', 'tablename', 'indexname', 'indexdef'], $listed],
            'pg_views' => [['schemaname', 'viewname', 'definition'], []],
            'information_schema.schemata' => [['catalog_name', 'schema_name'], [[$name, 'information_schema'], [$name, 'pg_catalog'], [$name, 'public']]],
            'information_schema.tables' => [['table_catalog', 'table_schema', 'table_name', 'table_type'], $tables],
            'information_schema.views' => [['table_catalog', 'table_schema', 'table_name', 'view_definition'], []],
            'information_schema.check_constraints' => [['constraint_catalog', 'constraint_schema', 'constraint_name', 'check_clause'], []],
            'information_schema.columns' => [['table_catalog', 'table_schema', 'table_name', 'column_name', 'ordinal_position', 'column_default', 'is_nullable', 'data_type', 'udt_name', 'character_maximum_length', 'numeric_precision', 'numeric_scale', 'is_identity'], $columns],
        ];
    }

    /**
     * What a client of MySQL is told of a column of a result, as PDOStatement::getColumnMeta() has it.
     *
     * @param array{name: string, alias: ?string, table: ?string, column: ?string, isCount: bool, isOptional: bool} $origin
     * @return array<string, mixed>|string the name of the column when that is not known
     */
    public static function describe(Database $database, array $origin): array|string
    {
        if ($origin['isCount']) {
            return ['native_type' => 'LONGLONG', 'pdo_type' => 1, 'flags' => ['not_null'], 'table' => '', 'name' => $origin['name'], 'len' => 21, 'precision' => 0];
        }
        $row = null;
        [$names, $rows] = $origin['table'] === null ? [[], []] : self::ofMySql($database, 'app')['information_schema.columns'];
        foreach ($rows as $values) {
            $row ??= $values[1] === $origin['table'] && $values[2] === $origin['column'] ? array_combine($names, $values) : null;
        }
        if ($row === null) {
            return $origin['name'];
        }
        $isUnsigned = str_contains($row['column_type'], 'unsigned');
        $length = (int) $row['character_maximum_length'];
        preg_match('/\((\d+)(?:,(\d+))?\)/', $row['column_type'], $size);
        [$native, $kind, $shown, $precision] = match ($row['data_type']) {
            'tinyint' => ['TINY', 1, $row['column_type'] === 'tinyint(1)' ? 1 : ($isUnsigned ? 3 : 4), 0],
            'smallint' => ['SHORT', 1, $isUnsigned ? 5 : 6, 0],
            'mediumint' => ['INT24', 1, $isUnsigned ? 8 : 9, 0],
            'int' => ['LONG', 1, $isUnsigned ? 10 : 11, 0],
            'bigint' => ['LONGLONG', 1, 20, 0],
            'year' => ['YEAR', 1, 4, 0],
            'decimal' => ['NEWDECIMAL', 2, $row['numeric_precision'] + ($isUnsigned ? 0 : 1) + ($row['numeric_scale'] > 0 ? 1 : 0), $row['numeric_scale']],
            'double' => ['DOUBLE', 2, (int) ($size[1] ?? 22), (int) ($size[2] ?? 31)],
            'float' => ['FLOAT', 2, (int) ($size[1] ?? 12), (int) ($size[2] ?? 31)],
            'varchar' => ['VAR_STRING', 2, $length * 4, 0],
            'char', 'enum' => ['STRING', 2, $length * 4, 0],
            'varbinary' => ['VAR_STRING', 2, (int) ($size[1] ?? 1), 0],
            'binary' => ['STRING', 2, (int) ($size[1] ?? 1), 0],
            'tinytext' => ['BLOB', 2, 1_020, 0],
            'text' => ['BLOB', 2, 262_140, 0],
            'mediumtext' => ['BLOB', 2, 67_108_860, 0],
            'longtext' => ['BLOB', 2, 4_294_967_295, 0],
            'json' => ['JSON', 2, 4_294_967_295, 0],
            'tinyblob' => ['BLOB', 2, 255, 0],
            'blob' => ['BLOB', 2, 65_535, 0],
            'mediumblob' => ['BLOB', 2, 16_777_215, 0],
            'longblob' => ['BLOB', 2, 4_294_967_295, 0],
            'date' => ['DATE', 2, 10, 0],
            'datetime', 'timestamp' => [strtoupper($row['data_type']), 2, 19 + (($size[1] ?? 0) > 0 ? $size[1] + 1 : 0), (int) ($size[1] ?? 0)],
            'time' => ['TIME', 2, 10 + (($size[1] ?? 0) > 0 ? $size[1] + 1 : 0), (int) ($size[1] ?? 0)],
            default => [null, 0, 0, 0],
        };
        if ($native === null) {
            return $origin['name'];
        }
        $flags = array_keys(array_filter([
            'not_null' => $row['is_nullable'] === 'NO' && !$origin['isOptional'],
            'primary_key' => $row['column_key'] === 'PRI',
            'multiple_key' => $row['column_key'] === 'MUL',
            'unique_key' => $row['column_key'] === 'UNI',
            'blob' => $native === 'BLOB' || $native === 'JSON',
        ]));
        return ['native_type' => $native, 'pdo_type' => $kind, 'flags' => $flags, 'table' => $origin['alias'], 'name' => $origin['name'], 'len' => $shown, 'precision' => $precision];
    }

    /**
     * The keys of a table by name. One declared without DDL has the names that MySQL would give.
     *
     * @param array<string, mixed> $schema
     * @return array<string, array{string, list<string>}>
     */
    private static function getKeys(string $table, array $schema): array
    {
        if (isset($schema['names'])) {
            return $schema['names'];
        }
        $keys = $schema['id'] === null ? [] : ['PRIMARY' => ['primary', [$schema['id']]]];
        foreach ($schema['unique'] as $columns) {
            $keys[$columns[0]] = ['unique', $columns];
        }
        foreach ($schema['foreign'] as $index => $foreign) {
            $keys["{$table}_ibfk_" . ($index + 1)] = ['foreign', [$foreign['column'], $foreign['table']]];
        }
        return $keys;
    }

    /**
     * How a column was declared; for one that no DDL made, how its kind would be.
     *
     * @param array<string, mixed> $column
     * @return array{name: string, type: string, default: ?string, extra: string, length: ?int}
     */
    private static function show(string $name, array $column, bool $isKey): array
    {
        $shown = $column['shown'] ?? [];
        $size = $column['size'] ?? null;
        $type = $shown['name'] ?? match ($column['type']) {
            'int' => [1 => 'tinyint', 2 => 'smallint', 3 => 'mediumint', 4 => 'int'][$size ?? 8] ?? 'bigint',
            'string' => $size === null ? 'longtext' : 'varchar',
            'float' => 'double',
            default => (string) $column['type'],
        };
        $written = $shown['type'] ?? match ($type) {
            'varchar' => "varchar({$size})",
            'decimal' => 'decimal(' . ($size ?? 10) . ",{$column['scale']})",
            default => $type,
        };
        $default = $shown['default'] ?? (is_scalar($column['default'] ?? null) ? (string) $column['default'] : ($column['default'] === ['now'] ? 'CURRENT_TIMESTAMP' : null));
        if ($column['type'] === 'decimal' && is_numeric($default)) {
            $default = number_format((float) $default, $column['scale'], '.', '');
        }
        return [
            'name' => $type,
            'type' => $written . (($column['unsigned'] ?? false) ? ' unsigned' : ''),
            'default' => $default,
            'extra' => trim(($shown['extra'] ?? '') . ($column['default'] === ['now'] ? ' DEFAULT_GENERATED' : '')),
            'length' => ['tinytext' => 255, 'text' => 65_535, 'mediumtext' => 16_777_215, 'longtext' => 4_294_967_295][$type] ?? (isset($column['allowed']) ? max([0, ...array_map(strlen(...), $column['allowed'])]) : $size),
        ];
    }
}
