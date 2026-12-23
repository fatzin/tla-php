<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Looks up the columns that a statement names, as a database does before it reads a row:
 * one that does not exist is an error even when the table is empty.
 */
final class Names
{
    /** Whether a query that MySQL refuses in its default mode only is an error, and not a note. */
    private static bool $isStrict = true;

    /**
     * @param array<string, mixed> $statement
     * @param array<string, array<string, mixed>> $schema
     */
    public static function check(array $statement, array $schema, bool $isStrict = true): void
    {
        self::$isStrict = $isStrict;
        foreach ($statement['changes'] ?? [] as $change) {
            self::check($change, $schema, $isStrict);
        }
        if ($statement['kind'] === 'select') {
            self::checkSelect($statement, [], $schema);
            return;
        }
        $table = $statement['table'];
        if (!isset($schema[$table])) {
            return;
        }
        $columns = $schema[$table]['columns'];
        $source = ['from' => [$table, $statement['alias'] ?? $table], 'joins' => $statement['joins'] ?? []];
        foreach ($source['joins'] as [, [$other]]) {
            if (is_array($other)) {
                self::checkSelect($other, [], $schema);
            } elseif (!isset($schema[$other])) {
                // The database says so when it reads the table.
                return;
            }
        }
        $scopes = [['tables' => self::getTables($source, $schema), 'chosen' => []]];
        foreach ($source['joins'] as [, , $on]) {
            self::checkExpression($on, $scopes, 'on clause', $schema);
        }
        foreach ($statement['set'] ?? [] as $name => $expression) {
            if ($columns !== null && !isset($columns[$name])) {
                throw self::isUnknown((string) $name, 'field list');
            }
            // The row that was not inserted is named by `excluded` only.
            self::checkExpression($expression, $statement['kind'] === 'insert' ? [...$scopes, ['tables' => ['excluded' => $columns], 'chosen' => []]] : $scopes, 'field list', $schema);
        }
        self::checkExpression($statement['where'] ?? null, $scopes, 'where clause', $schema);
        foreach ($statement['order'] ?? [] as [$expression]) {
            self::checkExpression($expression, $scopes, 'order clause', $schema);
        }
    }

