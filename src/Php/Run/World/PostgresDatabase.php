<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * The database as PostgreSQL has it. What is different from MySQL, and matters to programs that run
 * at the same time:
 *
 * - A statement sees what was committed when it began, also after it waited. A row that it waited for
 *   is read again, and its condition tried again, but the rest stays as it was. From repeatable read on,
 *   a row that another transaction changed since is an error instead.
 * - There are no locks of gaps: nothing but a unique key keeps others from adding a row.
 * - Row locks have four strengths. A foreign key takes the weakest one.
 * - An error ends the transaction: whatever comes before a rollback fails, and a commit rolls back in silence.
 *
 * Serializable is stricter here than in PostgreSQL: a transaction that wrote something fails when one of the rows
 * it looked for was changed meanwhile. So all that commits is as if done one after the other, as there,
 * but some that would commit there fail here, which a program has to be ready for anyway.
 *
 * A transaction in `$state` has these besides: `aborted`; `implicit`, for a statement alone; `statement`, the rows a
 * statement that waits saw; `touched`, the rows that others changed since; `ids`, the numbers that an insert that waits took;
 * `free`, the row of it that nothing was in the way of; `stale`, whether what it read was changed; and `floor`, the savepoint it went back to last, which is still there.
 */
final class PostgresDatabase extends Database
{
    private const array SIZES = [2 => 'smallint', 1 => 'smallint', 3 => 'integer', 4 => 'integer', 8 => 'bigint'];
    private const array NAMES = ['int' => 'integer', 'decimal' => 'numeric', 'float' => 'double precision', 'bool' => 'boolean', 'string' => 'character varying', 'datetime' => 'timestamp without time zone', 'date' => 'date'];
    /** Functions of MySQL that applications write by mistake. */
    private const array MISSING = ['if', 'date_format', 'ifnull', 'curdate', 'date_add', 'date_sub', 'adddate', 'subdate', 'get_lock', 'release_lock', 'utc_timestamp', 'group_concat'];

    /** @var array<string, array<int, array<string, mixed>>> the rows that the statement sees */
    private array $base = [];
    /** @var array<string, array<int, array<string, mixed>|null>> what its transaction had written when it began */
    private array $own = [];
    /** @var list<int>|null */
    private ?array $ids = null;
    /** The row of an insert that waits, once nothing was in the way of its ON CONFLICT. */
    private ?int $free = null;

    protected int $nulls = -1;

    public function __construct()
    {
        Sql::$isPostgres = true;
    }

    // Transactions

    public function begin(int $process, ?string $isolation = null): void
    {
        parent::begin($process, $isolation);
        $this->state['tx'][$process] += ['aborted' => false, 'implicit' => false, 'statement' => null, 'touched' => [], 'ids' => null, 'free' => null, 'stale' => false, 'floor' => null];
    }

    /** SET TRANSACTION ISOLATION LEVEL, which has to come before everything else in the transaction. */
    public function isolate(int $process, string $isolation, bool $hasSent, bool $isInSavepoint): void
    {
        $this->needHealthy($process);
        if ($this->state['tx'][$process]['isolation'] === $isolation) {
            return;
        }
        if ($hasSent || $isInSavepoint) {
            $this->abort($process);
            throw Postgres::fail('transaction', '25001', 'Active sql transaction', 'SET TRANSACTION ISOLATION LEVEL ' . ($hasSent ? 'must be called before any query' : 'must not be called in a subtransaction'));
        }
        $this->state['tx'][$process]['isolation'] = $isolation;
    }

    public function isOpen(int $process): bool
    {
        return isset($this->state['tx'][$process]) && !$this->state['tx'][$process]['implicit'];
    }

    public function commit(int $process): array
    {
        $tx = $this->state['tx'][$process] ?? null;
        if ($tx === null) {
            return [];
        }
        if ($tx['aborted']) {
            self::$notes['A transaction in which a statement had failed was committed: PostgreSQL rolls it back then, and tells the program nothing'] = true;
            $this->close($process);
            return [];
        }
        if ($tx['stale'] && $tx['writes'] !== []) {
            $this->close($process);
            throw Postgres::isNotSerialized('read/write dependencies among transactions');
        }
        $this->tellOthers($process, $tx['writes']);
        return parent::commit($process);
    }

    /**
     * Notes the rows that change in the transactions that saw them before.
     *
     * @param array<string, array<int, array<string, mixed>|null>> $writes
     */
    private function tellOthers(int $process, array $writes): void
    {
        foreach ($this->state['tx'] as $other => $tx) {
            if ($other === $process || ($tx['statement'] === null && $tx['snapshot'] === null)) {
                continue;
            }
            foreach ($writes as $table => $rows) {
                foreach ($rows as $key => $row) {
                    // Whether a foreign key can still use it: not when it was locked FOR UPDATE too, even if its key is the same.
                    $isOther = $row === null || ($this->state['locks']["{$table}#{$key}"][1][$process] ?? 0) === Postgres::STRENGTH['update'];
                    $this->state['tx'][$other]['touched'][$table][$key] = $isOther || ($this->state['tx'][$other]['touched'][$table][$key] ?? false);
                    $this->state['tx'][$other]['stale'] = $this->state['tx'][$other]['stale'] || ($tx['isolation'] === self::SERIALIZABLE && $this->isRead($table, array_filter([$row, $this->state['tables'][$table][$key] ?? null]), $other));
                }
                if ($rows !== []) {
                    ksort($this->state['tx'][$other]['touched'][$table]);
                }
            }
            ksort($this->state['tx'][$other]['touched']);
        }
    }

    /**
     * Whether a transaction looked for one of these versions of a row.
     *
     * @param array<array<string, mixed>> $rows
     */
    private function isRead(string $table, array $rows, int $process): bool
    {
        foreach ($this->state['tx'][$process]['gaps'] as [$read, $alias, $where]) {
            foreach ($read === $table ? $rows : [] as $row) {
                if ($where === null || self::isTrue($this->evaluate($where, self::envOf($table, $alias, $row), $process))) {
                    return true;
                }
            }
        }
        return false;
    }

    protected function lockGap(string $table, string $alias, ?array $where, int $process): void
    {
        if (($this->state['tx'][$process]['isolation'] ?? null) === self::SERIALIZABLE) {
            parent::lockGap($table, $alias, $where, $process);
        }
    }

    public function savepoint(int $process, ?string $name = null): void
    {
        $this->needHealthy($process);
        $tx = $this->state['tx'][$process];
        $this->keep($process, [$tx['writes'], $tx['pushes'], $this->getOwnLocks($process), $tx['left']], $name);
    }

    public function release(int $process, ?string $name = null): void
    {
        $this->needHealthy($process);
        parent::release($process, $name);
        $this->state['tx'][$process]['floor'] = null;
    }

    public function rollBackToSavepoint(int $process, ?string $name = null): void
    {
        $saved = $this->take($process, $name);
        $this->restore($process, $saved);
        $this->state['tx'][$process] = ['aborted' => false, 'floor' => $saved] + $this->state['tx'][$process];
    }

    protected function hasNoSavepoint(int $process, string $name): DatabaseFailure
    {
        $this->abort($process);
        return Postgres::fail('savepoint', '3B001', 'Invalid savepoint specification', 'savepoint "' . strtolower($name) . '" does not exist');
    }

