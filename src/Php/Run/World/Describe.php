<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** Writes statements as SQL with their values in place. */
final class Describe
{
    /** Of a table with more columns than this, reports only show those that have a value. */
    public const int WIDE = 8;

    /** Of a statement that reads more tables than this together, reports only name the first ones. */
    private const int JOINS = 4;

    /** Whether the text is for the parser: nothing is left out. */
    private static bool $isExact = false;

    /** @param array<string, mixed> $s */
    public static function statement(array $s, bool $isExact = false): string
    {
        self::$isExact = $isExact;
        $where = ($s['where'] ?? null) === null ? '' : ' where ' . self::expression($s['where']);
        switch ($s['kind']) {
            case 'select':
                return self::select($s);
            case 'insert':
                if (isset($s['query']) && !self::$isExact) {
                    return "insert into {$s['table']} (" . implode(', ', $s['columns'] ?? []) . ') ' . self::select($s['query']);
                }
                $first = $s['rows'][0] ?? [];
                if (!self::$isExact && count($first) > self::WIDE) {
                    $isNull = static fn (string $column): bool => array_filter($s['rows'], static fn (array $row) => ($row[$column] ?? null) !== ['val', null]) === [];
                    $first = array_filter($first, static fn (mixed $_, string $column) => !$isNull($column), ARRAY_FILTER_USE_BOTH);
                    $s['rows'] = array_map(static fn (array $row) => array_intersect_key($row, $first), $s['rows']);
                }
                $rows = array_map(static fn (array $row) => '(' . implode(', ', array_map(self::expression(...), $row)) . ')', $s['rows']);
                return 'insert ' . (self::$isExact && ($s['conflict'] ?? null) === 'ignore' ? 'ignore ' : '') . "into {$s['table']} (" . implode(', ', array_keys($first)) . ') values ' . implode(', ', $rows) . match ($s['conflict'] ?? null) {
                    'ignore' => self::$isExact ? '' : ' unless it exists',
                    'update' => (self::$isExact ? ' on duplicate key update ' : ' or update ') . self::set($s['set']),
                    default => '',
                };
            case 'update':
                return "update {$s['table']} set " . self::set($s['set']) . $where . self::bounds($s);
            case 'delete':
                return "delete from {$s['table']}{$where}" . self::bounds($s);
        }
        return $s['kind'];
    }

    /** @param array<string, list<mixed>> $set */
    private static function set(array $set): string
    {
        $parts = [];
        foreach ($set as $column => $expression) {
            $parts[] = "{$column} = " . self::expression($expression);
        }
        return implode(', ', $parts);
    }

    /** @param array<string, mixed> $s */
    private static function select(array $s): string
    {
        $columns = array_map(static fn (array $column) => self::expression($column[0]) . ($column[1] === null ? '' : " as {$column[1]}"), $s['columns']);
        if (!self::$isExact && count($columns) > self::WIDE) {
            $columns = [...array_slice($columns, 0, 3), '... ' . (count($columns) - 3) . ' more'];
        }
        $text = 'select ' . (($s['distinct'] ?? false) ? 'distinct ' : '') . implode(', ', $columns);
        if ($s['from'] !== null) {
            $text .= ' from ' . self::table($s['from']);
        }
        $joins = $s['joins'] ?? [];
        $left = !self::$isExact && count($joins) > self::JOINS ? array_splice($joins, self::JOINS - 1) : [];
        foreach ($joins as [$type, $table, $on]) {
            $text .= ($type === 'inner' ? '' : " {$type}") . ' join ' . self::table($table) . ($on === null ? '' : ' on ' . self::expression($on));
        }
        $text .= $left === [] ? '' : ' join ... ' . count($left) . ' more tables';
        if (($s['where'] ?? null) !== null) {
            $text .= ' where ' . self::expression($s['where']);
        }
        if (($s['group'] ?? []) !== []) {
            $text .= ' group by ' . implode(', ', array_map(self::expression(...), $s['group']));
        }
        if (($s['having'] ?? null) !== null) {
            $text .= ' having ' . self::expression($s['having']);
        }
        return $text . self::bounds($s) . match ($s['lock'] ?? null) {
            'update' => ' for update',
            'update skip' => ' for update skip locked',
            'update nowait' => ' for update nowait',
            'share' => ' for share',
            default => '',
        };
    }

    /** @param array{string|array<string, mixed>, string} $table */
    private static function table(array $table): string
    {
        if (is_array($table[0])) {
            return '(' . self::select($table[0]) . ") {$table[1]}";
        }
        return $table[0] === $table[1] ? $table[0] : "{$table[0]} {$table[1]}";
    }

    /** @param array<string, mixed> $s */
    private static function bounds(array $s): string
    {
        $text = '';
        if (($s['order'] ?? []) !== []) {
            $text .= ' order by ' . implode(', ', array_map(static fn (array $item) => self::expression($item[0]) . ($item[1] === 'desc' ? ' desc' : ''), $s['order']));
        }
        foreach (['limit', 'offset'] as $bound) {
            if (($s[$bound] ?? null) !== null) {
                $text .= " {$bound} " . self::expression($s[$bound]);
            }
        }
        return $text;
    }

    /** @param list<mixed> $e */
    public static function expression(array $e): string
    {
        $show = static function (mixed $value): string {
            if (is_array($value)) {
                return (string) json_encode($value);
            }
            return match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                is_string($value) && self::$isExact => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'",
                is_string($value) => "'" . (strlen($value) > 60 ? substr($value, 0, 57) . '...' : $value) . "'",
                default => (string) $value,
            };
        };
        $inner = static fn (array $part) => in_array($part[0], ['and', 'or'], true) ? '(' . self::expression($part) . ')' : self::expression($part);
        return match ($e[0]) {
            'val' => $show($e[1]),
            'list' => implode(', ', array_map($show, $e[1])),
            'col' => $e[1],
            '*' => isset($e[1]) ? "{$e[1]}.*" : '*',
            'and' => self::expression($e[1]) . ' and ' . $inner($e[2]),
            'or' => $inner($e[1]) . ' or ' . $inner($e[2]),
            'not' => $e[1][0] === 'null' ? self::expression($e[1][1]) . ' is not null' : 'not (' . self::expression($e[1]) . ')',
            'null' => self::expression($e[1]) . ' is null',
            'op' => $inner($e[2]) . " {$e[1]} " . $inner($e[3]),
            'in' => self::expression($e[1]) . ' in (' . (isset($e[2]['columns']) ? self::select($e[2]) : implode(', ', array_map(self::expression(...), $e[2]))) . ')',
            'like' => self::expression($e[1]) . ' like ' . self::expression($e[2]) . (isset($e[3]) ? " escape '{$e[3]}'" : ''),
            'collate' => $e[2] ? 'binary ' . $inner($e[1]) : $inner($e[1]) . ' collate utf8mb4_0900_ai_ci',
            'fn' => $e[1] . '(' . (($e[3] ?? false) ? 'distinct ' : '') . implode(', ', array_map(self::expression(...), $e[2])) . ')',
            'case' => 'case' . ($e[1] === null ? '' : ' ' . self::expression($e[1])) . implode('', array_map(static fn (array $arm) => ' when ' . self::expression($arm[0]) . ' then ' . self::expression($arm[1]), $e[2])) . ($e[3] === null ? '' : ' else ' . self::expression($e[3])) . ' end',
            'sub' => '(' . self::select($e[1]) . ')',
            'exists' => 'exists (' . self::select($e[1]) . ')',
            default => '?',
        };
    }
}