    /**
     * What a name or a number in ORDER BY or GROUP BY stands for: there a column that the query selects can be named too, or counted.
     *
     * @param list<mixed> $expression
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     * @return list<mixed>
     */
    public static function resolve(array $expression, array $query, array $schema, bool $prefersTables): array
    {
        if ($expression[0] === 'val' && is_int($expression[1])) {
            return self::getSelected($query, $schema)[$expression[1] - 1] ?? throw self::isUnknown((string) $expression[1], $prefersTables ? 'group statement' : 'order clause');
        }
        if ($expression[0] !== 'col' || str_contains($expression[1], '.')) {
            return $expression;
        }
        if ($prefersTables) {
            $found = 0;
            foreach (self::getTables($query, $schema) as $columns) {
                $found += $columns === null || isset($columns[$expression[1]]) ? 1 : 0;
            }
            if ($found === 1) {
                return $expression;
            }
        }
        foreach ($query['columns'] as [$chosen, $alias]) {
            if (self::nameOf($chosen, $alias) === $expression[1]) {
                return $chosen;
            }
        }
        return $expression;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<array{tables: array<string, array<string, mixed>|null>, chosen: array<string, true>}> $outer
     * @param array<string, array<string, mixed>> $schema
     */
    private static function checkSelect(array $query, array $outer, array $schema): void
    {
        foreach ([$query['from'] ?? null, ...array_column($query['joins'] ?? [], 1)] as $from) {
            if (is_array($from[0] ?? null)) {
                self::checkSelect($from[0], [], $schema);
            }
        }
        $tables = self::getTables($query, $schema);
        $scopes = [['tables' => $tables, 'chosen' => []], ...$outer];
        $chosen = [];
        foreach ($query['columns'] as [$expression, $alias]) {
            self::checkExpression($expression, $scopes, 'field list', $schema);
            $name = self::nameOf($expression, $alias);
            if ($name !== null) {
                $chosen[$name] = true;
            }
        }
        foreach ($query['joins'] ?? [] as [, , $on]) {
            self::checkExpression($on, $scopes, 'on clause', $schema);
        }
        self::checkExpression($query['where'] ?? null, $scopes, 'where clause', $schema);
        $scopes[0]['chosen'] = $chosen;
        foreach ($query['group'] ?? [] as $expression) {
            self::checkExpression($expression, $scopes, 'group statement', $schema);
            self::resolve($expression, $query, $schema, true);
        }
        self::checkExpression($query['having'] ?? null, $scopes, 'having clause', $schema);
        foreach ($query['order'] ?? [] as [$expression]) {
            self::checkExpression($expression, $scopes, 'order clause', $schema);
            self::resolve($expression, $query, $schema, false);
        }
        $failure = Grouping::check($query, $schema, Database::isGrouped($query));
        if ($failure !== null) {
            self::$isStrict ? throw $failure : Database::$notes['A query takes a value of any row of its group, which MySQL refuses in its default mode: ' . substr($failure->getMessage(), (int) strpos($failure->getMessage(), ': ') + 2)] = true;
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     * @return list<list<mixed>> the expressions of its columns, with those of a `*`
     */
    private static function getSelected(array $query, array $schema): array
    {
        $all = [];
        foreach ($query['columns'] as [$expression]) {
            if ($expression[0] !== '*') {
                $all[] = $expression;
                continue;
            }
            foreach (self::getTables($query, $schema) as $alias => $columns) {
                if (($expression[1] ?? $alias) === $alias) {
                    foreach (array_keys($columns ?? throw new NotModelled('A number in ORDER BY or GROUP BY needs the columns of every table to be known')) as $name) {
                        $all[] = ['col', "{$alias}.{$name}"];
                    }
                }
            }
        }
        return $all;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, array<string, mixed>|null> the columns by the name of the table in the query, where they are known
     */
    public static function getTables(array $query, array $schema): array
    {
        $tables = [];
        foreach ([$query['from'] ?? null, ...array_column($query['joins'] ?? [], 1)] as $from) {
            if ($from !== null) {
                $tables[$from[1]] = is_array($from[0]) ? self::getChosen($from[0], $schema) : $schema[$from[0]]['columns'] ?? null;
            }
        }
        return $tables;
    }

    /**
     * The columns of a query that stands for a table.
     *
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, true>|null
     */
    private static function getChosen(array $query, array $schema): ?array
    {
        $names = [];
        foreach ($query['columns'] as $column) {
            if ($column[0][0] !== '*') {
                $names[] = self::nameOf($column[0], $column[1]) ?? $column[2] ?? null;
                continue;
            }
            foreach (self::getTables($query, $schema) as $alias => $columns) {
                if (($column[0][1] ?? $alias) === $alias) {
                    array_push($names, ...($columns === null ? [null] : array_map(strval(...), array_keys($columns))));
                }
            }
        }
        if (in_array(null, $names, true)) {
            return null;
        }
        foreach (array_count_values($names) as $name => $count) {
            if ($count > 1) {
                throw new DatabaseFailure('column', "SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name '{$name}'", '42S21');
            }
        }
        return array_fill_keys($names, true);
    }

    /** @param list<mixed> $expression */
    private static function nameOf(array $expression, ?string $alias): ?string
    {
        return $alias ?? ($expression[0] === 'col' ? substr($expression[1], (int) strrpos(".{$expression[1]}", '.')) : null);
    }

    /**
     * @param list<mixed>|null $e
     * @param list<array{tables: array<string, array<string, mixed>|null>, chosen: array<string, true>}> $scopes
     * @param array<string, array<string, mixed>> $schema
     */
    private static function checkExpression(?array $e, array $scopes, string $place, array $schema): void
    {
        switch ($e[0] ?? 'val') {
            case 'val':
            case 'list':
            case '*':
                return;
            case 'col':
                self::find($e[1], $scopes, $place);
                return;
            case 'sub':
            case 'exists':
                self::checkSelect($e[1], $scopes, $schema);
                return;
            case 'in':
                self::checkExpression($e[1], $scopes, $place, $schema);
                if (isset($e[2]['columns'])) {
                    self::checkSelect($e[2], $scopes, $schema);
                    return;
                }
                $parts = $e[2];
                break;
            case 'case':
                $parts = [$e[1], $e[3], ...array_merge(...$e[2])];
                break;
            case 'fn':
                $parts = $e[2];
                break;
            default:
                $parts = array_filter(array_slice($e, 1), is_array(...));
        }
        foreach ($parts as $part) {
            self::checkExpression($part, $scopes, $place, $schema);
        }
    }

    /** @param list<array{tables: array<string, array<string, mixed>|null>, chosen: array<string, true>}> $scopes */
    private static function find(string $name, array $scopes, string $place): void
    {
        $position = strrpos($name, '.');
        $column = $position === false ? $name : substr($name, $position + 1);
        $qualifier = $position === false ? null : substr($name, 0, $position);
        foreach ($scopes as ['tables' => $tables, 'chosen' => $chosen]) {
            if ($qualifier !== null) {
                if (!array_key_exists($qualifier, $tables)) {
                    continue;
                }
                $tables = [$qualifier => $tables[$qualifier]];
            } elseif (isset($chosen[$column])) {
                return;
            }
            $found = 0;
            $isKnown = true;
            foreach ($tables as $columns) {
                $isKnown = $isKnown && $columns !== null;
                $found += isset($columns[$column]) ? 1 : 0;
                if ($columns !== null && !isset($columns[$column]) && isset(array_change_key_case($columns)[strtolower($column)])) {
                    throw new NotModelled("Write the column {$column} as its table does: here upper and lower case differ in names");
                }
            }
            if ($found > 1) {
                throw new DatabaseFailure('column', "SQLSTATE[23000]: Integrity constraint violation: 1052 Column '{$name}' in {$place} is ambiguous", '23000');
            }
            if ($found === 1 || !$isKnown) {
                return;
            }
            if ($qualifier !== null) {
                throw self::isUnknown($name, $place);
            }
        }
        if ($qualifier !== null && Sql::$isPostgres) {
            throw Postgres::fail('table', '42P01', 'Undefined table', "missing FROM-clause entry for table \"{$qualifier}\"");
        }
        throw self::isUnknown($name, $place);
    }

    public static function isUnknown(string $name, string $place): DatabaseFailure
    {
        return new DatabaseFailure('column', "SQLSTATE[42S22]: Column not found: 1054 Unknown column '{$name}' in '{$place}'", '42S22');
    }
}