    private function needHealthy(int $process): void
    {
        if ($this->state['tx'][$process]['aborted'] ?? false) {
            throw Postgres::isAborted();
        }
    }

    /** @param array{array<string, mixed>, list<mixed>, array<string, int>, array<string, list<array{int, array<string, mixed>}>>} $saved */
    private function restore(int $process, array $saved): void
    {
        [$writes, $pushes, $locks, $left] = $saved;
        $this->state['tx'][$process] = ['writes' => $writes, 'left' => $left, 'pushes' => $pushes, 'statement' => null, 'ids' => null, 'free' => null] + $this->state['tx'][$process];
        // The locks taken since are given back.
        foreach ($this->state['locks'] as $name => [$mode, $holders]) {
            if ($mode === 'session' || !isset($holders[$process])) {
                continue;
            }
            unset($holders[$process]);
            $holders += isset($locks[$name]) ? [$process => $locks[$name]] : [];
            ksort($holders);
            $this->state['locks'][$name] = [$mode, $holders];
            if ($holders === []) {
                unset($this->state['locks'][$name]);
            }
        }
    }

    /** @return array<string, int|true> */
    private function getOwnLocks(int $process): array
    {
        return array_map(static fn (array $lock) => $lock[1][$process], array_filter($this->state['locks'], static fn (array $lock) => $lock[0] !== 'session' && isset($lock[1][$process])));
    }

    /** What an error does to a transaction. */
    private function abort(int $process): void
    {
        $tx = $this->state['tx'][$process] ?? null;
        if ($tx === null) {
            return;
        }
        if ($tx['implicit']) {
            $this->close($process);
            return;
        }
        $saved = $tx['saved'][count($tx['saved']) - 1] ?? $tx['floor'];
        $this->restore($process, $saved ?? [[], [], [], []]);
        $this->state['tx'][$process]['aborted'] = true;
        if ($saved === null) {
            // Nothing of it matters any more.
            $this->state['tx'][$process] = ['snapshot' => null, 'touched' => [], 'gaps' => [], 'stale' => false] + $this->state['tx'][$process];
        }
    }

    public function endForDeadlock(int $process): DatabaseFailure
    {
        $this->abort($process);
        return Postgres::fail('deadlock', '40P01', 'Deadlock detected', 'deadlock detected');
    }

    public function refuse(int $process, DatabaseFailure $failure): DatabaseFailure
    {
        if ($failure->sqlState === 'HY093') {
            // PDO sent nothing.
            return $failure;
        }
        if (($this->state['tx'][$process]['aborted'] ?? false)) {
            return Postgres::isAborted();
        }
        $this->abort($process);
        return Postgres::translate($failure);
    }

    // Statements

    public function run(int $process, array $statement): mixed
    {
        $isAlone = !isset($this->state['tx'][$process]);
        if ($isAlone) {
            $this->begin($process);
            $this->state['tx'][$process]['implicit'] = true;
        }
        $this->needHealthy($process);
        $isAlone = $this->state['tx'][$process]['implicit'];
        $hasSnapshot = $this->state['tx'][$process]['isolation'] !== self::READ_COMMITTED;
        if ($hasSnapshot) {
            $this->state['tx'][$process]['snapshot'] ??= $this->state['tables'];
        }
        $this->isStrict = true;
        $before = $this->state;
        $tx = $before['tx'][$process];
        $this->base = $tx['snapshot'] ?? $tx['statement'] ?? $this->state['tables'];
        $this->own = $tx['writes'];
        [$this->ids, $this->free] = [$tx['ids'], $tx['free']];
        try {
            $result = parent::run($process, $statement);
        } catch (DatabaseFailure $failure) {
            $this->abort($process);
            throw Postgres::translate($failure);
        } catch (Blocked $blocked) {
            $taken = array_filter($this->state['locks'], static fn (array $lock) => $lock[0] !== 'session') + $before['locks'];
            ksort($taken);
            $next = $this->state['next'];
            $this->state = ['locks' => $taken, 'next' => $next] + $before;
            $this->state['tx'][$process] = ['ids' => $this->ids, 'free' => $this->free] + $this->state['tx'][$process];
            if (!$hasSnapshot) {
                $this->state['tx'][$process]['statement'] = $this->base;
            }
            throw new Blocked($blocked->by, $blocked->on, $this->state);
        }
        $this->state['tx'][$process] = ['statement' => null, 'ids' => null, 'free' => null] + $this->state['tx'][$process];
        if (!$hasSnapshot) {
            $this->state['tx'][$process]['touched'] = [];
        }
        if ($isAlone) {
            $this->commit($process);
        }
        return $result;
    }

    protected function view(string $table, int $process, bool $isCurrent): array
    {
        $this->needTable($table);
        return $this->arrange($table, self::apply($this->base[$table] ?? [], $this->own[$table] ?? []));
    }

