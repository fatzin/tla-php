<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Parses the part of SQL applications write by hand into the statements that
 * Database runs. Anything else is an error, never ignored.
 *
 * Expressions are lists: ['col', name], ['val', value], ['op', '+', a, b],
 * ['and', a, b], ['or', a, b], ['not', a], ['null', a], ['in', a, [b, ...]],
 * ['in', a, select], ['like', a, b, escape], ['ilike', a, b, escape], ['interval', amount, seconds or 'month'], ['collate', a, whether case counts], ['fn', name, args, distinct], ['*'],
 * ['case', subject, [[when, then], ...], else], ['sub', select], ['exists', select].
 */
final class Sql
{
    /** Whether statements are read as PostgreSQL does. The database of the scenario sets it. */
    public static bool $isPostgres = false;

    /** @var list<array{string, mixed}> */
    private array $tokens;
    private int $at = 0;
    private int $positional = 0;
    /** @var array<string, array<string, mixed>> the queries that WITH gives a name */
    private array $common = [];
    /** @var array<string, array<string, mixed>> the statements in WITH that change rows */
    private array $changes = [];

    /** @var list<array{int, int}> where each token starts and ends in the text */
    private readonly array $spans;

    /** @var array<int|string, mixed> */
    private readonly array $parameters;

    /** @param array<int|string, mixed> $parameters by position from 0, or by name */
    private function __construct(private readonly string $sql, array $parameters)
    {
        // `:name` and `name` are the same, as in PDO.
        $named = [];
        foreach ($parameters as $name => $value) {
            $named[is_string($name) ? ltrim($name, ':') : $name] = $value;
        }
        $this->parameters = $named;
        $string = self::$isPostgres ? "'(?:[^']|'')*'" : "'(?:[^'\\\\]|''|\\\\.)*'";
        $pattern = "~\\s+|--[^\n]*|/\\*.*?\\*/|(?<string>{$string})" . '|(?<quoted>`[^`]+`|"(?:[^"\\\\]|""|\\\\.)*"|\[[^\]\d][^\]]*\])|(?<number>\d+\.\d+|\d+)|(?<name>[A-Za-z_][\w$]*)|(?<param>\?|:[A-Za-z_]\w*)|(?<symbol><=>|->>|->|@>|\\[\\]|<>|!=|<=|>=|\|\||::|[-+*/%=<>(),.;])~As';
        $tokens = $spans = [];
        for ($at = 0; $at < strlen($sql); $at += strlen($match[0])) {
            if (preg_match($pattern, $sql, $match, 0, $at) !== 1) {
                throw new NotModelled('This SQL is not understood near `' . substr($sql, $at, 30) . '`');
            }
            foreach (['string', 'quoted', 'number', 'name', 'param', 'symbol'] as $kind) {
                if (($match[$kind] ?? '') !== '') {
                    $spans[] = [$at, $at + strlen($match[0])];
                    $tokens[] = match ($kind) {
                        'string' => ['string', self::unescape($match[0])],
                        // MySQL reads "a" as a text, except where only a name can be; for PostgreSQL it is always a name.
                        // In PostgreSQL ` is an operator that does not exist, and the parser gives up at what follows it.
                        'quoted' => ['quoted', $match[0][0] === '"' ? self::unescape($match[0]) : substr($match[0], 1, -1), $match[0][0] === '"' && !self::$isPostgres],
                        'number' => ['number', str_contains($match[0], '.') ? (float) $match[0] : (int) $match[0], $match[0]],
                        default => [$kind, $match[0]],
                    };
                }
            }
        }
        $this->tokens = $tokens;
        $this->spans = $spans;
    }

