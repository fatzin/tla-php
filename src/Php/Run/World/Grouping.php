<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * What MySQL refuses with ONLY_FULL_GROUP_BY, which is in its default sql_mode: a query that reads
 * a column with several values in one group (1055 and 1140), or that puts what DISTINCT left in the
 * order of a column it does not select (3065). Where a value follows from the grouped columns, by a
 * key or by an equality, it is allowed.
 */
final class Grouping
{
    /** @var array<string, string|array<string, mixed>> the table or the query behind each name of this query */
    private array $sources = [];
    /** @var array<string, array<string, mixed>|null> */
    private array $tables;
    /** @var array<string, true> grouped expressions, as text */
    private array $grouped = [];
    /** @var array<string, true> columns with one value in each group */
    private array $known = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     */
    private function __construct(private readonly array $query, private readonly array $schema)
    {
        $this->tables = Names::getTables($query, $schema);
        foreach ([$query['from'] ?? null, ...array_column($query['joins'] ?? [], 1)] as $from) {
            if ($from !== null) {
                $this->sources[$from[1]] = $from[0];
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $schema
     */
    public static function check(array $query, array $schema, bool $isGrouped): ?DatabaseFailure
    {
        $grouping = new self($query, $schema);
        if (!$isGrouped) {
            return ($query['distinct'] ?? false) ? $grouping->checkDistinct() : null;
        }
        return $grouping->checkGroups();
    }

    private function checkGroups(): ?DatabaseFailure
    {
        $by = array_map(fn (array $one) => Names::resolve($one, $this->query, $this->schema, true), $this->query['group'] ?? []);
        foreach ($by as $one) {
            $this->grouped[$this->show($one)] = true;
            if ($one[0] === 'col' && ($name = $this->locate($one[1])) !== null) {
                $this->known[$name] = true;
            }
        }
        $this->follow();
        foreach ($this->query['columns'] as $index => $column) {
            foreach ($column[0][0] === '*' ? $this->expand($column[0]) : [$column[0]] as $at => $expression) {
                $name = $this->findOther($expression);
                if ($name !== null) {
                    $number = $index + $at + 1;
                    return $by === []
                        ? new DatabaseFailure('syntax', "SQLSTATE[42000]: Syntax error or access violation: 1140 In aggregated query without GROUP BY, expression #{$number} of SELECT list contains nonaggregated column '{$name}'; this is incompatible with sql_mode=only_full_group_by", '42000')
                        : $this->refuse($number, 'SELECT list', $name);
                }
            }
        }
        // Without GROUP BY there is one row, and nothing to sort.
        foreach ($by === [] ? [] : $this->query['order'] ?? [] as $index => [$expression]) {
            $name = $this->findOther(Names::resolve($expression, $this->query, $this->schema, false));
            if ($name !== null) {
                return $this->refuse($index + 1, 'ORDER BY clause', $name);
            }
        }
        return null;
    }

    private function refuse(int $number, string $place, string $name): DatabaseFailure
    {
        return new DatabaseFailure('syntax', "SQLSTATE[42000]: Syntax error or access violation: 1055 Expression #{$number} of {$place} is not in GROUP BY clause and contains nonaggregated column '{$name}' which is not functionally dependent on columns in GROUP BY clause; this is incompatible with sql_mode=only_full_group_by", '42000');
    }

    private function checkDistinct(): ?DatabaseFailure
    {
        foreach ($this->query['columns'] as $column) {
            foreach ($column[0][0] === '*' ? $this->expand($column[0]) : [$column[0]] as $expression) {
                $this->grouped[$this->show($expression)] = true;
                if ($expression[0] === 'col' && ($name = $this->locate($expression[1])) !== null) {
                    $this->known[$name] = true;
                }
            }
        }
        foreach ($this->query['order'] ?? [] as $index => [$expression]) {
            $name = $this->findOther(Names::resolve($expression, $this->query, $this->schema, false));
            if ($name !== null) {
                $number = $index + 1;
                return new DatabaseFailure('syntax', "SQLSTATE[HY000]: General error: 3065 Expression #{$number} of ORDER BY clause is not in SELECT list, references column '{$name}' which is not in SELECT list; this is incompatible with DISTINCT", 'HY000');
            }
        }
        return null;
    }

    /**
     * @param list<mixed> $star
     * @return list<list<mixed>>
     */
    private function expand(array $star): array
    {
        $all = [];
        foreach ($this->tables as $alias => $columns) {
            if (($star[1] ?? $alias) === $alias) {
                foreach (array_keys($columns ?? []) as $name) {
                    $all[] = ['col', "{$alias}.{$name}"];
                }
            }
        }
        return $all;
    }

    /** The full name of a column of this query, or null when it is of a query around it or not known. */
    private function locate(string $name): ?string
    {
        $position = strrpos($name, '.');
        if ($position !== false) {
            $alias = substr($name, 0, $position);
            return ($this->tables[$alias] ?? null) === null ? null : $name;
        }
        $found = array_keys(array_filter($this->tables, static fn (?array $columns) => isset($columns[$name])));
        return count($found) === 1 ? "{$found[0]}.{$name}" : null;
    }

    /** @param list<mixed> $expression */
    private function show(array $expression): string
    {
        $replace = function (mixed $part) use (&$replace): mixed {
            if (!is_array($part)) {
                return $part;
            }
            return ($part[0] ?? null) === 'col' && is_string($part[1] ?? null) ? ['col', $this->locate($part[1]) ?? $part[1]] : array_map($replace, $part);
        };
        return serialize($replace($expression));
    }

    /**
     * The first column that makes it have several values in a group, unless it is grouped by itself. MySQL does not look for that in a part of it.
     *
     * @param list<mixed> $expression
     */
    private function findOther(array $expression): ?string
    {
        return isset($this->grouped[$this->show($expression)]) ? null : $this->findUnknown($expression);
    }

    /**
     * The first column in it that can have several values in a group.
     *
     * @param mixed $expression
     * @param list<array<string, array<string, mixed>|null>> $inner the tables of the queries between this one and the expression
     */
    private function findUnknown(mixed $expression, array $inner = []): ?string
    {
        if (!is_array($expression)) {
            return null;
        }
        $kind = $expression[0] ?? null;
        if (isset($expression['columns'])) {
            $inner[] = Names::getTables($expression, $this->schema);
            unset($expression['from']);
        }
        if ($kind === 'val' || $kind === '*' || ($inner === [] && $kind === 'fn' && in_array($expression[1], Database::AGGREGATES, true))) {
            return null;
        }
        if ($kind === 'col') {
            foreach ($inner as $tables) {
                $position = strrpos($expression[1], '.');
                foreach ($tables as $alias => $columns) {
                    if ($columns === null || ($position === false ? isset($columns[$expression[1]]) : substr($expression[1], 0, $position) === $alias)) {
                        return null;
                    }
                }
            }
            $name = $this->locate($expression[1]);
            return $name === null || isset($this->known[$name]) ? null : $name;
        }
        foreach ($expression as $part) {
            $name = $this->findUnknown($part, $inner);
            if ($name !== null) {
                return $name;
            }
        }
        return null;
    }

    /** Adds what follows from the columns that are known: by the equalities of WHERE and ON, and by keys. */
    private function follow(): void
    {
        $equalities = [];
        // PostgreSQL knows only that a row follows from its primary key.
        foreach (Sql::$isPostgres ? [] : self::split($this->query['where'] ?? null) as [$left, $right]) {
            $equalities[] = [$left, $right, null];
        }
        $before = [($this->query['from'] ?? [null, ''])[1] => true];
        foreach ($this->query['joins'] ?? [] as [$type, [, $alias], $on]) {
            // The side that a join fills with nulls follows from the other one, and not the other way round.
            $filled = match ($type) { 'left' => [$alias => true], 'right' => $before, default => null };
            foreach (Sql::$isPostgres ? [] : self::split($on) as [$left, $right]) {
                $equalities[] = [$left, $right, $filled];
            }
            $before[$alias] = true;
        }
        do {
            $count = count($this->known);
            foreach ($equalities as [$left, $right, $filled]) {
                foreach ([[$left, $right], [$right, $left]] as [$from, $to]) {
                    $name = $to[0] === 'col' ? $this->locate($to[1]) : null;
                    if ($name !== null && ($filled === null || isset($filled[substr($name, 0, (int) strrpos($name, '.'))])) && !self::hasQuery($from) && $this->findUnknown($from) === null) {
                        $this->known[$name] = true;
                    }
                }
            }
            foreach ($this->tables as $alias => $columns) {
                foreach ($this->getKeys($this->sources[$alias]) as $key) {
                    if ($key === [] || array_filter($key, fn (string $name) => !isset($this->known["{$alias}.{$name}"])) === []) {
                        $this->known += array_fill_keys(array_map(static fn (int|string $name) => "{$alias}.{$name}", array_keys($columns ?? [])), true);
                    }
                }
            }
        } while (count($this->known) > $count);
    }

    /** @param array<mixed> $expression */
    private static function hasQuery(array $expression): bool
    {
        return isset($expression['columns']) || array_filter($expression, static fn (mixed $part) => is_array($part) && self::hasQuery($part)) !== [];
    }

    /**
     * @param list<mixed>|null $condition
     * @return list<array{list<mixed>, list<mixed>}> the equalities that hold when it does
     */
    private static function split(?array $condition): array
    {
        return match ($condition[0] ?? null) {
            'and' => [...self::split($condition[1]), ...self::split($condition[2])],
            'op' => $condition[1] === '=' ? [[$condition[2], $condition[3]]] : [],
            'not' => $condition[1][0] === 'op' && in_array($condition[1][1], ['<>', '!='], true) ? [[$condition[1][2], $condition[1][3]]] : [],
            'in' => !isset($condition[2]['columns']) && count($condition[2]) === 1 ? [[$condition[1], $condition[2][0]]] : [],
            default => [],
        };
    }

    /**
     * @param string|array<string, mixed> $source
     * @return list<list<string>> columns that tell the rows of a table, or of a query that stands for one, apart. An empty one is of a single row
     */
    private function getKeys(string|array $source): array
    {
        if (is_string($source)) {
            $schema = $this->schema[$source] ?? ['unique' => [], 'id' => null];
            $keys = Sql::$isPostgres ? [] : array_filter($schema['unique'], static fn (array $key) => array_filter($key, static fn (string $name) => $schema['columns'][$name]['nullable'] ?? true) === []);
            return array_values($schema['id'] === null ? $keys : [[$schema['id']], ...$keys]);
        }
        if (Sql::$isPostgres) {
            return [];
        }
        $names = [];
        foreach ($source['columns'] as [$expression, $alias]) {
            if ($expression[0] === '*') {
                foreach (Names::getTables($source, $this->schema) as $columns) {
                    $names += array_combine(array_keys($columns ?? []), array_keys($columns ?? []));
                }
            } elseif ($expression[0] === 'col') {
                $name = substr($expression[1], (int) strrpos(".{$expression[1]}", '.'));
                $names[$name] = $alias ?? $name;
            }
        }
        if (($source['group'] ?? []) !== []) {
            $keys = [array_map(static fn (array $by) => $by[0] === 'col' ? substr($by[1], (int) strrpos(".{$by[1]}", '.')) : '', $source['group'])];
        } else {
            $keys = ($source['joins'] ?? []) === [] && $source['from'] !== null ? $this->getKeys($source['from'][0]) : [];
        }
        $keys = array_filter($keys, static fn (array $key) => array_diff($key, array_keys($names)) === []);
        return array_values(array_map(static fn (array $key) => array_map(static fn (string $name) => (string) $names[$name], $key), $keys));
    }
}