    /** @return array<int, array<string, mixed>> the newest rows, with what the transaction wrote */
    private function getNewest(string $table, int $process): array
    {
        return self::apply($this->state['tables'][$table] ?? [], $this->state['tx'][$process]['writes'][$table] ?? []);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>|null> $writes
     * @return array<int, array<string, mixed>>
     */
    private static function apply(array $rows, array $writes): array
    {
        foreach ($writes as $key => $row) {
            if ($row === null) {
                unset($rows[$key]);
            } else {
                $rows[$key] = $row;
            }
        }
        ksort($rows);
        return $rows;
    }

    private function hasSnapshot(int $process): bool
    {
        return $this->state['tx'][$process]['isolation'] !== self::READ_COMMITTED;
    }

    /**
     * Locks a row as it is now.
     *
     * @return array<string, mixed>|null the row, or null when it is gone
     * @throws Blocked
     */
    private function acquire(string $table, int $key, string $mode, int $process): ?array
    {
        $row = $this->getNewest($table, $process)[$key] ?? null;
        $touched = $this->hasSnapshot($process) ? $this->state['tx'][$process]['touched'][$table][$key] ?? null : null;
        if ($touched === false && $mode === 'key-share') {
            // The key is the same, and that is all it asks for.
            $row = $this->base[$table][$key] ?? $row;
        } elseif ($touched !== null) {
            throw Postgres::isNotSerialized('concurrent ' . ($row === null ? 'delete' : 'update'));
        }
        if ($row === null) {
            return null;
        }
        $by = $this->getHolders($table, $key, $mode, $process);
        if ($by !== []) {
            throw new Blocked($by, "a row of {$table}");
        }
        $name = "{$table}#{$key}";
        $holders = $this->state['locks'][$name][1] ?? [];
        $holders[$process] = max($holders[$process] ?? 0, Postgres::STRENGTH[$mode]);
        ksort($holders);
        $this->state['locks'][$name] = ['row', $holders];
        ksort($this->state['locks']);
        return $row;
    }

    protected function getHolders(string $table, int|string $key, string $mode, int $process): array
    {
        $by = [];
        foreach ($this->state['locks']["{$table}#{$key}"][1] ?? [] as $other => $strength) {
            if ($other !== $process && $strength + Postgres::STRENGTH[$mode] >= 5) {
                $by[$other] = true;
            }
        }
        return $by;
    }

    protected function write(string $table, int $key, ?array $row, int $process): void
    {
        $this->noteLeft($table, $key, $row, $process);
        if ($row === null && !isset($this->state['tables'][$table][$key])) {
            // It was never there for others.
            unset($this->state['tx'][$process]['writes'][$table][$key]);
            if ($this->state['tx'][$process]['writes'][$table] === []) {
                unset($this->state['tx'][$process]['writes'][$table]);
            }
            return;
        }
        $this->state['tx'][$process]['writes'][$table][$key] = $row;
        ksort($this->state['tx'][$process]['writes'][$table]);
        ksort($this->state['tx'][$process]['writes']);
    }

    protected function insert(array $statement, int $process): array
    {
        $table = $statement['table'];
        $this->needTable($table);
        $rows = $this->getInserted($statement, $process);
        $id = $this->schema[$table]['id'];
        $keys = $this->getKeys($table);
        $target = $keys;
        if (isset($statement['by'])) {
            $target = array_values(array_filter($keys, static fn (array $key) => array_diff($key, $statement['by']) === [] && array_diff($statement['by'], $key) === []));
            if ($target === [] && $this->schema[$table]['columns'] !== null) {
                throw Postgres::fail('syntax', '42P10', 'Invalid column reference', 'there is no unique or exclusion constraint matching the ON CONFLICT specification');
            }
        } elseif ($statement['conflict'] === 'update') {
            throw Postgres::fail('syntax', '42601', 'Syntax error', 'ON CONFLICT DO UPDATE requires inference specification or constraint name');
        }
        // One that waited goes on with the numbers it took.
        $free = $this->ids ??= [];
        $ids = $written = $affected = [];
        foreach ($rows as $i => $values) {
            foreach (array_keys($this->schema[$table]['columns'] === null ? [] : array_diff_key($values, $this->schema[$table]['columns'])) as $name) {
                throw Postgres::fail('column', '42703', 'Undefined column', "column \"{$name}\" of relation \"{$table}\" does not exist");
            }
            $given = array_map(fn (array $expression) => $this->evaluate($expression, ['rows' => [], 'outer' => null], $process), $values);
            $isAutomatic = $id !== null && !isset($given[$id]);
            if ($isAutomatic && $free === []) {
                $free[] = $this->ids[] = $this->state['next'][$table]++;
            }
            $row = $this->complete($table, $given, $isAutomatic, false, $i + 1, count($rows));
            if ($isAutomatic) {
                $row[$id] = array_shift($free);
            } elseif ($id !== null && $process === 0 && is_int($row[$id])) {
                // setUp() stands for all that happened before. For anyone else, a number that is given leaves the sequence as it is.
                $this->state['next'][$table] = max($this->state['next'][$table], $row[$id] + 1);
            }
            $conflict = $statement['conflict'] === null || $this->free === $i ? null : $this->findTaken($table, $row, null, $process, $target);
            if ($conflict !== null) {
                [$key] = $conflict;
                if (isset($affected[$key]) && $statement['conflict'] === 'update') {
                    throw Postgres::fail('syntax', '21000', 'Cardinality violation', "ON CONFLICT DO UPDATE command cannot affect row a second time\nHINT:  Ensure that no rows proposed for insertion within the same command have duplicate constrained values.");
                }
                if ($this->hasSnapshot($process) && !isset($this->state['tx'][$process]['writes'][$table][$key]) && (!isset($this->base[$table][$key]) || isset($this->state['tx'][$process]['touched'][$table][$key]))) {
                    throw Postgres::isNotSerialized('concurrent update');
                }
                if ($statement['conflict'] === 'ignore') {
                    continue;
                }
                $mode = array_intersect(array_map(strval(...), array_keys($statement['set'])), array_merge([], ...$keys)) === [] ? 'no-key-update' : 'update';
                $old = $this->acquire($table, $key, $mode, $process) ?? throw new \LogicException('A row that is there is gone');
                $env = ['rows' => [$table => $old, 'excluded' => $row], 'of' => [$table => $table, 'excluded' => $table], 'outer' => null];
                if (($statement['where'] ?? null) !== null && !self::isTrue($this->evaluate($statement['where'], $env, $process))) {
                    continue;
                }
                $new = $old;
                foreach ($statement['set'] as $column => $expression) {
                    $new[$column] = $this->store($table, (string) $column, $this->evaluate($expression, $env, $process));
                }
                $this->needFree($table, $new, $key, $process);
                $this->write($table, $key, $new, $process);
                $affected[$key] = true;
                $ids[] = $id === null ? null : $new[$id];
                $written[] = [$new, $old];
                continue;
            }
            $this->free = $statement['conflict'] === null ? null : $i;
            $this->needFree($table, $row, null, $process);
            $key = $this->state['row'][$table]++;
            $this->write($table, $key, $row, $process);
            $affected[$key] = true;
            $ids[] = $id === null ? null : $row[$id];
            $written[] = [$row, []];
        }
        foreach ($written as [$new, $old]) {
            $this->checkParents($table, $new, $old, $process);
        }
        $result = ['ids' => $ids, 'count' => count($written)];
        return isset($statement['returning']) ? $result + ['rows' => $this->project($statement['returning'], array_column($written, 0), $table, $table, $process)] : $result;
    }

    protected function complete(string $table, array $row, bool $isAutomatic, bool $ignores, int $at, int $count): array
    {
        $columns = $this->schema[$table]['columns'];
        $id = $this->schema[$table]['id'];
        if ($columns === null) {
            return parent::complete($table, $row, $isAutomatic, $ignores, $at, $count);
        }
        foreach (array_keys($row) as $name) {
            if (!isset($columns[$name])) {
                throw Postgres::fail('column', '42703', 'Undefined column', "column \"{$name}\" of relation \"{$table}\" does not exist");
            }
        }
        $complete = [];
        foreach ($columns as $name => $column) {
            $complete[$name] = match (true) {
                $isAutomatic && $name === $id => null,
                array_key_exists($name, $row) => $this->store($table, $name, $row[$name]),
                $column['default'] !== null => $this->store($table, $name, $column['default'] === ['now'] ? gmdate('Y-m-d H:i:s', $this->now) : $column['default']),
                default => $this->store($table, $name, null),
            };
        }
        return $complete;
    }

    protected function store(string $table, string $name, mixed $value, bool $isStrict = true, bool $fillsNull = false, int $at = 1): mixed
    {
        $columns = $this->schema[$table]['columns'];
        if ($columns === null) {
            return is_bool($value) ? (int) $value : ($value instanceof Decimal ? (string) $value : $value);
        }
        $column = $columns[$name] ?? throw Postgres::fail('column', '42703', 'Undefined column', "column \"{$name}\" of relation \"{$table}\" does not exist");
        if ($value === null) {
            return $column['nullable'] || $name === $this->schema[$table]['id'] ? null : throw Postgres::fail('null', '23502', 'Not null violation', "null value in column \"{$name}\" of relation \"{$table}\" violates not-null constraint");
        }
        if (is_array($value)) {
            $value = json_encode($value, JSON_THROW_ON_ERROR);
        }
        if ($column['isBool'] ?? false) {
            return (int) self::toBool($value);
        }
        switch ($column['type']) {
            case 'int':
                $size = $column['size'] ?? 8;
                $whole = self::align($value, 'int');
                $whole = $whole instanceof Decimal ? $whole->rescale(0)->units : (is_float($whole) ? round($whole) : $whole);
                if (is_float($whole) || ($size < 8 && ($whole >= 2 ** ($size === 3 ? 31 : max(15, 8 * $size - 1)) || $whole < -2 ** ($size === 3 ? 31 : max(15, 8 * $size - 1))))) {
                    throw Postgres::fail('range', '22003', 'Numeric value out of range', self::SIZES[$size] . ' out of range');
                }
                return $whole;
            case 'decimal':
                $decimal = self::align($value, 'decimal');
                $decimal = ($decimal instanceof Decimal ? $decimal : (Decimal::of(is_float($decimal) ? ColumnType::show($decimal) : $decimal) ?? throw Postgres::isNoValue('numeric', $value)))->rescale($column['scale']);
                if (isset($column['size']) && $decimal->countWhole() > $column['size'] - $column['scale']) {
                    throw Postgres::fail('range', '22003', 'Numeric value out of range', "numeric field overflow\nDETAIL:  A field with precision {$column['size']}, scale {$column['scale']} must round to an absolute value less than 10^" . ($column['size'] - $column['scale']) . '.');
                }
                return (string) $decimal;
            case 'float':
                $number = self::align($value, 'float');
                return $number instanceof Decimal ? $number->toFloat() : (float) $number;
            case 'string':
                return $this->fitText($table, $name, $column, is_bool($value) ? ($value ? 'true' : 'false') : (is_float($value) ? ColumnType::show($value) : (string) $value));
            case 'datetime':
            case 'date':
                if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d/', $value) === 1 && ColumnType::readTime($value) === null) {
                    throw Postgres::fail('range', '22008', 'Datetime field overflow', "date/time field value out of range: \"{$value}\"");
                }
                return ColumnType::convert($column, $name, $value, true, 1);
        }
        return $value;
    }