    private static function unescape(string $quoted): string
    {
        $text = str_replace($quoted[0] . $quoted[0], $quoted[0], substr($quoted, 1, -1));
        return self::$isPostgres ? $text : (string) preg_replace_callback('/\\\\(.)/s', static fn (array $match) => match ($match[1]) { 'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'b' => "\x08", 'Z' => "\x1a", '%', '_' => $match[0], default => $match[1] }, $text);
    }

    /**
     * The placeholders of a statement, in order: `?` or `:name`.
     *
     * @return list<string>
     */
    public static function findPlaceholders(string $sql): array
    {
        return array_values(array_map(static fn (array $token) => (string) $token[1], array_filter((new self($sql, []))->tokens, static fn (array $token) => $token[0] === 'param')));
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @return array<string, mixed> a statement with a `kind`
     */
    public static function parse(string $sql, array $parameters = []): array
    {
        $names = [];
        foreach ($parameters as $key => $value) {
            $names[is_string($key) ? ltrim($key, ':') : $key] = $value;
        }
        $parser = new self($sql, $names);
        foreach (self::$isPostgres ? $parser->spans : [] as $index => [$from]) {
            if ($sql[$from] === '`') {
                $parser->refuseMySql($index + 1);
            }
        }
        $statement = $parser->statement();
        $statement += $parser->changes === [] ? [] : ['changes' => $parser->changes];
        $parser->accept(';');
        $parser->end();
        return $statement;
    }

    /**
     * An expression such as `stock - 1`.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<mixed>
     */
    public static function parseExpression(string $sql, array $parameters = []): array
    {
        $parser = new self($sql, $parameters);
        $expression = $parser->expression();
        $parser->end();
        return $expression;
    }

    /**
     * The columns of a select: `sum(total) as total, name`.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<array{list<mixed>, ?string}>
     */
    public static function parseColumns(string $sql, array $parameters = []): array
    {
        $parser = new self($sql, $parameters);
        $columns = $parser->columns();
        $parser->end();
        return $columns;
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @return list<array{list<mixed>, string}>
     */
    public static function parseOrder(string $sql, array $parameters = []): array
    {
        $parser = new self($sql, $parameters);
        $order = $parser->order();
        $parser->end();
        return $order;
    }

    private function fail(): NotModelled
    {
        $near = $this->tokens[$this->at][1] ?? 'the end';
        return new NotModelled('This SQL is not modelled near `' . (is_scalar($near) ? $near : '') . "`: {$this->sql}");
    }

    /** What PostgreSQL says to what only MySQL has, at this token or the ones after it. */
    private function refuseMySql(int $ahead = 0): void
    {
        if (self::$isPostgres) {
            [$kind, , $written] = ($this->tokens[$this->at + $ahead] ?? ['', '', '']) + [2 => $this->tokens[$this->at + $ahead][1] ?? ''];
            throw Postgres::fail('syntax', '42601', 'Syntax error', $kind === '' ? 'syntax error at end of input' : "syntax error at or near \"{$written}\"");
        }
    }

    /** Runs what only PostgreSQL has on MySQL too, where a project says nothing about its database. */
    private function notePostgres(string $what): void
    {
        if (!self::$isPostgres) {
            Database::$notes["{$what} is of PostgreSQL, and this ran on the rules of MySQL: --database postgres runs it on those of PostgreSQL"] = true;
        }
    }

    private function end(): void
    {
        if (isset($this->tokens[$this->at])) {
            throw $this->fail();
        }
    }

    private function is(string $text, int $ahead = 0): bool
    {
        [$kind, $value] = $this->tokens[$this->at + $ahead] ?? ['', ''];
        return ($kind === 'name' || $kind === 'symbol') && strcasecmp((string) $value, $text) === 0;
    }

    private function accept(string ...$texts): bool
    {
        foreach ($texts as $index => $text) {
            if (!$this->is($text, $index)) {
                return false;
            }
        }
        $this->at += count($texts);
        return true;
    }

    private function expect(string ...$texts): void
    {
        if (!$this->accept(...$texts)) {
            throw $this->fail();
        }
    }

    private function name(): string
    {
        [$kind, $value] = $this->tokens[$this->at] ?? ['', ''];
        if ($kind !== 'name' && $kind !== 'quoted') {
            throw $this->fail();
        }
        $this->at++;
        return (string) $value;
    }

    /** @return array<string, mixed> */
    private function statement(): array
    {
        if ($this->accept('with')) {
            do {
                $name = $this->name();
                $this->expect('as');
                $this->accept('materialized');
                $this->expect('(');
                if (self::$isPostgres && ($this->is('update') || $this->is('delete') || $this->is('insert'))) {
                    // It runs before the rest of the statement, which sees nothing of it but the rows it returns.
                    $change = $this->statement();
                    $this->changes[$name] = $change;
                    $this->common[$name] = ['changed' => $name, 'columns' => $change['returning'] ?? [], 'from' => [$change['table'], $change['alias'] ?? $change['table']], 'joins' => $change['joins'] ?? [], 'where' => null];
                } else {
                    $this->common[$name] = $this->select();
                }
                $this->expect(')');
            } while ($this->accept(','));
        }
        if ($this->is('select') || $this->is('(')) {
            return ['kind' => 'select'] + $this->select();
        }
        if ($this->accept('insert')) {
            return $this->insert();
        }
        if ($this->accept('update')) {
            $table = $this->table();
            $joins = self::$isPostgres ? [] : $this->joins();
            $this->expect('set');
            $target = $table[1];
            $set = $this->assignments($target);
            if (self::$isPostgres && $this->accept('from')) {
                $joins = [['cross', $this->table(), null], ...$this->joins()];
                $target = $table[1];
            }
            $where = $this->accept('where') ? $this->expression() : null;
            return ['kind' => 'update', 'set' => $set] + $this->joined($joins === [] ? $table[1] : $target, $table, $joins, $where) + $this->bounds() + $this->returning();
        }
        if ($this->is('replace')) {
            $this->refuseMySql();
        }
        if ($this->accept('delete')) {
            // DELETE o FROM orders o JOIN ... in MySQL, DELETE FROM orders o USING ... in PostgreSQL.
            $target = !self::$isPostgres && !$this->is('from') ? $this->name() : null;
            $this->expect('from');
            $table = $this->table();
            $joins = $target !== null ? $this->joins() : (self::$isPostgres && $this->accept('using') ? [['cross', $this->table(), null], ...$this->joins()] : []);
            $where = $this->accept('where') ? $this->expression() : null;
            return ['kind' => 'delete'] + $this->joined($target ?? $table[1], $table, $joins, $where) + $this->bounds() + $this->returning();
        }
        if ($this->accept('begin') || $this->accept('start', 'transaction')) {
            $this->accept('transaction');
            return ['kind' => 'begin'];
        }
        if ($this->accept('commit')) {
            return ['kind' => 'commit'];
        }
        if ($this->accept('rollback')) {
            return ['kind' => 'rollback'];
        }
        throw $this->fail();
    }

    /** @return array<string, mixed> */
    private function bounds(): array
    {
        if ($this->is('order') || $this->is('limit')) {
            $this->refuseMySql();
        }
        $order = $this->accept('order', 'by') ? $this->order() : [];
        $limit = $this->accept('limit') ? $this->limit() : null;
        return ['order' => $order, 'limit' => $limit];
    }

    /** @return list<mixed> */
    private function limit(): array
    {
        $limit = $this->primary();
        if ($limit[0] === 'val' && is_string($limit[1]) && self::$isPostgres && preg_match('/^\s*\d+\s*$/', $limit[1]) === 1) {
            // What is sent has no type there, and becomes a number.
            return ['val', (int) $limit[1]];
        }
        if ($limit[0] === 'val' && is_string($limit[1])) {
            throw new DatabaseFailure('syntax', "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ''{$limit[1]}'' at line 1", '42000');
        }
        return $limit;
    }

    /** @return array<string, mixed> */
    private function returning(): array
    {
        if (!$this->accept('returning')) {
            return [];
        }
        $this->notePostgres('RETURNING');
        return ['returning' => $this->columns()];
    }

    /** @return array{string|array<string, mixed>, string} table and alias; a query may stand for the table */
    private function table(): array
    {
        if ($this->is('(') && $this->is('select', 1)) {
            $this->at++;
            $query = $this->select();
            $this->expect(')');
            $kind = $this->accept('as') ? 'name' : $this->tokens[$this->at][0] ?? '';
            if ($kind !== 'name' && $kind !== 'quoted' || $this->is('where') || $this->is('order') || $this->is('limit') || $this->is('group')) {
                throw new DatabaseFailure('syntax', 'SQLSTATE[42000]: Syntax error or access violation: 1248 Every derived table must have its own alias', '42000');
            }
            return [$query, $this->name()];
        }
        $table = $this->name();
        while ($this->accept('.')) {
            // The one of the catalog is another table than one of the application with the same name.
            $table = (strtolower($table) === 'information_schema' ? 'information_schema.' : '') . $this->name();
        }
        $source = $this->common[$table] ?? $table;
        $words = ['set', 'where', 'join', 'inner', 'left', 'right', 'cross', 'order', 'group', 'having', 'limit', 'for', 'lock', 'on', 'values', 'offset', 'union', 'returning', 'natural', 'full', 'using', 'with'];
        $kind = $this->tokens[$this->at][0] ?? '';
        if ($this->accept('as') || $kind === 'quoted' || ($kind === 'name' && !in_array(strtolower((string) $this->tokens[$this->at][1]), $words, true))) {
            return [$source, $this->name()];
        }
        return [$source, str_starts_with($table, 'information_schema.') ? substr($table, 19) : $table];
    }

    /** @return array<string, list<mixed>> */
    private function assignments(string &$target = ''): array
    {
        $set = [];
        do {
            if (self::$isPostgres && $this->accept('(')) {
                $set = [...$set, ...$this->rowAssignment()];
                continue;
            }
            $column = $this->name();
            while ($this->accept('.')) {
                if ($set !== [] && $target !== $column) {
                    throw $this->fail();
                }
                [$target, $column] = [$column, $this->name()];
            }
            $this->expect('=');
            $set[$column] = $this->expression();
        } while ($this->accept(','));
        return $set;
    }

    /**
     * `(a, b) = (1, 2)` or `(a, b) = ROW(1, 2)`, after the first parenthesis.
     *
     * @return array<string, list<mixed>>
     */
    private function rowAssignment(): array
    {
        $columns = $values = [];
        do {
            $columns[] = $this->name();
        } while ($this->accept(','));
        $this->expect(')');
        $this->expect('=');
        $isRow = $this->accept('row');
        $this->expect('(');
        if ($this->is('select')) {
            throw $this->fail();
        }
        do {
            $values[] = $this->expression();
        } while ($this->accept(','));
        $this->expect(')');
        if (!$isRow && count($values) === 1) {
            throw Postgres::isRefused('source for a multiple-column UPDATE item must be a sub-SELECT or ROW() expression');
        }
        if (count($values) !== count($columns)) {
            throw Postgres::fail('syntax', '42601', 'Syntax error', 'number of columns does not match number of values');
        }
        return array_combine($columns, $values);
    }

    /** @return array<string, mixed> */
    private function insert(): array
    {
        if ($this->is('ignore')) {
            $this->refuseMySql();
        }
        $ignore = $this->accept('ignore');
        $this->expect('into');
        $table = $this->name();
        while ($this->accept('.')) {
            $table = $this->name();
        }
        $columns = [];
        // Without a list it is every column, which only the database knows: see World::toStatement().
        $isAll = $this->is('values') || $this->is('select') || ($this->is('(') && $this->is('select', 1));
        if (!$isAll) {
            $this->expect('(');
            do {
                $columns[] = $this->name();
            } while ($this->accept(','));
            $this->expect(')');
        }
        $rows = [];
        $query = $this->is('select') ? ['query' => $this->select(), 'columns' => $columns] : [];
        if ($query === []) {
            $this->expect('values');
        }
        while ($query === []) {
            $this->expect('(');
            $values = [];
            do {
                $values[] = $this->expression();
            } while ($this->accept(','));
            $this->expect(')');
            if (!$isAll && count($values) !== count($columns)) {
                throw $this->fail();
            }
            $rows[] = $isAll ? $values : array_combine($columns, $values);
            if (!$this->accept(',')) {
                break;
            }
        }
        $statement = ['kind' => 'insert', 'table' => $table, 'rows' => $rows, 'conflict' => $ignore ? 'ignore' : null, 'set' => []] + $query + ($isAll ? ['isAll' => true] : []);
        if ($this->is('duplicate', 1)) {
            $this->refuseMySql(1);
        }
        if ($this->accept('on', 'conflict')) {
            $this->notePostgres('ON CONFLICT');
            if ($this->accept('(')) {
                do {
                    $statement['by'][] = $this->name();
                } while ($this->accept(','));
                $this->expect(')');
            } elseif ($this->is('on')) {
                throw new NotModelled('ON CONFLICT ON CONSTRAINT is not modelled, as constraints have no names here: write the columns, ON CONFLICT (a, b)');
            }
            $this->expect('do');
            if ($this->accept('nothing')) {
                $statement['conflict'] = 'ignore';
                $statement['countsOnce'] = true;
            } else {
                $this->expect('update', 'set');
                $statement['conflict'] = 'update';
                $statement['countsOnce'] = true;
                $statement['set'] = $this->assignments();
                $statement['where'] = $this->accept('where') ? $this->expression() : null;
            }
        } elseif ($this->accept('on', 'duplicate', 'key', 'update')) {
            $statement['conflict'] = 'update';
            $statement['set'] = $this->assignments();
        }
        return $statement + $this->returning();
    }

    /** @return list<array{string, array{string|array<string, mixed>, string}, ?list<mixed>}> */
    private function joins(): array
    {
        $joins = [];
        while (true) {
            $type = 'inner';
            if ($this->accept('left')) {
                $this->accept('outer');
                $type = 'left';
            } elseif ($this->accept('right')) {
                $this->accept('outer');
                $type = 'right';
            } elseif ($this->accept('cross')) {
                $type = 'cross';
            } elseif ($this->accept(',')) {
                $joins[] = ['cross', $this->table(), null];
                continue;
            } else {
                $this->accept('inner');
            }
            if (!$this->accept('join')) {
                return $joins;
            }
            $table = $this->table();
            // MySQL takes a JOIN without a condition too.
            $type = $type === 'inner' && !self::$isPostgres && !$this->is('on') && !$this->is('using') ? 'cross' : $type;
            $joins[] = [$type, $table, $type === 'cross' ? null : $this->expectOn()];
        }
    }

    /**
     * A statement that changes one of the tables it joins, as MySQL writes it. That table comes first, so the others are joined to its rows.
     *
     * @param array{string|array<string, mixed>, string} $table
     * @param list<array{string, array{string|array<string, mixed>, string}, ?list<mixed>}> $joins
     * @param list<mixed>|null $where
     * @return array<string, mixed>
     */
    private function joined(string $target, array $table, array $joins, ?array $where): array
    {
        if ($target === $table[1]) {
            return ['table' => $table[0], 'alias' => $table[1], 'where' => $where, 'joins' => $joins];
        }
        $others = [['cross', $table, null]];
        $found = null;
        foreach ($joins as [$type, $one, $on]) {
            if ($type !== 'inner' && $type !== 'cross') {
                throw $this->fail();
            }
            if ($one[1] === $target && is_string($one[0])) {
                $found = $one;
            } else {
                $others[] = ['cross', $one, null];
            }
            $where = $on === null ? $where : ($where === null ? $on : ['and', $on, $where]);
        }
        return $found === null ? throw $this->fail() : ['table' => $found[0], 'alias' => $found[1], 'where' => $where, 'joins' => $others];
    }

    /** @return array<string, mixed> */
    private function select(): array
    {
        $isWrapped = $this->accept('(');
        $this->expect('select');
        $isDistinct = $this->accept('distinct');
        $first = [];
        if ($isDistinct && self::$isPostgres && $this->accept('on', '(')) {
            do {
                $first[] = $this->expression();
            } while ($this->accept(','));
            $this->expect(')');
        }
        $select = ($first === [] ? [] : ['first' => $first]) + ['distinct' => $isDistinct && $first === [], 'columns' => $this->columns(), 'from' => null, 'joins' => [], 'where' => null, 'group' => [], 'having' => null, 'lock' => null];
        if ($this->accept('from')) {
            $select['from'] = $this->table();
            $select['joins'] = $this->joins();
        }
        if ($this->accept('where')) {
            $select['where'] = $this->expression();
        }
        if ($this->accept('group', 'by')) {
            do {
                $select['group'][] = $this->expression();
            } while ($this->accept(','));
        }
        if ($this->accept('having')) {
            $select['having'] = $this->expression();
        }
        $select['order'] = $this->accept('order', 'by') ? $this->order() : [];
        $select['limit'] = $select['offset'] = null;
        if ($this->accept('limit')) {
            $select['limit'] = $this->limit();
            if ($this->is(',') && self::$isPostgres) {
                throw Postgres::fail('syntax', '42601', 'Syntax error', "LIMIT #,# syntax is not supported\nHINT:  Use separate LIMIT and OFFSET clauses.");
            }
            if ($this->accept(',')) {
                $select['offset'] = $select['limit'];
                $select['limit'] = $this->limit();
            }
        }
        if ($this->accept('offset')) {
            $select['offset'] = $this->limit();
        }
        if ($this->is('lock') && $this->is('in', 1)) {
            $this->refuseMySql();
        }
        $select['lock'] = match (true) {
            $this->accept('for', 'update') => 'update',
            $this->accept('for', 'share') => 'share',
            self::$isPostgres && $this->accept('for', 'no', 'key', 'update') => 'no-key-update',
            self::$isPostgres && $this->accept('for', 'key', 'share') => 'key-share',
            $this->accept('lock', 'in', 'share', 'mode') => 'share',
            default => null,
        };
        if ($select['lock'] !== null) {
            if ($this->accept('of')) {
                do {
                    $select['of'][] = $this->name();
                } while ($this->accept(','));
            }
            $select['lock'] .= $this->accept('nowait') ? ' nowait' : ($this->accept('skip', 'locked') ? ' skip' : '');
        }
        if ($isWrapped) {
            $this->expect(')');
        }
        return $select;
    }

    /** @return list<mixed> */
    private function expectOn(): array
    {
        $this->expect('on');
        return $this->expression();
    }

    /** @return list<array{list<mixed>, ?string}> */
    private function columns(): array
    {
        $columns = [];
        do {
            if ($this->accept('*')) {
                $columns[] = [['*'], null];
                continue;
            }
            $kind = $this->tokens[$this->at][0] ?? '';
            if (($kind === 'name' || $kind === 'quoted') && $this->is('.', 1) && $this->is('*', 2)) {
                $columns[] = [['*', $this->name()], null];
                $this->at += 2;
                continue;
            }
            $first = $this->at;
            $expression = $this->expression();
            $text = $expression[0] === 'col' || $expression[0] === 'val' && is_string($expression[1]) || !isset($this->spans[$first]) ? null : substr($this->sql, $this->spans[$first][0], $this->spans[$this->at - 1][1] - $this->spans[$first][0]);
            $kind = $this->tokens[$this->at][0] ?? '';
            $alias = null;
            if ($this->accept('as') || $kind === 'quoted' || ($kind === 'name' && !$this->is('from') && !$this->is('where') && !$this->is('order') && !$this->is('limit') && !$this->is('for'))) {
                $alias = $this->name();
            }
            $columns[] = $text === null || $alias !== null ? [$expression, $alias] : [$expression, $alias, $text];
        } while ($this->accept(','));
        return $columns;
    }

    /**
     * What is in the parentheses after OVER.
     *
     * @return array{partition: list<list<mixed>>, order: list<array{list<mixed>, string}>}
     */
    private function window(): array
    {
        $this->expect('(');
        $partition = [];
        if ($this->accept('partition', 'by')) {
            do {
                $partition[] = $this->expression();
            } while ($this->accept(','));
        }
        $order = $this->accept('order', 'by') ? $this->order() : [];
        $this->expect(')');
        return ['partition' => $partition, 'order' => $order];
    }

    /** @return list<array{list<mixed>, string}> */
    private function order(): array
    {
        $order = [];
        do {
            $expression = $this->expression();
            $direction = $this->accept('desc') ? 'desc' : 'asc';
            $this->accept('asc');
            if ($this->accept('nulls')) {
                // The rows without a value go to one end, whatever the direction is.
                $order[] = [['null', $expression], $this->accept('first') ? 'desc' : 'asc'];
                $this->accept('last');
            }
            $order[] = [$expression, $direction];
        } while ($this->accept(','));
        return $order;
    }

    /** @return list<mixed> */
    private function expression(): array
    {
        $left = $this->conjunction();
        while ($this->accept('or')) {
            $left = ['or', $left, $this->conjunction()];
        }
        return $left;
    }

    /** @return list<mixed> */
    private function conjunction(): array
    {
        $left = $this->negation();
        while ($this->accept('and')) {
            $left = ['and', $left, $this->negation()];
        }
        return $left;
    }

    /** @return list<mixed> */
    private function negation(): array
    {
        return $this->accept('not') ? ['not', $this->negation()] : $this->comparison();
    }

    /** @return list<mixed> */
    private function comparison(): array
    {
        $left = $this->sum();
        while (true) {
            foreach (['<=>', '=', '<>', '!=', '<=', '>=', '<', '>'] as $operator) {
                if ($this->accept($operator)) {
                    if (self::$isPostgres && $operator === '=' && $this->accept('any', '(')) {
                        $left = ['in', $left, $this->items()];
                        continue 2;
                    }
                    $left = ['op', $operator === '!=' ? '<>' : $operator, self::ofDocument($left), self::ofDocument($this->sum())];
                    continue 2;
                }
            }
            if (self::$isPostgres && $this->accept('@>')) {
                $left = ['fn', '@>', [$left, $this->sum()], false];
                continue;
            }
            if ($this->accept('is')) {
                $isNot = $this->accept('not');
                if ($this->accept('null')) {
                    $left = ['null', $left];
                } elseif ($this->accept('true')) {
                    $left = ['op', '<=>', $left, ['val', 1]];
                } elseif ($this->accept('false')) {
                    $left = ['op', '<=>', $left, ['val', 0]];
                } elseif ($this->accept('distinct', 'from')) {
                    [$left, $isNot] = [['op', '<=>', $left, $this->sum()], !$isNot];
                } else {
                    throw $this->fail();
                }
                $left = $isNot ? ['not', $left] : $left;
                continue;
            }
            $isNot = $this->is('not') && ($this->is('in', 1) || $this->is('like', 1) || $this->is('ilike', 1) || $this->is('between', 1));
            $this->at += $isNot ? 1 : 0;
            if ($this->accept('in')) {
                $this->expect('(');
                if ($this->is('select')) {
                    $test = ['in', self::ofDocument($left), $this->select()];
                } else {
                    if ($this->is(')')) {
                        // Neither database takes an empty list.
                        throw self::$isPostgres ? Postgres::fail('syntax', '42601', 'Syntax error', 'syntax error at or near ")"') : new DatabaseFailure('syntax', "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ')' at line 1", '42000');
                    }
                    $items = [];
                    do {
                        $items[] = $this->expression();
                    } while ($this->accept(','));
                    $test = ['in', self::ofDocument($left), $items];
                }
                $this->expect(')');
            } elseif ($this->is('like') || (self::$isPostgres && $this->is('ilike'))) {
                $kind = strtolower($this->name());
                $test = [$kind, $left, $this->sum()];
                if ($this->accept('escape')) {
                    $test[] = (string) ($this->tokens[$this->at++][1] ?? '');
                }
            } elseif ($this->accept('between')) {
                $from = $this->sum();
                $this->expect('and');
                $test = ['and', ['op', '>=', $left, $from], ['op', '<=', $left, $this->sum()]];
            } else {
                return $left;
            }
            $left = $isNot ? ['not', $test] : $test;
        }
    }

    /**
     * What `= ANY(...)` looks in: a query, or a list such as '{1,2}'::int[].
     *
     * @return array<int|string, mixed>
     */
    private function items(): array
    {
        if ($this->is('select')) {
            $select = $this->select();
            $this->expect(')');
            return $select;
        }
        if ($this->accept('array')) {
            throw $this->fail();
        }
        $list = $this->primary();
        $this->expect(')');
        while ($list[0] === 'fn' && $list[1] === 'cast') {
            $list = $list[2][0];
        }
        if ($list[0] === 'list') {
            return array_map(static fn (mixed $one) => ['val', $one], array_values($list[1]));
        }
        if ($list[0] !== 'val' || !is_string($list[1]) || preg_match('/^\{(.*)\}$/s', trim($list[1]), $match) !== 1 || str_contains($match[1], '{')) {
            throw new NotModelled('ANY() is modelled with a query or a list such as {1,2} only');
        }
        return $match[1] === '' ? [] : array_map(static fn (?string $one) => ['val', $one === 'NULL' ? null : $one], str_getcsv($match[1], ',', '"', '\\'));
    }

    /**
     * A part of a JSON document is compared by its value in MySQL, not by its text.
     *
     * @param list<mixed> $expression
     * @return list<mixed>
     */
    private static function ofDocument(array $expression): array
    {
        return !self::$isPostgres && $expression[0] === 'fn' && in_array($expression[1], ['->', 'json_extract'], true) ? ['fn', 'json_value', [$expression], false] : $expression;
    }

    /** @return list<mixed> */
    private function sum(): array
    {
        $left = $this->product();
        while (true) {
            if ($this->accept('+')) {
                $left = ['op', '+', $left, $this->product()];
            } elseif ($this->accept('-')) {
                $left = ['op', '-', $left, $this->product()];
            } elseif ($this->accept('||')) {
                // Without a value on one side it has none, which the function concat() of PostgreSQL has.
                $left = ['fn', self::$isPostgres ? '||' : 'concat', [$left, $this->product()], false];
            } else {
                return $left;
            }
        }
    }

    /** @return list<mixed> */
    private function product(): array
    {
        $left = $this->primary();
        while (true) {
            if ($this->accept('*')) {
                $left = ['op', '*', $left, $this->primary()];
            } elseif ($this->accept('/')) {
                $left = ['op', '/', $left, $this->primary()];
            } elseif ($this->accept('%')) {
                $left = ['op', '%', $left, $this->primary()];
            } else {
                return $left;
            }
        }
    }

    /** @return list<mixed> */
    private function primary(): array
    {
        [$kind, $value] = $this->tokens[$this->at] ?? ['', ''];
        if ($kind === 'number' || $kind === 'string') {
            $this->at++;
            return $this->castSuffix(is_float($value) ? ['val', $value, $this->tokens[$this->at - 1][2]] : ['val', $value]);
        }
        if ($kind === 'quoted' && ($this->tokens[$this->at][2] ?? false) && !$this->is('.', 1)) {
            $this->at++;
            return ['val', $value];
        }
        if ($kind === 'param') {
            $this->at++;
            $key = $value === '?' ? $this->positional++ : substr((string) $value, 1);
            if (!array_key_exists($key, $this->parameters)) {
                throw new DatabaseFailure('syntax', "SQLSTATE[HY093]: Invalid parameter number: parameter was not defined", 'HY093');
            }
            $parameter = $this->parameters[$key];
            // Doctrine binds a list to `IN (:ids)`.
            return is_array($parameter) ? ['list', $parameter] : $this->castSuffix(['val', $parameter]);
        }
        if ($this->accept('-')) {
            return ['op', '-', ['val', 0], $this->primary()];
        }
        if ($this->accept('(')) {
            if ($this->is('select')) {
                $select = $this->select();
                $this->expect(')');
                return ['sub', $select];
            }
            $expression = $this->expression();
            $this->expect(')');
            return $this->castSuffix($expression);
        }
        if ($kind === 'name') {
            switch (strtolower((string) $value)) {
                case 'null':
                    $this->at++;
                    return ['val', null];
                case 'true':
                    $this->at++;
                    return ['val', self::$isPostgres ? true : 1];
                case 'false':
                    $this->at++;
                    return ['val', self::$isPostgres ? false : 0];
                case 'current_timestamp':
                    $this->at++;
                    if ($this->accept('(')) {
                        $this->expect(')');
                    }
                    return ['fn', 'now', [], false];
                case 'exists':
                    $this->at++;
                    $this->expect('(');
                    $select = $this->select();
                    $this->expect(')');
                    return ['exists', $select];
                case 'binary':
                    if (in_array($this->tokens[$this->at + 1][0] ?? '', ['name', 'quoted', 'string', 'param'], true)) {
                        $this->at++;
                        return ['collate', $this->primary(), true];
                    }
                    break;
                case 'case':
                    return $this->case();
                case 'current_date':
                    $this->at++;
                    return ['fn', 'current_date', [], false];
                case 'extract':
                    if (!$this->is('(', 1)) {
                        break;
                    }
                    $this->at += 2;
                    $part = strtolower($this->name());
                    $this->expect('from');
                    $from = $this->expression();
                    $this->expect(')');
                    return $this->castSuffix(['fn', $part === 'epoch' ? 'unix_timestamp' : $part, [$from], false]);
                case 'interval':
                    $this->at++;
                    [$kind, $text] = $this->tokens[$this->at] ?? ['', ''];
                    if ($kind === 'string' && Interval::measure((string) ($this->tokens[$this->at + 1][1] ?? '')) === null) {
                        $this->at++;
                        $interval = Interval::read($text) ?? throw $this->fail();
                        return $interval->months === 0 ? ['interval', ['val', $interval->seconds], 1] : ($interval->seconds === 0 ? ['interval', ['val', $interval->months], 'month'] : throw $this->fail());
                    }
                    $amount = $this->primary();
                    $unit = Interval::measure($this->name()) ?? throw $this->fail();
                    return ['interval', $unit[1] === 1 ? $amount : ['op', '*', $amount, ['val', $unit[1]]], $unit[0]];
            }
            if ($this->is('(', 1)) {
                $this->at += 2;
                if (strcasecmp((string) $value, 'values') === 0) {
                    // In ON DUPLICATE KEY UPDATE: what the insert would have written.
                    $name = $this->name();
                    $this->expect(')');
                    return ['col', "excluded.{$name}"];
                }
                $isDistinct = $this->accept('distinct');
                [$arguments, $order] = [[], null];
                while (!$this->accept(')')) {
                    $arguments[] = $this->accept('*') ? ['*'] : $this->expression();
                    if (strcasecmp((string) $value, 'cast') === 0 && $this->accept('as')) {
                        $type = strtolower($this->name());
                        $arguments[] = ['val', $type];
                        $scale = 0;
                        if ($this->accept('(')) {
                            $this->at++;
                            $scale = $this->accept(',') ? (int) ($this->tokens[$this->at++][1] ?? 0) : 0;
                            $this->expect(')');
                        }
                        while (!$this->is(')') && isset($this->tokens[$this->at])) {
                            $this->at++;
                        }
                        if ($type === 'decimal' || $type === 'numeric') {
                            $arguments[] = ['val', $scale];
                        }
                    }
                    if ($this->accept('order', 'by')) {
                        $order = $this->order();
                    }
                    if (strcasecmp((string) $value, 'group_concat') === 0 && $this->accept('separator')) {
                        $arguments[] = ['val', $this->tokens[$this->at++][1] ?? throw $this->fail()];
                    }
                    if (!$this->accept(',') && !$this->is(')')) {
                        // substring(a from 1 for 2)
                        if (!$this->accept('from') && !$this->accept('for')) {
                            throw $this->fail();
                        }
                    }
                }
                if (in_array(strtolower((string) $value), Database::AGGREGATES, true) && $this->accept('filter')) {
                    $this->expect('(', 'where');
                    $condition = $this->expression();
                    $this->expect(')');
                    // An aggregate leaves out the rows without a value.
                    $arguments = [['case', null, [[$condition, $arguments === [['*']] ? ['val', 1] : $arguments[0]]], ['val', null]]];
                }
                if ($this->accept('over')) {
                    return $this->castSuffix(['fn', strtolower((string) $value), $arguments, $isDistinct, $order, $this->window()]);
                }
                if ($order !== null && !in_array(strtolower((string) $value), Database::AGGREGATES, true)) {
                    throw new NotModelled('ORDER BY inside of a function of SQL that is not an aggregate is not modelled');
                }
                return $this->castSuffix(['fn', strtolower((string) $value), $arguments, $isDistinct, ...($order === null ? [] : [$order])]);
            }
        }
        $isExcluded = self::$isPostgres && $this->is('excluded');
        $name = $isExcluded ? strtolower($this->name()) : $this->name();
        while ($this->accept('.')) {
            $name .= '.' . $this->name();
        }
        return $this->castSuffix(['col', $name]);
    }

    /**
     * @param list<mixed> $expression
     * @return list<mixed>
     */
    private function castSuffix(array $expression): array
    {
        while (true) {
            if ($this->accept('::')) {
                $expression = $this->castTo($expression);
            } elseif ($this->is('->') || $this->is('->>')) {
                $operator = $this->is('->') ? '->' : '->>';
                $this->at++;
                [$kind, $key] = $this->tokens[$this->at++] ?? ['', ''];
                if ($kind === 'param') {
                    $this->at--;
                    $key = $this->primary()[1];
                } elseif ($kind !== 'string' && $kind !== 'number') {
                    throw $this->fail();
                }
                $expression = ['fn', $operator, [$expression, ['val', $key]], false];
            } elseif ($this->accept('collate')) {
                $expression = ['collate', $expression, Collation::isExact($this->name())];
            } else {
                return $expression;
            }
        }
    }

    /**
     * `value::numeric(10, 2)`
     *
     * @param list<mixed> $expression
     * @return list<mixed>
     */
    private function castTo(array $expression): array
    {
        $type = strtolower($this->name());
        foreach ([['double', 'precision'], ['character', 'varying'], ['timestamp', 'without', 'time', 'zone'], ['timestamp', 'with', 'time', 'zone']] as $words) {
            if ($words[0] === $type) {
                $this->accept(...array_slice($words, 1));
            }
        }
        $sizes = [];
        if ($this->accept('(')) {
            do {
                $sizes[] = (int) ($this->tokens[$this->at++][1] ?? 0);
            } while ($this->accept(','));
            $this->expect(')');
        }
        $this->accept('[]');
        if ($type === 'interval') {
            $interval = $expression[0] === 'val' && is_string($expression[1]) ? Interval::read($expression[1]) : null;
            return $interval === null ? ['fn', 'interval', [$expression], false] : ($interval->months === 0 ? ['interval', ['val', $interval->seconds], 1] : ['interval', ['val', $interval->months], 'month']);
        }
        return ['fn', 'cast', [$expression, ['val', $type], ...(in_array($type, ['numeric', 'decimal'], true) && $sizes !== [] ? [['val', $sizes[1] ?? 0]] : [])], false];
    }

    /** @return list<mixed> */
    private function case(): array
    {
        $this->expect('case');
        $subject = $this->is('when') ? null : $this->expression();
        $arms = [];
        while ($this->accept('when')) {
            $when = $this->expression();
            $this->expect('then');
            $arms[] = [$when, $this->expression()];
        }
        $else = $this->accept('else') ? $this->expression() : ['val', null];
        $this->expect('end');
        return ['case', $subject, $arms, $else];
    }
}