    /** @param array<string, mixed> $column */
    private function fitText(string $table, string $name, array $column, string $value): string
    {
        if (isset($column['allowed']) && !in_array($value, $column['allowed'], true)) {
            throw Postgres::fail('range', '23514', 'Check violation', "new row for relation \"{$table}\" violates check constraint \"{$table}_{$name}_check\"");
        }
        if ($column['isJson'] ?? false) {
            json_decode($value);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw Postgres::isNoValue('json', $value);
            }
            return (string) ColumnType::convert($column, $name, $value, true, 1);
        }
        $size = ($column['isBytes'] ?? false) ? null : $column['size'] ?? null;
        if ($size === null || strlen($value) <= $size || preg_match("/^.{0,{$size}}/su", $value, $match) !== 1 || $match[0] === $value) {
            return $value;
        }
        return rtrim(substr($value, strlen($match[0])), ' ') === '' ? $match[0] : throw Postgres::fail('range', '22001', 'String data, right truncated', "value too long for type character varying({$size})");
    }

    /** @return list<list<string>> the unique keys, the primary one first */
    private function getKeys(string $table): array
    {
        $id = $this->schema[$table]['id'];
        return [...($id === null ? [] : [[$id]]), ...$this->schema[$table]['unique']];
    }

    /**
     * The row that has a unique key of this one.
     *
     * @param array<string, mixed> $row
     * @param list<list<string>> $keys
     * @return array{int, list<string>}|null
     * @throws Blocked when that depends on how another transaction ends
     */
    private function findTaken(string $table, array $row, ?int $own, int $process, array $keys): ?array
    {
        $newest = $this->getNewest($table, $process);
        foreach ($keys as $columns) {
            $kinds = array_map(fn (string $column) => $this->kindOfColumn($table, $column), $columns);
            $matches = function (?array $other) use ($columns, $kinds, $row): bool {
                foreach ($columns as $i => $column) {
                    if (($other[$column] ?? null) === null || ($row[$column] ?? null) === null || self::compare($other[$column], $row[$column], $kinds[$i]) !== 0) {
                        return false;
                    }
                }
                return true;
            };
            foreach ($this->state['tx'] as $other => $tx) {
                foreach ($other === $process ? [] : $tx['writes'][$table] ?? [] as $key => $pending) {
                    if ($key !== $own && ($matches($pending) || $matches($newest[$key] ?? null))) {
                        throw new Blocked([$other => true], "a unique key of {$table}");
                    }
                }
                foreach ($other === $process ? [] : $tx['left'][$table] ?? [] as [, $left]) {
                    if ($matches($left)) {
                        throw new Blocked([$other => true], "a unique key of {$table}");
                    }
                }
            }
            foreach ($newest as $key => $other) {
                if ($key !== $own && $matches($other)) {
                    return [$key, $columns];
                }
            }
        }
        return null;
    }

    protected function nameKey(string $table, array $columns): string
    {
        $name = isset($this->schema[$table]['names']) ? parent::nameKey($table, $columns) : null;
        return match ($name) {
            'PRIMARY' => "{$table}_pkey",
            null => $columns === [$this->schema[$table]['id']] ? "{$table}_pkey" : "{$table}_" . implode('_', $columns) . '_key',
            default => $name,
        };
    }

    /** @param array<string, mixed> $row */
    private function needFree(string $table, array $row, ?int $own, int $process): void
    {
        $taken = $this->findTaken($table, $row, $own, $process, $this->getKeys($table));
        if ($taken !== null) {
            $columns = $taken[1];
            $name = $this->nameKey($table, $columns);
            throw Postgres::fail('unique', '23505', 'Unique violation', "duplicate key value violates unique constraint \"{$name}\"\nDETAIL:  Key (" . implode(', ', $columns) . ')=(' . implode(', ', array_map(static fn (string $column) => $row[$column], $columns)) . ') already exists.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $old what it was; what did not change is right already
     */
    private function checkParents(string $table, array $row, array $old, int $process): void
    {
        foreach ($this->schema[$table]['foreign'] as $foreign) {
            $value = $row[$foreign['column']] ?? null;
            if ($value === null || !isset($this->schema[$foreign['table']]) || ($old !== [] && $old[$foreign['column']] === $value)) {
                continue;
            }
            $kind = $this->kindOfColumn($foreign['table'], $foreign['on']);
            $newest = $this->getNewest($foreign['table'], $process);
            $isFound = false;
            foreach ($this->hasSnapshot($process) ? self::apply($this->base[$foreign['table']] ?? [], $this->state['tx'][$process]['writes'][$foreign['table']] ?? []) : $newest as $key => $parent) {
                if (self::compare($parent[$foreign['on']] ?? null, $value, $kind) !== 0) {
                    continue;
                }
                if (!isset($newest[$key]) || ($this->hasSnapshot($process) && ($this->state['tx'][$process]['touched'][$foreign['table']][$key] ?? false))) {
                    throw Postgres::isNotSerialized('concurrent ' . (isset($newest[$key]) ? 'update' : 'delete'));
                }
                $isFound = true;
                if (!isset($this->state['tables'][$foreign['table']][$key])) {
                    // Nobody else can see it.
                    break;
                }
                $by = $this->getHolders($foreign['table'], $key, 'key-share', $process);
                if ($by !== []) {
                    throw new Blocked($by, "a row of {$foreign['table']}");
                }
                $name = "{$foreign['table']}#{$key}";
                $holders = ($this->state['locks'][$name][1] ?? []) + [$process => Postgres::STRENGTH['key-share']];
                ksort($holders);
                $this->state['locks'][$name] = ['row', $holders];
                ksort($this->state['locks']);
                break;
            }
            if (!$isFound) {
                throw Postgres::fail('foreign', '23503', 'Foreign key violation', "insert or update on table \"{$table}\" violates foreign key constraint \"{$table}_{$foreign['column']}_fkey\"\nDETAIL:  Key ({$foreign['column']})=({$value}) is not present in table \"{$foreign['table']}\".");
            }
        }
    }

    /**
     * The rows that an update or delete finds, as it sees them.
     *
     * @param array<string, mixed> $statement
     * @return array<int, array<string, mixed>>
     */
    protected function match(array $statement, int $process): array
    {
        [$table, $alias] = [$statement['table'], $statement['alias'] ?? $statement['table']];
        $rows = array_filter($this->view($table, $process, false), fn (array $row) => $this->isMeant($statement, $row, $process));
        if (($statement['order'] ?? []) !== []) {
            $envs = $this->sort(array_map(static fn (array $row) => self::envOf($table, $alias, $row), $rows), $statement['order'], $process);
            $rows = array_map(static fn (array $env) => $env['rows'][$alias], $envs);
        }
        if (($statement['joins'] ?? []) === []) {
            $this->lockGap($table, $alias, $statement['where'], $process);
        }
        return ($statement['limit'] ?? null) === null ? $rows : array_slice($rows, 0, (int) $this->evaluate($statement['limit'], ['rows' => [], 'outer' => null], $process), true);
    }

    /**
     * @param array<string, mixed> $statement
     * @param array<string, mixed> $row
     */
    private function isMeant(array $statement, array $row, int $process): bool
    {
        return $this->findEnv($statement, $row, $process) !== null;
    }

    protected function update(array $statement, int $process): mixed
    {
        [$table, $alias] = [$statement['table'], $statement['alias'] ?? $statement['table']];
        $columns = array_unique(array_merge([], ...$this->getKeys($table)));
        // All of them read what the row was before.
        $change = function (array $row) use ($statement, $table, $process): array {
            $new = $row;
            $env = $this->findEnv(($statement['joins'] ?? []) === [] ? ['where' => null] + $statement : $statement, $row, $process) ?? [];
            foreach ($statement['set'] as $column => $expression) {
                $new[$column] = $this->store($table, (string) $column, $this->evaluate($expression, $env, $process));
            }
            return $new;
        };
        $modeOf = static fn (array $row, array $new) => array_filter($columns, static fn (string $column) => ($row[$column] ?? null) !== ($new[$column] ?? null)) === [] ? 'no-key-update' : 'update';
        $changed = [];
        foreach ($this->match($statement, $process) as $key => $row) {
            $new = $change($row);
            $newest = $this->acquire($table, $key, $modeOf($row, $new), $process);
            if ($newest !== null && $newest !== $row) {
                $newest = $this->isMeant($statement, $newest, $process) ? $newest : null;
                $new = $newest === null ? [] : $change($newest);
                $newest === null || $this->acquire($table, $key, $modeOf($newest, $new), $process);
            }
            if ($newest === null) {
                continue;
            }
            if ($modeOf($newest, $new) === 'update') {
                $this->needFree($table, $new, $key, $process);
            }
            // Also one that stays as it is gets a new version.
            $this->write($table, $key, $new, $process);
            $changed[] = [$new, $newest, isset($statement['returning']) ? $this->findEnv($statement, $newest, $process) ?? [] : []];
        }
        $alias = $statement['alias'] ?? $table;
        foreach ($changed as [$new, $old]) {
            $this->checkParents($table, $new, $old, $process);
        }
        return isset($statement['returning']) ? array_map(fn (array $one) => $this->readColumns($statement['returning'], ['rows' => [$alias => $one[0]] + $one[2]['rows']] + $one[2], $process), $changed) : count($changed);
    }

    protected function delete(array $statement, int $process): mixed
    {
        $table = $statement['table'];
        $removed = $envs = [];
        foreach ($this->match($statement, $process) as $key => $row) {
            $newest = $this->acquire($table, $key, 'update', $process);
            if ($newest !== null && ($newest === $row || $this->isMeant($statement, $newest, $process))) {
                $this->write($table, $key, null, $process);
                $removed[] = $newest;
                $envs[] = isset($statement['returning']) ? $this->findEnv($statement, $newest, $process) ?? [] : [];
            }
        }
        foreach ($removed as $row) {
            $this->removeChildren($table, $row, $process);
        }
        return isset($statement['returning']) ? array_map(fn (array $env) => $this->readColumns($statement['returning'], $env, $process), $envs) : count($removed);
    }

    /** @param array<string, mixed> $row */
    private function removeChildren(string $table, array $row, int $process): void
    {
        foreach ($this->schema as $child => $schema) {
            foreach ($schema['foreign'] as $foreign) {
                $value = $foreign['table'] === $table ? $row[$foreign['on']] ?? null : null;
                foreach ($value === null ? [] : $this->getNewest($child, $process) as $key => $other) {
                    if (($other[$foreign['column']] ?? null) === null || self::compare($other[$foreign['column']], $value, $this->kindOfColumn($table, $foreign['on'])) !== 0) {
                        continue;
                    }
                    if ($foreign['delete'] !== 'cascade' && $foreign['delete'] !== 'set null') {
                        throw Postgres::fail('foreign', '23503', 'Foreign key violation', "update or delete on table \"{$table}\" violates foreign key constraint \"{$child}_{$foreign['column']}_fkey\" on table \"{$child}\"\nDETAIL:  Key ({$foreign['on']})=({$value}) is still referenced from table \"{$child}\".");
                    }
                    if ($this->hasSnapshot($process) && !isset($this->base[$child][$key]) && !isset($this->state['tx'][$process]['writes'][$child][$key])) {
                        throw Postgres::isNotSerialized('concurrent update');
                    }
                    $newest = $this->acquire($child, $key, $foreign['delete'] === 'cascade' ? 'update' : 'no-key-update', $process);
                    $this->write($child, $key, $newest === null || $foreign['delete'] === 'cascade' ? null : [...$newest, $foreign['column'] => null], $process);
                    if ($newest !== null && $foreign['delete'] === 'cascade') {
                        $this->removeChildren($child, $newest, $process);
                    }
                }
            }
        }
    }

    // Queries

    protected function find(array $query, int $process, bool $isCurrent, array $base): array
    {
        $tables = $query['from'] === null ? [] : [$query['from'], ...array_column($query['joins'] ?? [], 1)];
        foreach ($tables as [$table, $alias]) {
            if (is_string($table) && isset($this->schema[$table])) {
                $this->lockGap($table, $alias, count($tables) === 1 && $base['outer'] === null ? $query['where'] : null, $process);
            }
        }
        return parent::find($query, $process, false, $base);
    }

    protected function select(array $query, int $process, ?array $outer = null): array
    {
        if (($query['lock'] ?? null) === null) {
            return parent::select($query, $process, $outer);
        }
        [$mode, $otherwise] = [...explode(' ', $query['lock']), null];
        $name = 'FOR ' . strtoupper(strtr($mode, '-', ' '));
        $of = $query['of'] ?? null;
        $what = match (true) {
            $query['distinct'] ?? false => 'with DISTINCT clause',
            ($query['group'] ?? []) !== [] => 'with GROUP BY clause',
            ($query['having'] ?? null) !== null => 'with HAVING clause',
            self::isGrouped($query) => 'with aggregate functions',
            default => null,
        };
        if ($what !== null) {
            throw Postgres::isRefused("{$name} is not allowed {$what}");
        }
        $before = $query['from'] === null ? [] : [$query['from'][1]];
        foreach ($query['joins'] ?? [] as [$type, [, $alias]]) {
            $empty = match ($type) { 'left' => [$alias], 'right' => $before, default => [] };
            if (array_intersect($empty, $of ?? $empty) !== []) {
                throw Postgres::isRefused("{$name} cannot be applied to the nullable side of an outer join");
            }
            $before[] = $alias;
        }
        $base = $this->envOfQuery($query, $outer);
        $count = static fn (?array $e, self $database) => $e === null ? null : (int) $database->evaluate($e, ['rows' => [], 'outer' => null], $process);
        [$offset, $limit] = [$count($query['offset'] ?? null, $this) ?? 0, $count($query['limit'] ?? null, $this)];
        $rows = [];
        // One row after the other, until there are enough: a row that another transaction changed is tried again.
        foreach ($this->collect($query, $this->find($query, $process, true, $base), $base, $process) as $env) {
            if ($limit !== null && count($rows) >= $offset + $limit) {
                break;
            }
            $isNew = false;
            foreach ($env['keys'] as $alias => [$table, $key]) {
                if ($of !== null && !in_array($alias, $of, true)) {
                    continue;
                }
                if ($otherwise !== null && $this->getHolders($table, $key, $mode, $process) !== []) {
                    if ($otherwise === 'nowait') {
                        throw Postgres::fail('lock', '55P03', 'Lock not available', "could not obtain lock on row in relation \"{$table}\"");
                    }
                    continue 2;
                }
                $newest = $this->acquire($table, $key, $mode, $process);
                if ($newest === null) {
                    continue 2;
                }
                $isNew = $isNew || $newest !== $env['rows'][$alias];
                $env['rows'][$alias] = $newest;
            }
            if ($isNew) {
                foreach ([$query['where'], ...array_map(static fn (array $join) => in_array($join[0], ['left', 'right'], true) ? null : $join[2], $query['joins'] ?? [])] as $condition) {
                    if ($condition !== null && !self::isTrue($this->evaluate($condition, $env, $process))) {
                        continue 2;
                    }
                }
            }
            $rows[] = $env;
        }
        return array_map(fn (array $env) => $this->readColumns($query['columns'], $env, $process, $outer !== null), array_slice($rows, $offset));
    }

    protected function readColumns(array $columns, array $env, int $process, bool $isInner = false): array
    {
        $row = parent::readColumns($columns, $env, $process, $isInner);
        if ($isInner) {
            return $row;
        }
        // With both of two columns of one name, each is where the statement has it.
        $names = $this->keepsSame ? array_keys($row) : [];
        $at = 0;
        foreach ($columns as $column) {
            [$expression, $alias] = $column;
            if ($expression[0] !== '*') {
                $name = $names[$at++] ?? $alias ?? $this->nameOf($expression, $column[2] ?? null);
                if (is_int($row[$name]) && $this->typeOf($expression, $env) === 'bool') {
                    $row[$name] = (bool) $row[$name];
                }
                continue;
            }
            foreach (isset($expression[1]) ? [$expression[1]] : array_keys($env['rows']) as $from) {
                $known = $this->schema[$env['of'][$from] ?? '']['columns'] ?? [];
                foreach (array_keys($env['rows'][$from]) as $column) {
                    $name = $names[$at++] ?? $column;
                    if (($known[$column]['isBool'] ?? false) && is_int($row[$name] ?? null)) {
                        $row[$name] = (bool) $row[$name];
                    }
                }
            }
        }
        return $row;
    }

    protected function nameOf(array $expression, ?string $text = null): string
    {
        return match ($expression[0]) {
            'col' => parent::nameOf($expression),
            'fn' => match ($expression[1]) {
                // A cast has the name of the column in it, or else that of the type.
                'cast' => $expression[2][0][0] === 'col' || $expression[2][0][0] === 'fn' ? $this->nameOf($expression[2][0]) : (['int' => 'int4', 'integer' => 'int4', 'bigint' => 'int8', 'boolean' => 'bool'][$expression[2][1][1]] ?? $expression[2][1][1]),
                '||' => '?column?',
                default => $expression[1],
            },
            'case', 'exists' => $expression[0],
            'sub' => $expression[1]['columns'][0][1] ?? $this->nameOf($expression[1]['columns'][0][0]),
            'collate' => $this->nameOf($expression[1]),
            default => '?column?',
        };
    }

    // Expressions

    /**
     * The type of an expression, where it is known: int, decimal, float, bool, string, datetime or date.
     *
     * @param list<mixed> $e
     * @param array<string, mixed> $env
     */
    private function typeOf(array $e, array $env): ?string
    {
        switch ($e[0]) {
            case 'val':
                return is_bool($e[1]) ? 'bool' : null;
            case 'and': case 'or': case 'not': case 'null': case 'in': case 'like': case 'ilike': case 'exists':
                return 'bool';
            case 'op':
                return in_array($e[1], ['=', '<>', '<', '<=', '>', '>=', '<=>'], true) ? 'bool' : null;
            case 'collate':
                return $this->typeOf($e[1], $env);
            case 'col':
                $column = $this->findColumn($e[1], $env);
                return $column === null ? null : (($column['isBool'] ?? false) ? 'bool' : $column['type']);
            case 'case':
                return $this->typeOfAll([...array_column($e[2], 1), $e[3]], $env);
            case 'sub':
                return $e[1]['columns'][0][0][0] === '*' ? null : $this->typeOf($e[1]['columns'][0][0], $this->envOfQuery($e[1], $env));
            case 'fn':
                return match ($e[1]) {
                    'coalesce', 'min', 'max', 'greatest', 'least', 'nullif', 'sum', 'abs' => $this->typeOfAll($e[2], $env),
                    'count' => 'int',
                    'bool_or', 'bool_and', 'every', 'pg_try_advisory_lock', 'pg_try_advisory_xact_lock', 'pg_advisory_unlock', 'pg_try_advisory_lock_shared' => 'bool',
                    'cast' => match ($e[2][1][1]) { 'bool', 'boolean' => 'bool', 'int', 'integer', 'bigint', 'int4', 'int8', 'smallint' => 'int', 'text', 'varchar', 'character' => 'string', default => null },
                    'lower', 'upper', 'concat', '||', 'substring', 'split_part', 'trim', 'replace', '->>' => 'string',
                    '@>' => 'bool',
                    default => null,
                };
        }
        return null;
    }

    /**
     * @param array<list<mixed>> $expressions
     * @param array<string, mixed> $env
     */
    private function typeOfAll(array $expressions, array $env): ?string
    {
        $types = array_unique(array_filter(array_map(fn (array $e) => $this->typeOf($e, $env), $expressions), static fn (?string $type) => $type !== null));
        return count($types) === 1 ? reset($types) : null;
    }

    /**
     * @param array<string, mixed> $env
     * @return array<string, mixed>|null
     */
    private function findColumn(string $name, array $env): ?array
    {
        $position = strrpos($name, '.');
        $column = $position === false ? $name : substr($name, $position + 1);
        for ($at = $env; $at !== null; $at = $at['outer'] ?? null) {
            foreach ($position === false ? array_keys($at['of'] ?? []) : [substr($name, 0, $position)] as $alias) {
                if (isset($this->schema[$at['of'][$alias] ?? '']['columns'][$column])) {
                    return $this->schema[$at['of'][$alias]]['columns'][$column];
                }
            }
        }
        return null;
    }

    /** A value that a program sent, which has no type of its own, where one of this type is. */
    private static function align(mixed $value, ?string $type): mixed
    {
        if ($value === null || $value instanceof Decimal || is_array($value)) {
            return $value;
        }
        $value = is_bool($value) && $type !== 'bool' ? (int) $value : $value;
        switch ($type) {
            case 'int':
                if (is_int($value)) {
                    return $value;
                }
                $text = is_float($value) ? ColumnType::show($value) : $value;
                if (preg_match('/^\s*[+-]?\d+\s*$/', $text) !== 1) {
                    throw Postgres::isNoValue('integer', $text);
                }
                return is_int($text + 0) ? (int) $text : throw Postgres::fail('range', '22003', 'Numeric value out of range', "value \"{$text}\" is out of range for type bigint");
            case 'decimal':
            case 'float':
                if (is_string($value) && !is_numeric($value)) {
                    throw Postgres::isNoValue($type === 'float' ? 'double precision' : 'numeric', $value);
                }
                return $type === 'decimal' && is_string($value) ? Decimal::of($value) ?? (float) $value : (is_string($value) ? (float) $value : $value);
            case 'bool':
                return (int) self::toBool($value);
            case 'string':
                return is_float($value) ? ColumnType::show($value) : (string) $value;
        }
        return $value;
    }

    private static function toBool(mixed $value): bool
    {
        if (!is_string($value)) {
            return (bool) self::toPlain($value);
        }
        return match (strtolower(trim($value))) {
            '1', 't', 'true', 'y', 'yes', 'on' => true,
            '0', 'f', 'false', 'n', 'no', 'off' => false,
            default => throw Postgres::isNoValue('boolean', $value),
        };
    }

    protected function evaluate(array $e, array $env, int $process): mixed
    {
        if ($e[0] === 'op') {
            foreach ([[2, 3], [3, 2]] as [$sent, $other]) {
                if ($e[$sent][0] === 'val' && !isset($e[$sent][2]) && $e[$sent][1] !== null) {
                    $e[$sent] = ['val', self::align($e[$sent][1], $this->typeOf($e[$other], $env))];
                }
            }
            if ($e[2][0] === 'col' && $e[3][0] === 'col') {
                $this->needSameType($e, $env);
            }
        } elseif ($e[0] === 'in' && !isset($e[2]['columns'])) {
            $type = $this->typeOf($e[1], $env);
            foreach ($type === null ? [] : $e[2] as $i => $item) {
                if ($item[0] === 'list') {
                    $e[2][$i] = ['list', array_map(static fn (mixed $value) => self::align($value, $type), $item[1])];
                } elseif ($item[0] === 'val' && !isset($item[2])) {
                    $e[2][$i] = ['val', self::align($item[1], $type)];
                }
            }
        }
        if ($e[0] === 'val' && ($e[1] instanceof Decimal)) {
            return $e[1];
        }
        return parent::evaluate($e, $env, $process);
    }

    /**
     * @param list<mixed> $e
     * @param array<string, mixed> $env
     */
    private function needSameType(array $e, array $env): void
    {
        $classes = ['int' => 1, 'decimal' => 1, 'float' => 1, 'bool' => 2, 'string' => 3, 'datetime' => 4, 'date' => 4];
        [$left, $right] = [$this->typeOf($e[2], $env) ?? '', $this->typeOf($e[3], $env) ?? ''];
        if (isset($classes[$left], $classes[$right]) && $classes[$left] !== $classes[$right]) {
            throw Postgres::isMissing("operator does not exist: " . self::NAMES[$left] . " {$e[1]} " . self::NAMES[$right]);
        }
    }

    protected function operate(string $operator, mixed $left, mixed $right, ?string $kind = null): mixed
    {
        if ($left !== null && $right !== null && in_array($operator, ['+', '-', '*', '/', '%'], true)) {
            [$left, $right] = [self::toNumber($left), self::toNumber($right)];
            if (($operator === '/' || $operator === '%') && self::toPlain($right) == 0) {
                throw Postgres::fail('range', '22012', 'Division by zero', 'division by zero');
            }
            if ($operator === '/' && is_int($left) && is_int($right)) {
                return intdiv($left, $right);
            }
            if ($operator === '/' && !is_float($left) && !is_float($right)) {
                return Postgres::divide(Decimal::of($left), Decimal::of($right));
            }
        }
        return parent::operate($operator, $left, $right, $kind);
    }

    /** A number to go on with; one with more digits than an integer has loses the last ones. */
    private static function toNumber(mixed $value): mixed
    {
        if (!is_string($value) || !is_numeric($value)) {
            return $value;
        }
        if (preg_match('/^\s*[+-]?\d+\s*$/', $value) === 1) {
            return (int) $value;
        }
        [$whole, $rest] = [...explode('.', trim($value)), ''];
        $scale = max(0, min(strlen($rest), 17 - strlen($whole)));
        return preg_match('/^[+-]?\d*\.\d+$/', trim($value)) === 1 ? Decimal::of(Postgres::round(trim($value), $scale)) ?? (float) $value : (float) $value;
    }

    protected function callFunction(string $name, array $arguments, bool $isDistinct, array $env, int $process): mixed
    {
        if ($arguments === [] && in_array($name, ['current_schema', 'current_database'], true)) {
            return $name === 'current_schema' ? 'public' : 'app';
        }
        if (in_array($name, self::MISSING, true)) {
            throw Postgres::isMissing("function {$name}(" . implode(', ', array_map(fn (array $argument) => self::NAMES[$this->typeOf($argument, $env) ?? ''] ?? (is_int($argument[1] ?? null) ? 'integer' : 'unknown'), $arguments)) . ') does not exist');
        }
        if ($name === 'sum') {
            $sum = parent::callFunction($name, $arguments, $isDistinct, $env, $process);
            $column = $arguments[0][0] === 'col' ? $this->findColumn($arguments[0][1], $env) : null;
            // The sum of integers is a bigint, and that of a bigint a numeric.
            return $sum instanceof Decimal && $sum->scale === 0 && ($column === null || ($column['type'] === 'int' && ($column['size'] ?? 4) < 8)) ? $sum->units : $sum;
        }
        if ($name === 'avg') {
            $sum = parent::callFunction('sum', $arguments, $isDistinct, $env, $process);
            return $sum instanceof Decimal ? Postgres::divide($sum, Decimal::of(parent::callFunction('count', $arguments, $isDistinct, $env, $process))) : parent::callFunction('avg', $arguments, $isDistinct, $env, $process);
        }
        if ($name === 'coalesce') {
            foreach ($arguments as $argument) {
                $value = $this->evaluate($argument, $env, $process);
                if ($value !== null) {
                    // An integer among numerics is one of them: COALESCE(price, 0) gives the text 0.
                    $isNumeric = is_int($value) && in_array('decimal', array_map(fn (array $other) => $this->typeOf($other, $env), $arguments), true);
                    return $isNumeric ? Decimal::of($value) : $value;
                }
            }
            return null;
        }
        if (in_array($name, self::AGGREGATES, true)) {
            return parent::callFunction($name, $arguments, $isDistinct, $env, $process);
        }
        $values = array_map(fn (array $argument) => $argument[0] === '*' ? '*' : $this->evaluate($argument, $env, $process), $arguments);
        if ($name === 'greatest' || $name === 'least') {
            $arguments = array_values(array_filter($arguments, static fn (int $i) => $values[$i] !== null, ARRAY_FILTER_USE_KEY));
            return $arguments === [] ? null : parent::callFunction($name, $arguments, false, $env, $process);
        }
        if ($name === 'concat') {
            return implode('', array_map(self::toText(...), array_filter($values, static fn (mixed $value) => $value !== null)));
        }
        if (in_array(null, $values, true) && $name !== 'nullif' && $name !== 'concat_ws') {
            return null;
        }
        $key = static fn (string $prefix = 'advisory ') => $prefix . implode(',', array_map(static fn (mixed $value) => (string) (int) self::toPlain($value), $values));
        switch ($name) {
            case 'pg_advisory_xact_lock':
                $this->lockName($key(), $process, true, false);
                return '';
            case 'pg_try_advisory_xact_lock':
                return (int) $this->lockName($key(), $process, false, false);
            case 'pg_advisory_lock':
                $this->lockName($key(), $process, true, true);
                return '';
            case 'pg_try_advisory_lock':
                return (int) $this->lockName($key(), $process, false, true);
            case 'pg_advisory_unlock':
                return (int) $this->unlockName($key(), $process);
            case 'hashtext':
            case 'hashtextextended':
                self::$notes["{$name}() gives other numbers here than in PostgreSQL, though the same ones for the same text"] = true;
                return crc32((string) $values[0]) - 2 ** 31;
            case 'nextval':
                return $this->takeNumber(trim((string) $values[0], '"'));
            case '||':
                return self::toText($values[0]) . self::toText($values[1]);
            case 'split_part':
                $parts = $values[1] === '' ? [(string) $values[0]] : explode((string) $values[1], (string) $values[0]);
                return (int) $values[2] === 0 ? throw Postgres::fail('range', '22023', 'Invalid parameter value', 'field position must not be zero') : $parts[(int) $values[2] > 0 ? (int) $values[2] - 1 : count($parts) + (int) $values[2]] ?? '';
            case 'strpos':
                return $values[1] === '' ? 1 : (int) self::text('strlen', explode((string) $values[1], (string) $values[0])[0]) + (str_contains((string) $values[0], (string) $values[1]) ? 1 : -(int) self::text('strlen', $values[0]));
            case 'date_trunc':
                $format = ['second' => 'Y-m-d H:i:s', 'minute' => 'Y-m-d H:i:00', 'hour' => 'Y-m-d H:00:00', 'day' => 'Y-m-d 00:00:00', 'month' => 'Y-m-01 00:00:00', 'year' => 'Y-01-01 00:00:00'][$values[0]] ?? throw new NotModelled("DATE_TRUNC('{$values[0]}') is not modelled");
                return gmdate($format, self::readSeconds($values[1]));
            case 'to_char':
                $format = strtr((string) $values[1], ['YYYY' => 'Y', 'YY' => 'y', 'MM' => 'm', 'DD' => 'd', 'HH24' => 'H', 'MI' => 'i', 'SS' => 's']);
                return is_string($values[0]) && preg_match('/^[YymdHis\W]*$/', $format) === 1 ? gmdate($format, self::readSeconds($values[0])) : throw new NotModelled("TO_CHAR(..., '{$values[1]}') is not modelled");
            case 'interval':
                return Interval::read((string) $values[0]) ?? throw Postgres::isNoValue('interval', $values[0]);
            case 'round':
                $value = is_string($values[0]) ? $values[0] : ($values[0] instanceof Decimal || is_int($values[0]) ? (string) $values[0] : null);
                return $value === null ? round($values[0]) : Decimal::of(Postgres::round($value, (int) ($values[1] ?? 0)));
            case 'cast':
                return $this->castTo($values[0], (string) $values[1], $values[2] ?? null);
        }
        return parent::callFunction($name, array_map(static fn (array $argument, mixed $value) => $argument[0] === 'val' ? ['val', $value] : $argument, $arguments, $values), $isDistinct, $env, $process);
    }

    private static function toText(mixed $value): string
    {
        return is_float($value) ? ColumnType::show($value) : (string) $value;
    }

    private function castTo(mixed $value, string $type, ?int $scale): mixed
    {
        switch ($type) {
            case 'int': case 'integer': case 'bigint': case 'smallint': case 'int2': case 'int4': case 'int8':
                $number = self::align($value, 'int');
                return $number instanceof Decimal ? $number->rescale(0)->units : (int) $number;
            case 'numeric': case 'decimal':
                $number = self::toNumber(self::align($value, 'decimal'));
                return $scale === null ? $number : self::toDecimal($number, $scale);
            case 'float': case 'float8': case 'double': case 'real': case 'float4':
                return (float) self::toPlain(self::align($value, 'float'));
            case 'bool': case 'boolean':
                return (int) self::toBool($value);
            case 'text': case 'varchar': case 'character': case 'char': case 'uuid': case 'json': case 'jsonb': case 'citext': case 'regclass':
                return self::toText($value);
        }
        return parent::callFunction('cast', [['val', $value], ['val', $type]], false, ['rows' => [], 'outer' => null], 0);
    }

    /** @var array<string, array{string, int}> the table and the step of sequences whose name does not say them */
    public array $sequences = [];

    /** The next number of a sequence: that of a table, or one of its own. */
    public function takeNumber(string $sequence): int
    {
        $sequence = str_replace('"', '', preg_replace('/^.*\./s', '', $sequence) ?? $sequence);
        if (isset($this->sequences[$sequence])) {
            [$table, $step] = $this->sequences[$sequence];
            $number = $this->state['next'][$table] ?? 1;
            $this->state['next'][$table] = $number + $step;
            return $number;
        }
        foreach ($this->schema as $table => $schema) {
            if ($sequence === "{$table}_{$schema['id']}_seq" || $sequence === "{$table}_seq") {
                return $this->state['next'][$table]++;
            }
        }
        $this->state['next']["sequence {$sequence}"] ??= 1;
        return $this->state['next']["sequence {$sequence}"]++;
    }

    public static function compare(mixed $a, mixed $b, ?string $kind = null): int
    {
        if (!is_string($a) || !is_string($b)) {
            return parent::compare($a, $b, $kind);
        }
        if ($kind === 'time' || $kind === 'date') {
            return strcmp(self::toTime($kind, $a), self::toTime($kind, $b)) <=> 0;
        }
        if ($kind === 'text') {
            [$a, $b] = [Postgres::fold($a), Postgres::fold($b)];
        }
        // As the languages of people sort: case counts only where nothing else does, and the lower one comes first.
        return $a === $b ? 0 : (Collation::compare($a, $b) ?: (strcmp($b, $a) <=> 0));
    }

    protected static function keyOf(mixed $value, ?string $kind): mixed
    {
        return is_string($value) && $kind === 'text' ? Postgres::fold($value) : $value;
    }

    protected function kindOfColumn(string $table, string $name): ?string
    {
        $column = $this->schema[$table]['columns'][$name] ?? null;
        return match (true) {
            $column === null => null,
            $column['isFolded'] ?? false => 'text',
            $column['type'] === 'datetime' => 'time',
            $column['type'] === 'date' => 'date',
            default => $column['type'] === 'string' ? 'exact' : null,
        };
    }
}
