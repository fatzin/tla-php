<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * A relational database as transactions see it: each statement is atomic, reads
 * see committed rows and the transaction's own changes, writes and locking reads
 * hold their rows until the transaction ends, and a statement that needs a row
 * another transaction holds waits.
 *
 * All that changes is in `$state`, plain arrays, so a state of the model is a copy.
 *
 * It answers as MySQL does; PostgresDatabase is for the other one.
 */
class Database
{
    public const string READ_COMMITTED = 'read committed';
    public const string REPEATABLE_READ = 'repeatable read';
    public const string SERIALIZABLE = 'serializable';
    public const array AGGREGATES = ['count', 'sum', 'min', 'max', 'avg', 'bool_or', 'bool_and', 'every', 'string_agg', 'group_concat'];

    /**
     * tables: rows by table and row number; next: the next automatic id of each table;
     * row: the next row number of each table; tx: open transactions by process, whose `gaps`
     * are the conditions no one else may insert a row for; locks: by "table#row", its mode and who holds it;
     * ended: the processes whose transaction MySQL ended after a deadlock, until they begin or end one, and whether their driver still takes it for open.
     *
     * @var array{tables: array<string, array<int, array<string, mixed>>>, next: array<string, int>, row: array<string, int>, tx: array<int, array{writes: array<string, array<int, array<string, mixed>|null>>, snapshot: array<string, array<int, array<string, mixed>>>|null, gaps: array<string, array{string, string, list<mixed>|null}>, saved: list<array<string, array<int, array<string, mixed>|null>>>, isolation: string}>, locks: array<string, array{string, array<int, true>}>, ended?: array<int, bool>}
     */
    public array $state = ['tables' => [], 'next' => [], 'row' => [], 'tx' => [], 'locks' => []];
    /**
     * What is known of each table. Without columns, those of its rows are used.
     *
     * @var array<string, array{columns: array<string, array{type: string, nullable: bool, default: mixed, unsigned: bool, scale: int, size?: int, isBytes?: bool, allowed?: list<string>}>|null, id: ?string, unique: list<list<string>>, foreign: list<array{column: string, table: string, on: string, delete: string}>}>
     */
    public array $schema = [];
    public string $isolation = self::READ_COMMITTED;
    public int $now = 0;
    /** Whether an UPDATE answers how many rows it found, as with MYSQL_ATTR_FOUND_ROWS, and not how many it changed. The World sets it for each statement. */
    public bool $countsFound = false;
    /** How many rows were written since somebody set it to 0, also those that had these values already. */
    public int $written = 0;
    /** Whether a value that does not fit is an error, as in the strict mode of MySQL. The World sets it for each statement. */
    public bool $isStrict = true;
    /** Whether foreign keys count, which a connection of MySQL can turn off. */
    public bool $checksKeys = true;
    /** Whether two columns of one name are both in a row, the later one with a number after a NUL: for a client that reads them by their position. */
    public bool $keepsSame = false;
    /** Where the rows without a value go in ORDER BY: 1 when they are first, and -1 when they are last. */
    protected int $nulls = 1;

    /** @var array<string, array<int, array<string, mixed>>> the rows of the tables that a statement joins to the one it changes */
    private array $sources = [];
    /** @var array<string, array<int, array<string, mixed>>> what the statements in WITH returned */
    private array $changed = [];

    public function __construct()
    {
        Sql::$isPostgres = false;
    }

    // Transactions

    public function begin(int $process, ?string $isolation = null): void
    {
        if (isset($this->state['tx'][$process])) {
            throw new DatabaseFailure('syntax', 'There is already an active transaction', 'HY000');
        }
        $this->forgetEnd($process);
        $this->state['tx'][$process] = ['writes' => [], 'left' => [], 'pushes' => [], 'snapshot' => null, 'gaps' => [], 'saved' => [], 'isolation' => $isolation ?? $this->isolation];
    }

    public function isOpen(int $process): bool
    {
        return isset($this->state['tx'][$process]);
    }

    /** What PDO::inTransaction() says. An error of the server does not tell the driver that the transaction is over; the next statement that works does. */
    public function isOpenForDriver(int $process): bool
    {
        return $this->isOpen($process) || ($this->state['ended'][$process] ?? false);
    }

    /** What PDO::beginTransaction(), commit() and rollBack() check before they ask the server. */
    public function needOpen(int $process, bool $isOpen): void
    {
        if (isset($this->state['ended'][$process]) && $this->state['ended'][$process] !== $isOpen) {
            throw new DatabaseFailure('transaction', $isOpen ? 'There is no active transaction' : 'There is already an active transaction', 'HY000');
        }
    }

    private function forgetEnd(int $process): void
    {
        unset($this->state['ended'][$process]);
        if (($this->state['ended'] ?? null) === []) {
            unset($this->state['ended']);
        }
    }

    /** @return list<array<string, mixed>> the jobs that a queue in this database has from now on */
    public function commit(int $process): array
    {
        $pushes = $this->state['tx'][$process]['pushes'] ?? [];
        foreach ($this->state['tx'][$process]['writes'] ?? [] as $table => $rows) {
            foreach ($rows as $key => $row) {
                if ($row === null) {
                    unset($this->state['tables'][$table][$key]);
                } else {
                    $this->state['tables'][$table][$key] = $row;
                }
            }
            ksort($this->state['tables'][$table]);
        }
        $this->close($process);
        return $pushes;
    }

    /**
     * Keeps a job, in a queue that is a table of this database, until the commit.
     *
     * @param array<string, mixed> $entry
     */
    public function push(int $process, array $entry): void
    {
        $this->state['tx'][$process]['pushes'][] = $entry;
    }

    public function rollBack(int $process): void
    {
        $this->close($process);
    }

    protected function close(int $process): void
    {
        $this->forgetEnd($process);
        unset($this->state['tx'][$process]);
        foreach ($this->state['locks'] as $key => [$mode, $holders]) {
            if (isset($holders[$process]) && $mode !== 'session') {
                unset($holders[$process]);
                if ($holders === []) {
                    unset($this->state['locks'][$key]);
                } else {
                    $this->state['locks'][$key] = [$mode, $holders];
                }
            }
        }
    }

    /** What a process gets that was chosen to end when several wait for each other. */
    public function endForDeadlock(int $process): DatabaseFailure
    {
        $wasOpen = $this->isOpen($process);
        $this->rollBack($process);
        if ($wasOpen) {
            $this->state['ended'][$process] = true;
            ksort($this->state['ended']);
        }
        return new DatabaseFailure('deadlock', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', '40001');
    }

    /** An error found before the statement ran, such as one of syntax. */
    public function refuse(int $process, DatabaseFailure $failure): DatabaseFailure
    {
        return $failure;
    }

    /**
     * A lock that has a name and no row, of the session or of the transaction.
     *
     * @return bool whether it was free
     * @throws Blocked when it is not, and `$waits` is true
     */
    protected function lockName(string $name, int $process, bool $waits, bool $isOfSession): bool
    {
        $by = [];
        foreach (['session', 'name'] as $kind) {
            $by += $this->state['locks']["{$kind}#{$name}"][1] ?? [];
        }
        unset($by[$process]);
        if ($by !== []) {
            return $waits ? throw new Blocked(array_fill_keys(array_keys($by), true), "the lock {$name}") : false;
        }
        $key = ($isOfSession ? 'session' : 'name') . "#{$name}";
        // One of the session is counted: it is free after as many calls that let it go.
        $this->state['locks'][$key] = [$isOfSession ? 'session' : 'update', [$process => $isOfSession ? ($this->state['locks'][$key][1][$process] ?? 0) + 1 : true]];
        ksort($this->state['locks']);
        return true;
    }

    protected function unlockName(string $name, int $process): bool
    {
        $count = $this->state['locks']["session#{$name}"][1][$process] ?? 0;
        if ($count > 1) {
            $this->state['locks']["session#{$name}"][1][$process]--;
        } elseif ($count === 1) {
            unset($this->state['locks']["session#{$name}"]);
        }
        return $count > 0;
    }

    /**
     * Without the named locks of a connection that closes.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function disconnect(array $state, int $process): array
    {
        $state['locks'] = array_filter($state['locks'], static fn (array $lock) => $lock[0] !== 'session' || !isset($lock[1][$process]));
        return $state;
    }

    /** @param ?string $name what the program calls it, for the error of the server */
    public function savepoint(int $process, ?string $name = null): void
    {
        if (!isset($this->state['tx'][$process])) {
            // For MySQL it is over with its own statement.
            $this->tellDriver($process);
            return;
        }
        $this->keep($process, [$this->state['tx'][$process]['writes'], $this->state['tx'][$process]['pushes'], $this->state['tx'][$process]['left']], $name);
    }

    public function release(int $process, ?string $name = null): void
    {
        $this->take($process, $name);
    }

    public function rollBackToSavepoint(int $process, ?string $name = null): void
    {
        // As in real databases, the locks taken since stay.
        [$this->state['tx'][$process]['writes'], $this->state['tx'][$process]['pushes'], $this->state['tx'][$process]['left']] = $this->take($process, $name);
    }

    /** @param array<int|string, mixed> $saved */
    protected function keep(int $process, array $saved, ?string $name): void
    {
        $this->state['tx'][$process]['saved'][] = $name === null ? $saved : [...$saved, 'name' => $name];
    }

    /**
     * What a savepoint kept, without it and those after it from now on: the last one, or the last one of this name.
     *
     * @return array<int|string, mixed>
     */
    protected function take(int $process, ?string $name): array
    {
        $all = $this->state['tx'][$process]['saved'] ?? [];
        for ($at = count($all) - 1; $at >= 0; $at--) {
            if ($name === null || !isset($all[$at]['name']) || $all[$at]['name'] === $name) {
                $this->state['tx'][$process]['saved'] = array_slice($all, 0, $at);
                return $all[$at];
            }
        }
        throw $this->hasNoSavepoint($process, $name ?? '?');
    }

    /** After a deadlock MySQL has no transaction any more, and no savepoint. */
    protected function hasNoSavepoint(int $process, string $name): DatabaseFailure
    {
        return new DatabaseFailure('savepoint', "SQLSTATE[42000]: Syntax error or access violation: 1305 SAVEPOINT {$name} does not exist", '42000');
    }

    /** The answer to a statement that worked says that no transaction is open. */
    private function tellDriver(int $process): void
    {
        if (isset($this->state['ended'][$process])) {
            $this->state['ended'][$process] = false;
        }
    }

    // Statements

    /**
     * @param array<string, mixed> $statement as Sql gives it
     * @return mixed rows for a select, a count for an update or delete, ids for an insert
     */
    public function run(int $process, array $statement): mixed
    {
        Names::check($statement, $this->schema, $this->isStrict);
        $this->sources = [];
        foreach ($statement['changes'] ?? [] as $name => $change) {
            $rows = $this->perform($change, $process);
            $this->changed[$name] = $rows['rows'] ?? (is_array($rows) ? $rows : []);
            $this->sources = [];
        }
        $result = $this->perform($statement, $process);
        $this->tellDriver($process);
        return $result;
    }

    /** @param array<string, mixed> $statement */
    private function perform(array $statement, int $process): mixed
    {
        return match ($statement['kind']) {
            'select' => $this->select($statement, $process),
            'insert' => $this->insert($statement, $process),
            'update' => $this->update($statement, $process),
            'delete' => $this->delete($statement, $process),
            default => throw new NotModelled("The statement {$statement['kind']} is not modelled here"),
        };
    }

    /** @return array<int, array<string, mixed>> the committed rows of a table */
    public function getCommitted(string $table): array
    {
        $this->needTable($table);
        return $this->arrange($table, $this->state['tables'][$table] ?? []);
    }

    protected function needTable(string $table): void
    {
        if (!isset($this->schema[$table])) {
            throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$table}' doesn't exist", '42S02');
        }
    }

    /** Declares a table. Later declarations add to earlier ones. */
    public function declare(string $table, ?array $columns, ?string $id = 'id', array $unique = [], array $foreign = []): void
    {
        $known = $this->schema[$table] ?? ['columns' => null, 'id' => $id, 'unique' => [], 'foreign' => []];
        $this->schema[$table] = [
            'columns' => $columns === null ? $known['columns'] : [...($known['columns'] ?? []), ...$columns],
            'id' => $id,
            'unique' => [...$known['unique'], ...array_values(array_filter($unique, static fn (array $key) => !in_array($key, $known['unique'], true)))],
            'foreign' => [...$known['foreign'], ...$foreign],
        ];
        $this->state['tables'][$table] ??= [];
        $this->state['next'][$table] ??= 1;
        $this->state['row'][$table] ??= 1;
    }

    /** @return array<int, array<string, mixed>> what a process sees of a table */
    protected function view(string $table, int $process, bool $isCurrent): array
    {
        $this->needTable($table);
        $rows = $this->state['tables'][$table] ?? [];
        if (!isset($this->state['tx'][$process])) {
            return $this->arrange($table, $rows);
        }
        $tx = $this->state['tx'][$process];
        if (!$isCurrent && $tx['isolation'] !== self::READ_COMMITTED) {
            $this->state['tx'][$process]['snapshot'] ??= $this->state['tables'];
            $rows = $this->state['tx'][$process]['snapshot'][$table] ?? [];
            // InnoDB has one record for each primary key: what this transaction wrote there hides the row that the snapshot had, also when
            // somebody deleted that one since, and the key belongs to a new row.
            $id = $this->schema[$table]['id'];
            foreach ($id === null ? [] : $tx['writes'][$table] ?? [] as $key => $row) {
                $own = ($row ?? $this->state['tables'][$table][$key] ?? [])[$id] ?? null;
                foreach ($own === null ? [] : $rows as $old => $values) {
                    if ($old !== $key && ($values[$id] ?? null) === $own) {
                        unset($rows[$old]);
                    }
                }
            }
        }
        foreach ($tx['writes'][$table] ?? [] as $key => $row) {
            if ($row === null) {
                unset($rows[$key]);
            } else {
                $rows[$key] = $row;
            }
        }
        ksort($rows);
        return $this->arrange($table, $rows);
    }

    /**
     * Rows in the order of the primary key, in which a query without ORDER BY usually finds them.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    protected function arrange(string $table, array $rows): array
    {
        $id = $this->schema[$table]['id'];
        $last = null;
        $kind = $id === null ? null : $this->kindOfColumn($table, $id);
        foreach ($id === null ? [] : $rows as $row) {
            if (!isset($row[$id])) {
                return $rows;
            }
            if ($last !== null && static::order($last, $row[$id], $kind) > 0) {
                uasort($rows, static fn (array $a, array $b) => static::order($a[$id] ?? null, $b[$id] ?? null, $kind));
                return $rows;
            }
            $last = $row[$id];
        }
        return $rows;
    }

    /**
     * The versions of rows that other transactions wrote and did not commit. A statement that
     * needs the newest rows has to wait when one of them is what it looks for.
     *
     * @return list<array{int, array<string, mixed>, int}> the row number, the row, and whose it is
     */
    protected function getPending(string $table, int $process): array
    {
        $pending = [];
        foreach ($this->state['tx'] as $other => $tx) {
            foreach ($other === $process ? [] : $tx['writes'][$table] ?? [] as $key => $row) {
                if ($row !== null) {
                    $pending[] = [$key, $row, $other];
                }
            }
            // PostgreSQL only waits for these to add a row.
            foreach ($other === $process || Sql::$isPostgres ? [] : $tx['left'][$table] ?? [] as [$key, $row]) {
                $pending[] = [$key, $row, $other];
            }
        }
        return $pending;
    }

    /**
     * From repeatable read on, a statement that locks what it finds also locks the gaps where
     * other rows with its condition would be. MySQL locks somewhat more than that.
     *
     * @param list<mixed>|null $where
     */
    protected function lockGap(string $table, string $alias, ?array $where, int $process): void
    {
        if (($this->state['tx'][$process]['isolation'] ?? self::READ_COMMITTED) !== self::READ_COMMITTED) {
            $gap = [$table, $alias, $where];
            $this->state['tx'][$process]['gaps'][md5(serialize($gap))] = $gap;
            ksort($this->state['tx'][$process]['gaps']);
        }
    }

    /**
     * Waits for the transactions that keep others from adding this row.
     *
     * @param array<string, mixed> $row
     */
    protected function checkGaps(string $table, array $row, int $process): void
    {
        $by = [];
        foreach ($this->state['tx'] as $other => $tx) {
            foreach ($other === $process ? [] : $tx['gaps'] as [$locked, $alias, $where]) {
                if ($locked === $table && ($where === null || self::isTrue($this->evaluate($where, self::envOf($table, $alias, $row), $other)))) {
                    $by[$other] = true;
                }
            }
        }
        if ($by !== []) {
            throw new Blocked($by, "a gap in {$table}");
        }
    }

    /**
     * Undoes a statement that failed. The locks it took stay until the transaction ends, as in MySQL.
     *
     * @param array<string, mixed> $saved
     */
    protected function undo(array $saved, int $process): void
    {
        $locks = $this->state['locks'];
        $gaps = $this->state['tx'][$process]['gaps'] ?? [];
        $this->state = $saved;
        if (!isset($saved['tx'][$process])) {
            return;
        }
        $this->state['tx'][$process]['gaps'] = $gaps;
        foreach ($locks as $name => $lock) {
            [$table, $key] = explode('#', $name);
            if (in_array($table, ['session', 'name'], true) || isset($saved['tables'][$table][(int) $key]) || isset($saved['tx'][$process]['writes'][$table][(int) $key])) {
                $this->state['locks'][$name] = $lock;
            }
        }
        ksort($this->state['locks']);
    }

    /**
     * Takes locks on rows, or says who has to be waited for.
     *
     * @param list<int|string> $keys numbers of rows, or entries of a unique key as getEntries() names them
     */
    protected function lock(string $table, array $keys, string $mode, int $process): void
    {
        $by = [];
        foreach ($keys as $key) {
            $by += $this->getHolders($table, $key, $mode, $process);
        }
        if ($by !== []) {
            throw new Blocked($by, "a row of {$table}");
        }
        if (!isset($this->state['tx'][$process])) {
            return;
        }
        foreach ($keys as $key) {
            $name = "{$table}#{$key}";
            [$held, $holders] = $this->state['locks'][$name] ?? ['share', []];
            $holders[$process] = true;
            ksort($holders);
            $this->state['locks'][$name] = [$held === 'update' ? 'update' : $mode, $holders];
        }
        ksort($this->state['locks']);
    }

    /** @return array<int, true> the other processes whose locks are in the way */
    protected function getHolders(string $table, int|string $key, string $mode, int $process): array
    {
        [$held, $holders] = $this->state['locks']["{$table}#{$key}"] ?? ['share', []];
        unset($holders[$process]);
        return $mode === 'share' && $held === 'share' ? [] : $holders;
    }

    /** @param array<string, mixed>|null $row */
    protected function write(string $table, int $key, ?array $row, int $process): void
    {
        $this->written++;
        if (isset($this->state['tx'][$process])) {
            $this->noteLeft($table, $key, $row, $process);
            $this->state['tx'][$process]['writes'][$table][$key] = $row;
        } elseif ($row === null) {
            unset($this->state['tables'][$table][$key]);
        } else {
            $this->state['tables'][$table][$key] = $row;
        }
    }

    /**
     * Keeps a version of a row that this transaction wrote, when a unique key of it is not in the new one.
     * The record stays until the transaction ends, and others with the same key wait for it.
     *
     * @param array<string, mixed>|null $new
     */
    protected function noteLeft(string $table, int $key, ?array $new, int $process): void
    {
        $old = $this->state['tx'][$process]['writes'][$table][$key] ?? null;
        if ($old === null) {
            return;
        }
        $id = $this->schema[$table]['id'];
        foreach ([...($id === null ? [] : [[$id]]), ...$this->schema[$table]['unique']] as $columns) {
            foreach ($columns as $column) {
                if ($new === null || ($old[$column] ?? null) !== ($new[$column] ?? null)) {
                    $this->state['tx'][$process]['left'][$table][] = [$key, $old];
                    return;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $statement
     * @return list<mixed>|array<string, mixed>
     */
    protected function insert(array $statement, int $process): array
    {
        $table = $statement['table'];
        $this->needTable($table);
        $statement['rows'] = $this->getInserted($statement, $process);
        $id = $this->schema[$table]['id'];
        $ids = [];
        $saved = $this->state;
        $count = 0;
        // INSERT IGNORE of MySQL also makes values fit.
        $ignores = $statement['conflict'] === 'ignore' && !($statement['countsOnce'] ?? false);
        try {
            $given = $complete = $automatic = [];
            foreach ($statement['rows'] as $i => $values) {
                $given[$i] = [];
                foreach ($values as $column => $expression) {
                    $given[$i][$column] = $this->evaluate($expression, ['rows' => [], 'outer' => null], $process);
                }
                $complete[$i] = $this->complete($table, $given[$i], $id !== null && !isset($given[$i][$id]), $ignores, count($given), count($statement['rows']));
                if ($id !== null && !isset($given[$i][$id])) {
                    $automatic[$i] = $this->state['next'][$table] + count($automatic);
                }
            }
            // The numbers are taken before the rows are tried: those that fail or are ignored use them up.
            $this->state['next'][$table] += count($automatic);
            foreach ($complete as $i => $row) {
                $conflict = $this->findConflict($table, $row, null, $process);
                if ($conflict !== null) {
                    [$key, $columns] = $conflict;
                    if ($statement['conflict'] !== 'update') {
                        $this->lockDuplicate($table, $key, $columns, $process);
                    }
                    if ($statement['conflict'] === null) {
                        throw new DatabaseFailure('unique', "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '" . implode('-', array_map(static fn (string $column) => $row[$column], $columns)) . "' for key '{$table}.{$this->nameKey($table, $columns)}'", '23000');
                    }
                    if ($statement['conflict'] === 'update') {
                        $entries = $this->getEntries($table, [$key], null, [...$columns, ...array_map(strval(...), array_keys($statement['set']))]);
                        $this->lock($table, [$key, ...$entries], 'update', $process);
                        $old = $this->view($table, $process, true)[$key];
                        $new = $old;
                        foreach ($statement['set'] as $column => $expression) {
                            $new[$column] = $this->store($table, $column, $this->evaluate($expression, ['rows' => [$table => ($statement['countsOnce'] ?? false) ? $old : $new, 'excluded' => $given[$i] + $row], 'of' => [$table => $table, 'excluded' => $table], 'outer' => null], $process), $this->isStrict, false, count($ids) + 1);
                        }
                        $this->checkUnique($table, $new, $key, $process);
                        if ($new !== $old) {
                            $this->write($table, $key, $new, $process);
                        }
                        $ids[] = $id === null ? null : $new[$id];
                        // MySQL counts 2 for a row it changed; ON CONFLICT is not of MySQL and counts 1.
                        $count += ($statement['countsOnce'] ?? false) ? 1 : ($new !== $old ? 2 : ($this->countsFound ? 1 : 0));
                    }
                    continue;
                }
                if (isset($automatic[$i])) {
                    $row[$id] = $automatic[$i];
                }
                if ($id !== null && is_int($row[$id])) {
                    $this->state['next'][$table] = max($this->state['next'][$table], $row[$id] + 1);
                }
                try {
                    foreach ($this->schema[$table]['foreign'] as $foreign) {
                        $this->checkParent($table, $foreign, $row, $process);
                    }
                } catch (DatabaseFailure $error) {
                    if ($ignores) {
                        continue;
                    }
                    throw $error;
                }
                $this->checkGaps($table, $row, $process);
                $key = $this->state['row'][$table]++;
                $this->write($table, $key, $row, $process);
                $this->lock($table, [$key], 'update', $process);
                $ids[] = $id === null ? null : $row[$id];
                $count++;
            }
        } catch (DatabaseFailure|Blocked $error) {
            // The statement is undone; the automatic ids it used are not given again.
            $next = $this->state['next'];
            if ($error instanceof DatabaseFailure) {
                $this->undo($saved, $process);
                $this->state['next'] = $next;
            } else {
                $this->state = $saved;
            }
            throw $error;
        }
        return ['ids' => $ids, 'count' => $count];
    }

    /**
     * The rows of an insert, which a query may give.
     *
     * @param array<string, mixed> $statement
     * @return list<array<string, list<mixed>>>
     */
    protected function getInserted(array $statement, int $process): array
    {
        if (!isset($statement['query'])) {
            return $statement['rows'];
        }
        $rows = $this->select($statement['query'], $process);
        if ($rows !== [] && count($rows[0]) !== count($statement['columns'])) {
            throw new NotModelled('INSERT ... SELECT with another number of columns, or with two of the same name, is not modelled');
        }
        return array_map(static fn (array $row) => array_combine($statement['columns'], array_map(static fn (mixed $value) => ['val', $value], array_values($row))), $rows);
    }

    /**
     * A row with the columns an insert left out.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function complete(string $table, array $row, bool $isAutomatic, bool $ignores, int $at, int $count): array
    {
        $columns = $this->schema[$table]['columns'];
        $id = $this->schema[$table]['id'];
        if ($columns === null) {
            foreach ($this->state['tables'][$table] ?? [] as $other) {
                foreach (array_keys($other) as $column) {
                    $row[$column] ??= null;
                }
            }
            return $id === null ? $row : [$id => $row[$id] ?? null] + $row;
        }
        foreach (array_keys($row) as $name) {
            if (!isset($columns[$name])) {
                throw Names::isUnknown($name, 'field list');
            }
        }
        $isStrict = $this->isStrict && !$ignores;
        $complete = [];
        foreach ($columns as $name => $column) {
            if (array_key_exists($name, $row)) {
                $complete[$name] = $isAutomatic && $name === $id ? null : $this->store($table, $name, $row[$name], $isStrict, $ignores || (!$isStrict && $count > 1), $at);
            } elseif ($column['default'] !== null) {
                $complete[$name] = $this->store($table, $name, $column['default'] === ['now'] ? gmdate('Y-m-d H:i:s', $this->now) : $column['default'], $isStrict, false, $at);
            } elseif ($column['nullable'] || $name === $id) {
                $complete[$name] = null;
            } elseif (isset($column['allowed']) || !$isStrict) {
                // An ENUM that must have a value has its first one.
                $complete[$name] = ColumnType::implicit($column);
            } else {
                throw new DatabaseFailure('null', "SQLSTATE[HY000]: General error: 1364 Field '{$name}' doesn't have a default value", 'HY000');
            }
        }
        return $complete;
    }

    protected function unknownColumn(string $name): DatabaseFailure
    {
        return new DatabaseFailure('column', "SQLSTATE[42S22]: Column not found: 1054 Unknown column '{$name}'", '42S22');
    }

    /** A value as the column keeps it. */
    protected function store(string $table, string $name, mixed $value, bool $isStrict = true, bool $fillsNull = false, int $at = 1): mixed
    {
        $columns = $this->schema[$table]['columns'];
        if ($columns === null) {
            return is_bool($value) ? (int) $value : ($value instanceof Decimal ? (string) $value : $value);
        }
        $column = $columns[$name] ?? throw $this->unknownColumn($name);
        if ($value === null) {
            return match (true) {
                $column['nullable'], $name === $this->schema[$table]['id'] => null,
                $fillsNull => ColumnType::implicit($column),
                default => throw new DatabaseFailure('null', "SQLSTATE[23000]: Integrity constraint violation: 1048 Column '{$name}' cannot be null", '23000'),
            };
        }
        return ColumnType::convert($column, $name, $value, $isStrict, $at);
    }

    /**
     * What expressions of a statement on one table read.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected static function envOf(string $table, string $alias, array $row): array
    {
        return ['rows' => [$alias => $row], 'of' => [$alias => $table], 'outer' => null];
    }

    /**
     * The row that already has a unique key of this one.
     *
     * @param array<string, mixed> $row
     * @return array{int, list<string>}|null
     */
    protected function findConflict(string $table, array $row, ?int $own, int $process): ?array
    {
        // The primary key comes first: it decides which row ON DUPLICATE KEY UPDATE changes.
        $id = $this->schema[$table]['id'];
        $keys = [...($id === null ? [] : [[$id]]), ...$this->schema[$table]['unique']];
        $visible = $this->view($table, $process, true);
        foreach ($keys as $columns) {
            $has = true;
            foreach ($columns as $column) {
                $has = $has && ($row[$column] ?? null) !== null;
            }
            if (!$has) {
                continue;
            }
            $kinds = array_map(fn (string $column) => $this->kindOfColumn($table, $column), $columns);
            $matches = function (array $other) use ($columns, $kinds, $row): bool {
                foreach ($columns as $i => $column) {
                    if (($other[$column] ?? null) === null || static::compare($other[$column], $row[$column], $kinds[$i]) !== 0) {
                        return false;
                    }
                }
                return true;
            };
            foreach ($this->state['tx'] as $other => $tx) {
                foreach ($other === $process ? [] : $tx['writes'][$table] ?? [] as $key => $pending) {
                    // Whether the key is taken depends on how that transaction ends, except when it left the key alone.
                    $isNew = $pending !== null && $matches($pending);
                    $isOld = isset($visible[$key]) && $matches($visible[$key]);
                    if ($key !== $own && ($isNew || $isOld) && !($isNew && $isOld && $columns !== [$id])) {
                        throw new Blocked([$other => true], "a unique key of {$table}");
                    }
                }
                foreach ($other === $process ? [] : $tx['left'][$table] ?? [] as [, $left]) {
                    if ($matches($left)) {
                        throw new Blocked([$other => true], "a unique key of {$table}");
                    }
                }
            }
            foreach ($visible as $key => $other) {
                if ($key !== $own && $matches($other)) {
                    return [$key, $columns];
                }
            }
        }
        return null;
    }

    /**
     * A statement that fails because of a duplicate shares the lock of that row.
     * Two transactions that did so and then update it are a deadlock.
     *
     * @param list<string> $columns
     */
    protected function lockDuplicate(string $table, int $key, array $columns, int $process): void
    {
        // Another key than the primary one has a lock of its own, which who only changes the row does not need.
        $this->lock($table, [$columns === [$this->schema[$table]['id']] ? $key : "{$key}:" . implode(',', $columns)], 'share', $process);
    }

    /**
     * The entries of unique keys that a statement locks besides the rows: those of the keys it looks
     * the rows up by, and those of the keys it changes.
     *
     * @param list<int> $rows
     * @param list<mixed>|null $where
     * @param list<string>|null $changed the columns that change, or null when the rows are removed
     * @return list<string>
     */
    protected function getEntries(string $table, array $rows, ?array $where, ?array $changed): array
    {
        $given = [];
        $conditions = $where === null ? [] : [$where];
        while (($condition = array_pop($conditions)) !== null) {
            if ($condition[0] === 'and') {
                array_push($conditions, $condition[1], $condition[2]);
                continue;
            }
            $sides = $condition[0] === 'in' ? [$condition[1]] : ($condition[0] === 'op' && $condition[1] === '=' ? [$condition[2], $condition[3]] : []);
            foreach ($sides as $side) {
                if ($side[0] === 'col') {
                    $given[] = substr((string) strrchr(".{$side[1]}", '.'), 1);
                }
            }
        }
        $entries = [];
        foreach ($this->schema[$table]['unique'] as $columns) {
            if ($changed === null || array_intersect($columns, $changed) !== [] || array_diff($columns, $given) === []) {
                foreach ($rows as $key) {
                    $entries[] = "{$key}:" . implode(',', $columns);
                }
            }
        }
        return $entries;
    }

    /**
     * The name of the key that has these columns, as the DDL gave it, or as frameworks would.
     *
     * @param list<string> $columns
     */
    protected function nameKey(string $table, array $columns): string
    {
        foreach ($this->schema[$table]['names'] ?? [] as $name => [$kind, $of]) {
            if ($of === $columns && in_array($kind, ['primary', 'unique'], true)) {
                return $name;
            }
        }
        return $columns === [$this->schema[$table]['id']] ? 'PRIMARY' : "{$table}_" . implode('_', $columns) . '_unique';
    }

    /** @param array<string, mixed> $row */
    protected function checkUnique(string $table, array $row, int $key, int $process): void
    {
        $conflict = $this->findConflict($table, $row, $key, $process);
        if ($conflict !== null) {
            $this->lockDuplicate($table, $conflict[0], $conflict[1], $process);
            throw new DatabaseFailure('unique', "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '" . implode('-', array_map(static fn (string $column) => $row[$column], $conflict[1])) . "' for key '{$table}.{$this->nameKey($table, $conflict[1])}'", '23000');
        }
    }

    /**
     * @param array{column: string, table: string, on: string, delete: string} $foreign
     * @param array<string, mixed> $row
     */
    protected function checkParent(string $table, array $foreign, array $row, int $process): void
    {
        $value = $row[$foreign['column']] ?? null;
        if ($value === null || !$this->checksKeys || !isset($this->schema[$foreign['table']])) {
            return;
        }
        $kind = $this->kindOfColumn($foreign['table'], $foreign['on']);
        // A row may be its own parent, as the root of a tree is.
        if ($foreign['table'] === $table && static::compare($row[$foreign['on']] ?? null, $value, $kind) === 0) {
            return;
        }
        // The parent is locked too: two transactions that add a child and then update the parent are a deadlock.
        foreach ($this->view($foreign['table'], $process, true) as $key => $parent) {
            if (static::compare($parent[$foreign['on']] ?? null, $value, $kind) === 0) {
                $this->lock($foreign['table'], [$key], 'share', $process);
                return;
            }
        }
        foreach ($this->getPending($foreign['table'], $process) as [, $parent, $other]) {
            if (static::compare($parent[$foreign['on']] ?? null, $value, $kind) === 0) {
                throw new Blocked([$other => true], "a row of {$foreign['table']}");
            }
        }
        throw new DatabaseFailure('foreign', "SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails (`{$table}`.`{$foreign['column']}`)", '23000');
    }

    /**
     * The rows an update or delete is about, locked.
     *
     * @param array<string, mixed> $statement
     * @return array<int, array<string, mixed>>
     */
    protected function match(array $statement, int $process): array
    {
        $table = $statement['table'];
        $alias = $statement['alias'] ?? $table;
        $rows = [];
        foreach ($this->view($table, $process, true) as $key => $row) {
            if ($this->findEnv($statement, $row, $process) !== null) {
                $rows[$key] = $row;
            }
        }
        foreach ($this->getPending($table, $process) as [$key, $row]) {
            if ($this->findEnv($statement, $row, $process) !== null) {
                $rows[$key] ??= $row;
            }
        }
        if (($statement['order'] ?? []) !== []) {
            $envs = array_map(static fn (array $row) => self::envOf($table, $alias, $row), $rows);
            $envs = $this->sort($envs, $statement['order'], $process);
            $rows = array_map(static fn (array $env) => $env['rows'][$alias], $envs);
        }
        $limit = null;
        if (($statement['limit'] ?? null) !== null) {
            $limit = (int) $this->evaluate($statement['limit'], ['rows' => [], 'outer' => null], $process);
            $rows = array_slice($rows, 0, $limit, true);
        }
        $isJoined = ($statement['joins'] ?? []) !== [];
        $changed = $statement['kind'] === 'delete' ? null : array_map(strval(...), array_keys($statement['set']));
        $this->lock($table, [...array_keys($rows), ...$this->getEntries($table, array_keys($rows), $isJoined ? null : $statement['where'], $changed)], 'update', $process);
        if ($isJoined) {
            return $rows;
        }
        if ($limit === null || count($rows) < $limit) {
            $this->lockGap($table, $alias, $statement['where'], $process);
        }
        return $rows;
    }

    /**
     * A row of the table that a statement changes, with the first of the rows joined to it for which its condition holds, or null when there is none.
     *
     * @param array<string, mixed> $statement
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    protected function findEnv(array $statement, array $row, int $process): ?array
    {
        [$table, $alias] = [$statement['table'], $statement['alias'] ?? $statement['table']];
        $envs = [self::envOf($table, $alias, $row)];
        if (($statement['joins'] ?? []) !== []) {
            $base = $this->envOfQuery(['from' => [$table, $alias], 'joins' => $statement['joins']], null);
            $envs = [['rows' => [$alias => $row]] + $base];
            $before = [$alias];
            foreach ($statement['joins'] as [$type, [$other, $name], $on]) {
                // The other tables stay as they were when the statement began.
                $this->sources[$name] ??= $this->getRows($other, $process, !Sql::$isPostgres);
                $envs = $this->join($envs, $type, $other, $name, $on, $process, !Sql::$isPostgres, $base, $before, $this->sources[$name]);
                $before[] = $name;
            }
        }
        foreach ($envs as $env) {
            if ($statement['where'] === null || self::isTrue($this->evaluate($statement['where'], $env, $process))) {
                return $env;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $statement */
    protected function update(array $statement, int $process): mixed
    {
        $table = $statement['table'];
        $alias = $statement['alias'] ?? $table;
        $saved = $this->state;
        try {
            $rows = $this->match($statement, $process);
            $changed = [];
            $count = 0;
            foreach ($rows as $key => $row) {
                $new = $row;
                $env = ($statement['joins'] ?? []) === [] ? self::envOf($table, $alias, $row) : $this->findEnv($statement, $row, $process);
                // From left to right: MySQL reads the new value of a column it has already set.
                foreach ($statement['set'] as $column => $expression) {
                    $env['rows'][$alias] = $new;
                    $new[$column] = $this->store($table, (string) $column, $this->evaluate($expression, $env, $process), $this->isStrict, !$this->isStrict, count($changed) + 1);
                }
                // A row that stays as it is gets no new version: a snapshot goes on showing the old one.
                if ($new !== $row) {
                    $this->write($table, $key, $new, $process);
                }
                $this->written++;
                $changed[] = $new;
                $count += $this->countsFound || $new !== $row ? 1 : 0;
                foreach ($this->schema[$table]['foreign'] as $foreign) {
                    if (isset($statement['set'][$foreign['column']])) {
                        $this->checkParent($table, $foreign, $new, $process);
                    }
                }
                if (array_intersect([...array_merge([], ...$this->schema[$table]['unique']), (string) $this->schema[$table]['id']], array_keys($statement['set'])) !== []) {
                    $this->checkUnique($table, $new, $key, $process);
                }
            }
        } catch (DatabaseFailure $error) {
            $this->undo($saved, $process);
            throw $error;
        } catch (Blocked $error) {
            $this->state = $saved;
            throw $error;
        }
        return isset($statement['returning']) ? $this->project($statement['returning'], $changed, $table, $alias, $process) : $count;
    }

    /** @param array<string, mixed> $statement */
    protected function delete(array $statement, int $process): mixed
    {
        $saved = $this->state;
        try {
            $rows = $this->match($statement, $process);
            foreach ($rows as $key => $row) {
                $this->remove($statement['table'], $key, $row, $process);
            }
        } catch (DatabaseFailure $error) {
            $this->undo($saved, $process);
            throw $error;
        } catch (Blocked $error) {
            $this->state = $saved;
            throw $error;
        }
        return isset($statement['returning']) ? $this->project($statement['returning'], $rows, $statement['table'], $statement['alias'] ?? $statement['table'], $process) : count($rows);
    }

    /** @param array<string, mixed> $row */
    protected function remove(string $table, int $key, array $row, int $process): void
    {
        $this->write($table, $key, null, $process);
        foreach ($this->checksKeys ? $this->schema : [] as $child => $schema) {
            foreach ($schema['foreign'] as $foreign) {
                if ($foreign['table'] !== $table) {
                    continue;
                }
                foreach ($this->view($child, $process, true) as $childKey => $childRow) {
                    if (($childRow[$foreign['column']] ?? null) === null || static::compare($childRow[$foreign['column']], $row[$foreign['on']] ?? null, $this->kindOfColumn($table, $foreign['on'])) !== 0) {
                        continue;
                    }
                    if ($foreign['delete'] === 'cascade') {
                        $this->lock($child, [$childKey], 'update', $process);
                        $this->remove($child, $childKey, $childRow, $process);
                    } elseif ($foreign['delete'] === 'set null') {
                        $this->lock($child, [$childKey], 'update', $process);
                        $this->write($child, $childKey, [...$childRow, $foreign['column'] => null], $process);
                    } else {
                        $this->lock($child, [$childKey], 'share', $process);
                        throw new DatabaseFailure('foreign', "SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row: a foreign key constraint fails (`{$child}`.`{$foreign['column']}`)", '23000');
                    }
                }
            }
        }
    }

    /**
     * @param list<array{list<mixed>, ?string}> $columns
     * @param array<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    protected function project(array $columns, array $rows, string $table, string $alias, int $process): array
    {
        return array_values(array_map(fn (array $row) => $this->readColumns($columns, self::envOf($table, $alias, $row), $process), $rows));
    }

    // Queries

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $outer the row of the query this one is inside
     * @return list<array<string, mixed>>
     */
    protected function select(array $query, int $process, ?array $outer = null): array
    {
        $lock = $query['lock'] ?? null;
        if ($lock === null && $outer === null && !Sql::$isPostgres && ($this->state['tx'][$process]['isolation'] ?? null) === self::SERIALIZABLE) {
            $lock = 'share';
        }
        $base = $this->envOfQuery($query, $outer);
        $envs = $this->find($query, $process, $lock !== null, $base);
        [$mode, $otherwise] = [...explode(' ', $lock ?? ''), null];
        if ($otherwise === 'skip') {
            $envs = array_values(array_filter($envs, function (array $env) use ($process, $mode, $query): bool {
                foreach ($env['keys'] as $alias => [$table, $key]) {
                    if (in_array($alias, $query['of'] ?? [$alias], true) && $this->getHolders($table, $key, $mode, $process) !== []) {
                        return false;
                    }
                }
                return true;
            }));
        }
        $isGrouped = self::isGrouped($query);
        $matched = $envs;
        $envs = $this->collect($query, $envs, $base, $process);
        if (isset($query['first'])) {
            $envs = $this->takeFirst($envs, $query, $process);
        }
        $isDistinct = $query['distinct'] ?? false;
        $offset = ($query['offset'] ?? null) === null ? 0 : (int) $this->evaluate($query['offset'], ['rows' => [], 'outer' => null], $process);
        $limit = ($query['limit'] ?? null) === null ? null : (int) $this->evaluate($query['limit'], ['rows' => [], 'outer' => null], $process);
        if (!$isDistinct) {
            $envs = array_slice($envs, $offset, $limit);
        }
        if ($lock !== null) {
            $keys = [];
            foreach ($isGrouped ? $matched : $envs as $env) {
                foreach ($env['keys'] as $alias => [$table, $key]) {
                    if (in_array($alias, $query['of'] ?? [$alias], true)) {
                        $keys[$table][$key] = $key;
                    }
                }
            }
            try {
                $before = $this->state;
                foreach ($keys as $table => $rows) {
                    $entries = $this->getEntries($table, array_values($rows), $query['where'], []);
                    $this->lock($table, [...array_values($rows), ...$entries], $mode, $process);
                }
                if (is_string($query['from'][0] ?? null) && ($query['joins'] ?? []) === [] && ($limit === null || count($envs) < $limit)) {
                    $this->lockGap($query['from'][0], $query['from'][1], $query['where'], $process);
                }
            } catch (Blocked $blocked) {
                $this->state = $before;
                throw $otherwise === 'nowait' ? new DatabaseFailure('lock', 'SQLSTATE[HY000]: General error: 3572 Statement aborted because lock(s) could not be acquired immediately and NOWAIT is set.', 'HY000') : $blocked;
            }
        }
        $rows = array_map(fn (array $env) => $this->readColumns($query['columns'], $env, $process, $outer !== null), $envs);
        if ($isDistinct) {
            $seen = [];
            $kinds = $this->describeColumns($query, $outer);
            foreach ($rows as $row) {
                $key = [];
                foreach ($row as $name => $value) {
                    $key[] = static::keyOf($value, $kinds[explode("\0", (string) $name)[0]] ?? null);
                }
                $seen[serialize($key)] ??= $row;
            }
            $rows = array_slice(array_values($seen), $offset, $limit);
        }
        return array_values($rows);
    }

    /**
     * DISTINCT ON of PostgreSQL: the first row of each group.
     *
     * @param list<array<string, mixed>> $envs
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    private function takeFirst(array $envs, array $query, int $process): array
    {
        $order = array_column(array_slice($query['order'] ?? [], 0, count($query['first'])), 0);
        foreach ($order as $expression) {
            if (!in_array($expression, $query['first'], true)) {
                throw Postgres::fail('syntax', '42P10', 'Invalid column reference', 'SELECT DISTINCT ON expressions must match initial ORDER BY expressions');
            }
        }
        $first = [];
        foreach ($envs as $env) {
            $key = array_map(fn (array $by) => static::keyOf($this->evaluate($by, $env, $process), $this->kindOf($by, $env)), $query['first']);
            $first[serialize($key)] ??= $env;
        }
        return array_values($first);
    }

    /**
     * The rows, joined, that the condition of a query holds for.
     *
     * @param array<string, mixed> $query
     * @param bool $isCurrent whether it needs the newest rows, to lock them
     * @param array<string, mixed> $base
     * @return list<array<string, mixed>>
     */
    protected function find(array $query, int $process, bool $isCurrent, array $base): array
    {
        $envs = [$base];
        if ($query['from'] !== null) {
            $envs = [];
            [$table, $alias] = $query['from'];
            foreach ($this->getRows($table, $process, $isCurrent) as $key => $row) {
                $envs[] = ['rows' => [$alias => $row], 'keys' => is_array($table) ? [] : [$alias => [$table, $key]]] + $base;
            }
            // Those found here are locked, so the statement waits for them below.
            foreach ($isCurrent && is_string($table) ? $this->getPending($table, $process) : [] as [$key, $row]) {
                $envs[] = ['rows' => [$alias => $row], 'keys' => [$alias => [$table, $key]]] + $base;
            }
        }
        $before = $query['from'] === null ? [] : [$query['from'][1]];
        foreach ($query['joins'] ?? [] as [$type, [$table, $alias], $on]) {
            $envs = $this->join($envs, $type, $table, $alias, $on, $process, $isCurrent, $base, $before);
            $before[] = $alias;
        }
        return $query['where'] === null ? $envs : array_values(array_filter($envs, fn (array $env) => self::isTrue($this->evaluate($query['where'], $env, $process))));
    }

    /**
     * What a query makes of the rows it found: groups, and an order.
     *
     * @param array<string, mixed> $query
     * @param list<array<string, mixed>> $envs
     * @param array<string, mixed> $base
     * @return list<array<string, mixed>>
     */
    protected function collect(array $query, array $envs, array $base, int $process): array
    {
        if (self::isGrouped($query)) {
            $envs = $this->group($envs, array_map(fn (array $by) => Names::resolve($by, $query, $this->schema, true), $query['group'] ?? []), $base, $process);
        }
        if (($query['having'] ?? null) !== null) {
            $envs = array_values(array_filter($envs, fn (array $env) => self::isTrue($this->evaluate($query['having'], $this->withAliases($env, $query['columns'], $process), $process))));
        }
        if (array_filter([...array_column($query['columns'], 0), ...array_column($query['order'] ?? [], 0)], self::hasWindow(...)) !== []) {
            $peers = [];
            foreach (array_values($envs) as $at => $env) {
                $peers[] = ['at' => $at] + $env;
            }
            $envs = array_map(static fn (array $env) => ['peers' => $peers] + $env, $peers);
        }
        if (($query['order'] ?? []) !== []) {
            $envs = array_values($this->sort(array_map(fn (array $env) => $this->withAliases($env, $query['columns'], $process), $envs), array_map(fn (array $by) => [Names::resolve($by[0], $query, $this->schema, false), $by[1]], $query['order']), $process));
        }
        return $envs;
    }

    /**
     * The rows of a table, or of the query that stands for one.
     *
     * @param string|array<string, mixed> $table
     * @return array<int, array<string, mixed>>
     */
    protected function getRows(string|array $table, int $process, bool $isCurrent): array
    {
        if (isset($table['changed'])) {
            return $this->changed[$table['changed']];
        }
        return is_string($table) ? $this->view($table, $process, $isCurrent) : $this->select($table, $process, ['rows' => [], 'of' => [], 'outer' => null]);
    }

    /**
     * @param list<array<string, mixed>> $envs
     * @param string|array<string, mixed> $table
     * @param list<mixed>|null $on
     * @param array<string, mixed> $base
     * @param list<string> $before the tables that are joined already
     * @param array<int, array<string, mixed>>|null $rows those of the table, when they are known
     * @return list<array<string, mixed>>
     */
    protected function join(array $envs, string $type, string|array $table, string $alias, ?array $on, int $process, bool $isCurrent, array $base, array $before, ?array $rows = null): array
    {
        $rows ??= $this->getRows($table, $process, $isCurrent);
        $empty = static fn (array $columns): array => array_fill_keys($columns, null);
        $add = static function (array $env, int $key, array $row) use ($table, $alias): array {
            $env['rows'][$alias] = $row;
            if (is_string($table)) {
                $env['keys'][$alias] = [$table, $key];
            }
            return $env;
        };
        $joined = [];
        if ($type === 'right') {
            // As a left join from the other side, which MySQL makes of it. The columns stay in the order they were written in.
            foreach ($before as $one) {
                $base['rows'][$one] = $empty(isset($base['derived'][$one]) ? array_keys($base['derived'][$one]) : $this->getColumns($base['of'][$one]));
            }
            foreach ($rows as $key => $row) {
                $found = array_filter(array_map(static fn (array $env) => $add($env, $key, $row), $envs), fn (array $env) => $on === null || self::isTrue($this->evaluate($on, $env, $process)));
                array_push($joined, ...($found === [] ? [$add($base, $key, $row)] : array_values($found)));
            }
            return $joined;
        }
        foreach ($envs as $env) {
            $isMatched = false;
            foreach ($rows as $key => $row) {
                $candidate = $add($env, $key, $row);
                if ($on === null || self::isTrue($this->evaluate($on, $candidate, $process))) {
                    $joined[] = $candidate;
                    $isMatched = true;
                }
            }
            if (!$isMatched && $type === 'left') {
                $env['rows'][$alias] = $empty(isset($base['derived'][$alias]) ? array_keys($base['derived'][$alias]) : $this->getColumns($base['of'][$alias]));
                $joined[] = $env;
            }
        }
        return $joined;
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        if ($this->schema[$table]['columns'] !== null) {
            return array_keys($this->schema[$table]['columns']);
        }
        $columns = $this->schema[$table]['id'] === null ? [] : [$this->schema[$table]['id'] => true];
        foreach ([$this->state['tables'][$table] ?? [], ...array_map(static fn (array $tx) => array_filter($tx['writes'][$table] ?? []), $this->state['tx'])] as $rows) {
            foreach ($rows as $row) {
                $columns += $row;
            }
        }
        return array_keys($columns);
    }

    /**
     * @param list<array<string, mixed>> $envs
     * @param list<list<mixed>> $by
     * @param array<string, mixed> $base
     * @return list<array<string, mixed>>
     */
    protected function group(array $envs, array $by, array $base, int $process): array
    {
        if ($by === []) {
            return [['rows' => $envs[0]['rows'] ?? [], 'group' => $envs] + $base];
        }
        $groups = [];
        $kinds = $envs === [] ? [] : array_map(fn (array $expression) => $this->kindOf($expression, $envs[0]), $by);
        foreach ($envs as $env) {
            $groups[serialize(array_map(fn (array $expression, ?string $kind) => static::keyOf($this->evaluate($expression, $env, $process), $kind), $by, $kinds))][] = $env;
        }
        return array_values(array_map(static fn (array $group) => ['group' => $group] + $group[0], $groups));
    }

    /**
     * @param array<string, mixed> $env
     * @param list<array{list<mixed>, ?string}> $columns
     * @return array<string, mixed>
     */
    protected function withAliases(array $env, array $columns, int $process): array
    {
        foreach ($columns as [$expression, $alias]) {
            if ($alias !== null) {
                $env['aliases'][$alias] = $this->evaluate($expression, $env, $process);
                $env['named'][$alias] = $expression;
            }
        }
        return $env;
    }

    /**
     * @param array<array<string, mixed>> $envs
     * @param list<array{list<mixed>, string}> $order
     * @return array<array<string, mixed>>
     */
    protected function sort(array $envs, array $order, int $process): array
    {
        $first = $envs === [] ? null : reset($envs);
        $kinds = $first === null ? [] : array_map(fn (array $by) => $this->kindOf($by[0], $first), $order);
        uasort($envs, function (array $a, array $b) use ($order, $kinds, $process): int {
            foreach ($order as $i => [$expression, $direction]) {
                [$x, $y] = [$this->evaluate($expression, $a, $process), $this->evaluate($expression, $b, $process)];
                $result = $x === null || $y === null ? $this->nulls * (($x !== null) <=> ($y !== null)) : static::order($x, $y, $kinds[$i]);
                if ($result !== 0) {
                    return $direction === 'desc' ? -$result : $result;
                }
            }
            return 0;
        });
        return $envs;
    }

    /**
     * @param list<array{list<mixed>, ?string}> $columns
     * @param array<string, mixed> $env
     * @return array<string, mixed>
     */
    protected function readColumns(array $columns, array $env, int $process, bool $isInner = false): array
    {
        $row = [];
        foreach ($columns as $column) {
            [$expression, $alias] = $column;
            if ($expression[0] === '*') {
                foreach (isset($expression[1]) ? [$expression[1] => $env['rows'][$expression[1]] ?? throw $this->unknownColumn("{$expression[1]}.*")] : $env['rows'] as $values) {
                    $values = $isInner ? $values : array_map(static fn (mixed $value) => $value instanceof Decimal ? (string) $value : $value, $values);
                    if (!$isInner && $this->keepsSame && array_intersect_key($row, $values) !== []) {
                        foreach ($values as $name => $value) {
                            $row[array_key_exists($name, $row) ? "{$name}\0" . count($row) : $name] = $value;
                        }
                    } else {
                        $row = [...$row, ...$values];
                    }
                }
                continue;
            }
            $value = $this->evaluate($expression, $env, $process);
            $name = $alias ?? $this->nameOf($expression, $column[2] ?? null);
            if (!$isInner && $this->keepsSame && array_key_exists($name, $row)) {
                $name .= "\0" . count($row);
            }
            $row[$name] = $value instanceof Decimal && !$isInner ? (string) $value : $value;
        }
        return $row;
    }

    /**
     * @param list<mixed> $expression
     * @param ?string $text how the statement wrote it, which is the name MySQL gives
     */
    protected function nameOf(array $expression, ?string $text = null): string
    {
        if ($expression[0] === 'col') {
            return str_contains($expression[1], '.') ? substr($expression[1], strrpos($expression[1], '.') + 1) : $expression[1];
        }
        if ($text !== null) {
            return $text;
        }
        return $expression[0] === 'fn' ? $expression[1] . '(' . implode(', ', array_map(fn (array $argument) => $argument[0] === '*' ? '*' : $this->nameOf($argument), $expression[2])) . ')' : (string) ($expression[1] ?? '?');
    }

    /** @param array<string, mixed> $query */
    public static function isGrouped(array $query): bool
    {
        return ($query['group'] ?? []) !== [] || self::hasAggregate($query['columns']) || (($query['having'] ?? null) !== null && self::hasAggregate([[$query['having'], null]]));
    }

    /** @param array<mixed> $expression */
    private static function hasWindow(array $expression): bool
    {
        return (($expression[0] ?? null) === 'fn' && isset($expression[5]))
            || (!in_array($expression[0] ?? null, ['sub', 'exists', 'val'], true) && array_filter($expression, static fn (mixed $part) => is_array($part) && self::hasWindow($part)) !== []);
    }

    /**
     * A function with OVER: what it is for this row among those of its partition.
     *
     * @param array<mixed> $e
     * @param array<string, mixed> $env
     */
    private function callOver(array $e, array $env, int $process): mixed
    {
        $peers = $env['peers'] ?? throw new NotModelled("{$e[1]}() with OVER is not modelled here");
        $write = fn (array $by, array $one): string => serialize(array_map(fn (array $expression) => static::keyOf($this->evaluate($expression, $one, $process), $this->kindOf($expression, $one)), $by));
        $mine = $write($e[5]['partition'], $env);
        $rows = array_values($this->sort(array_filter($peers, static fn (array $one) => $write($e[5]['partition'], $one) === $mine), $e[5]['order'], $process));
        $at = (int) array_search($env['at'], array_column($rows, 'at'), true);
        $keys = array_map(static fn (array $one) => $write(array_column($e[5]['order'], 0), $one), $rows);
        $read = fn (array $expression, ?array $one): mixed => $one === null ? null : $this->evaluate($expression, $one, $process);
        $last = (int) array_key_last(array_keys($keys, $keys[$at], true)) + (int) array_search($keys[$at], $keys, true);
        return match (true) {
            $e[1] === 'row_number' => $at + 1,
            $e[1] === 'rank' => (int) array_search($keys[$at], $keys, true) + 1,
            $e[1] === 'dense_rank' => count(array_unique(array_slice($keys, 0, $at + 1))),
            $e[1] === 'lag' || $e[1] === 'lead' => $read(...(isset($rows[$to = $at + ($e[1] === 'lag' ? -1 : 1) * (int) $this->evaluate($e[2][1] ?? ['val', 1], $env, $process)]) ? [$e[2][0], $rows[$to]] : [$e[2][2] ?? ['val', null], $env])),
            $e[1] === 'first_value' => $read($e[2][0], $rows[0]),
            $e[1] === 'last_value' => $read($e[2][0], $rows[$last]),
            // With an order, those that come later do not count yet.
            in_array($e[1], self::AGGREGATES, true) => $this->callFunction($e[1], $e[2], $e[3] ?? false, ['group' => array_slice($rows, 0, $last + 1)] + $env, $process),
            default => throw new NotModelled("{$e[1]}() with OVER is not modelled"),
        };
    }

    /** @param list<array{mixed, ?string}> $columns */
    public static function hasAggregate(array $columns): bool
    {
        foreach ($columns as [$expression]) {
            if (is_array($expression) && self::contains($expression)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $expression */
    protected static function contains(array $expression): bool
    {
        if (($expression[0] ?? null) === 'fn' && isset($expression[5])) {
            return false; // it leaves the rows as they are
        }
        if (($expression[0] ?? null) === 'fn' && in_array($expression[1], self::AGGREGATES, true)) {
            return true;
        }
        if (in_array($expression[0] ?? null, ['sub', 'exists', 'val'], true)) {
            return false;
        }
        foreach ($expression as $part) {
            if (is_array($part) && self::contains($part)) {
                return true;
            }
        }
        return false;
    }

    // Expressions

    /**
     * @param list<mixed> $e
     * @param array<string, mixed> $env
     */
    protected function evaluate(array $e, array $env, int $process): mixed
    {
        switch ($e[0]) {
            case 'val':
                return match (true) {
                    isset($e[2]) => Decimal::of($e[2]),
                    is_bool($e[1]) => (int) $e[1],
                    is_float($e[1]) && is_finite($e[1]) => (float) ColumnType::show($e[1]),
                    default => $e[1],
                };
            case 'col':
                return $this->readColumn($e[1], $env);
            case 'and':
                $left = self::truth($this->evaluate($e[1], $env, $process));
                if ($left === false) {
                    return 0;
                }
                $right = self::truth($this->evaluate($e[2], $env, $process));
                return $right === false ? 0 : ($left === null || $right === null ? null : 1);
            case 'or':
                $left = self::truth($this->evaluate($e[1], $env, $process));
                if ($left === true) {
                    return 1;
                }
                $right = self::truth($this->evaluate($e[2], $env, $process));
                return $right === true ? 1 : ($left === null || $right === null ? null : 0);
            case 'not':
                $value = self::truth($this->evaluate($e[1], $env, $process));
                return $value === null ? null : (int) !$value;
            case 'null':
                return (int) ($this->evaluate($e[1], $env, $process) === null);
            case 'interval':
                $amount = self::toPlain($this->evaluate($e[1], $env, $process));
                return $amount === null ? null : (is_numeric($amount) ? new Interval($e[2] === 'month' ? (int) $amount : 0, $e[2] === 'month' ? 0 : (int) round($amount * $e[2])) : throw new NotModelled("An interval of '{$amount}' is not modelled"));
            case 'op':
                [$left, $right] = [$this->evaluate($e[2], $env, $process), $this->evaluate($e[3], $env, $process)];
                if ($left instanceof Interval || $right instanceof Interval) {
                    return Interval::operate($e[1], $left, $right);
                }
                return $this->operate($e[1], $left, $right, is_string($left) && is_string($right) && $left !== $right ? $this->kindOfAll([$e[2], $e[3]], $env, false) : null);
            case 'collate':
                return $this->evaluate($e[1], $env, $process);
            case 'in':
                $value = $this->evaluate($e[1], $env, $process);
                if (isset($e[2]['columns'])) {
                    $items = array_map(static fn (array $row) => reset($row), $this->select($e[2], $process, $env));
                } else {
                    $items = [];
                    foreach ($e[2] as $item) {
                        array_push($items, ...($item[0] === 'list' ? array_values($item[1]) : [$this->evaluate($item, $env, $process)]));
                    }
                }
                if ($value === null) {
                    return $items === [] ? 0 : null;
                }
                $kind = is_string($value) ? $this->kindOfAll([$e[1], ...(isset($e[2]['columns']) ? [['sub', $e[2]]] : array_filter($e[2], static fn (array $item) => $item[0] !== 'list'))], $env, false) : null;
                foreach ($items as $item) {
                    if ($item !== null && static::compare($value, $item, $kind) === 0) {
                        return 1;
                    }
                }
                return in_array(null, $items, true) ? null : 0;
            case 'ilike':
                [$value, $pattern] = [$this->evaluate($e[1], $env, $process), $this->evaluate($e[2], $env, $process)];
                return $value === null || $pattern === null ? null : (int) Collation::isLike(Postgres::fold((string) $value), Postgres::fold((string) $pattern), $e[3] ?? '\\', true);
            case 'like':
                [$value, $pattern] = [$this->evaluate($e[1], $env, $process), $this->evaluate($e[2], $env, $process)];
                if ($value === null || $pattern === null) {
                    return null;
                }
                return (int) Collation::isLike((string) $value, (string) $pattern, $e[3] ?? '\\', Sql::$isPostgres ? $this->kindOfAll([$e[1], $e[2]], $env, false) !== 'text' : $this->kindOfAll([$e[1], $e[2]], $env, false) === 'exact');
            case 'case':
                $subject = $e[1] === null ? null : $this->evaluate($e[1], $env, $process);
                foreach ($e[2] as [$when, $then]) {
                    $value = $this->evaluate($when, $env, $process);
                    if ($e[1] === null ? self::isTrue($value) : ($value !== null && $subject !== null && static::compare($value, $subject, $this->kindOfAll([$when, $e[1]], $env, false)) === 0)) {
                        return $this->evaluate($then, $env, $process);
                    }
                }
                return $this->evaluate($e[3], $env, $process);
            case 'sub':
                $rows = $this->select($e[1], $process, $env);
                if (count($rows) > 1) {
                    throw new DatabaseFailure('syntax', 'SQLSTATE[21000]: Cardinality violation: 1242 Subquery returns more than 1 row', '21000');
                }
                return $rows === [] ? null : reset($rows[0]);
            case 'exists':
                return (int) ($this->select($e[1], $process, $env) !== []);
            case 'fn':
                if (isset($e[5])) {
                    return $this->callOver($e, $env, $process);
                }
                if (isset($e[4], $env['group'])) {
                    $env['group'] = array_values($this->sort($env['group'], $e[4], $process));
                }
                return $this->callFunction($e[1], $e[2], $e[3] ?? false, $env, $process);
        }
        throw new NotModelled("The SQL expression `{$e[0]}` is not modelled");
    }

    /** @param array<string, mixed> $env */
    protected function readColumn(string $name, array $env): mixed
    {
        $position = strrpos($name, '.');
        $column = $position === false ? $name : substr($name, $position + 1);
        $qualifier = $position === false ? null : substr($name, 0, $position);
        for ($at = $env; $at !== null; $at = $at['outer'] ?? null) {
            if ($qualifier === null) {
                foreach ($at['rows'] as $alias => $row) {
                    if (array_key_exists($column, $row)) {
                        return $this->read($at, $alias, $column);
                    }
                }
                if (array_key_exists($column, $at['aliases'] ?? [])) {
                    return $at['aliases'][$column];
                }
            } elseif (isset($at['rows'][$qualifier])) {
                return array_key_exists($column, $at['rows'][$qualifier]) ? $this->read($at, $qualifier, $column) : throw $this->unknownColumn($name);
            }
        }
        if (($env['group'] ?? null) === [] || $env['rows'] === []) {
            return ($env['group'] ?? null) === [] ? null : throw $this->unknownColumn($name);
        }
        throw $this->unknownColumn($name);
    }

    /**
     * A row keeps a decimal as the text that programs read.
     *
     * @param array<string, mixed> $env
     */
    protected function read(array $env, string $alias, string $column): mixed
    {
        $value = $env['rows'][$alias][$column];
        return is_string($value) && ($this->schema[$env['of'][$alias] ?? '']['columns'][$column]['type'] ?? '') === 'decimal' ? Decimal::of($value) ?? $value : $value;
    }

    /**
     * How many digits after the point an expression has that is an exact number but not an integer.
     *
     * @param list<mixed> $e
     * @param array<string, mixed> $env
     */
    protected function findScale(array $e, array $env): ?int
    {
        if ($e[0] === 'col') {
            $position = strrpos($e[1], '.');
            foreach ($position === false ? $env['of'] ?? [] : [$env['of'][substr($e[1], 0, $position)] ?? ''] as $table) {
                $column = $this->schema[$table]['columns'][substr($e[1], (int) strrpos(".{$e[1]}", '.'))] ?? null;
                if ($column !== null) {
                    return match ($column['type']) { 'decimal' => $column['scale'], 'int' => -1, default => null };
                }
            }
        }
        if ($e[0] === 'fn' && in_array($e[1], ['sum', 'avg'], true)) {
            $scale = $this->findScale($e[2][0], $env);
            return $scale === null ? null : max($scale, 0) + ($e[1] === 'avg' ? 4 : 0);
        }
        return null;
    }

    protected function operate(string $operator, mixed $left, mixed $right, ?string $kind = null): mixed
    {
        if ($operator === '<=>') {
            return (int) ($left === null || $right === null ? $left === $right : static::compare($left, $right, $kind) === 0);
        }
        if ($left === null || $right === null) {
            return null;
        }
        if (in_array($operator, ['=', '<>', '<', '<=', '>', '>='], true)) {
            $order = static::compare($left, $right, $kind);
            return (int) match ($operator) {
                '=' => $order === 0,
                '<>' => $order !== 0,
                '<' => $order < 0,
                '<=' => $order <= 0,
                '>' => $order > 0,
                default => $order >= 0,
            };
        }
        if (($left instanceof Decimal || is_int($left)) && ($right instanceof Decimal || is_int($right)) && ($operator === '/' || !is_int($left) || !is_int($right))) {
            return Decimal::operate($operator, Decimal::of($left), Decimal::of($right));
        }
        [$left, $right] = [self::toPlain($left), self::toPlain($right)];
        if (!is_numeric($left) || !is_numeric($right)) {
            throw new NotModelled("Arithmetic on text in SQL is not modelled: '{$left}' {$operator} '{$right}'");
        }
        // MySQL counts with a text as with a float.
        [$left, $right] = is_string($left) || is_string($right) ? [(float) $left, (float) $right] : [$left, $right];
        return match ($operator) {
            '+' => $left + $right,
            '-' => $left - $right,
            '*' => $left * $right,
            '/' => $right == 0 ? null : $left / $right,
            '%' => $right == 0 ? null : $left % $right,
            default => throw new NotModelled("The SQL operator {$operator} is not modelled"),
        };
    }

    /**
     * @param list<list<mixed>> $arguments
     * @param array<string, mixed> $env
     */
    protected function callFunction(string $name, array $arguments, bool $isDistinct, array $env, int $process): mixed
    {
        if (in_array($name, self::AGGREGATES, true)) {
            if (!isset($env['group'])) {
                throw new NotModelled("The aggregate {$name}() is not modelled here");
            }
            if (($arguments[0][0] ?? null) === '*') {
                return count($env['group']);
            }
            $values = array_values(array_filter(array_map(fn (array $row) => $this->evaluate($arguments[0], $row, $process), $env['group']), static fn (mixed $value) => $value !== null));
            $kind = $this->kindOf($arguments[0], $env);
            if ($isDistinct) {
                $seen = [];
                foreach ($values as $value) {
                    $seen[serialize(static::keyOf($value, $kind))] ??= $value;
                }
                $values = array_values($seen);
            }
            if ($name === 'count') {
                return count($values);
            }
            if ($values === []) {
                return null;
            }
            if ($name === 'min' || $name === 'max') {
                // Of texts that are the same, the first one.
                return array_reduce($values, static fn (mixed $best, mixed $value) => $best === null || static::compare($value, $best, $kind) * ($name === 'min' ? 1 : -1) < 0 ? $value : $best);
            }
            if ($name === 'bool_or' || $name === 'bool_and' || $name === 'every') {
                return (int) (count(array_filter($values, self::isTrue(...))) >= ($name === 'bool_or' ? 1 : count($values)));
            }
            if ($name === 'string_agg' || $name === 'group_concat') {
                return implode(isset($arguments[1]) ? (string) $this->evaluate($arguments[1], $env, $process) : ',', $values);
            }
            $sum = Decimal::of(0);
            foreach ($values as $value) {
                if ($sum instanceof Decimal && ($value instanceof Decimal || is_int($value))) {
                    $sum = Decimal::operate('+', $sum, Decimal::of($value));
                    continue;
                }
                $value = self::toPlain($value);
                $sum = self::toPlain($sum) + (is_numeric($value) ? (float) $value : throw new NotModelled('sum() of text is not modelled'));
            }
            return $name === 'sum' ? $sum : ($sum instanceof Decimal ? Decimal::operate('/', $sum, Decimal::of(count($values))) : $sum / count($values));
        }
        $values = array_map(fn (array $argument) => $this->evaluate($argument, $env, $process), $arguments);
        switch ($name) {
            case 'coalesce':
            case 'ifnull':
                foreach ($values as $value) {
                    if ($value !== null) {
                        // The type is that of all of them: COALESCE(SUM(x), 0) is a decimal also when it is 0.
                        $scales = is_int($value) || $value instanceof Decimal ? array_filter(array_map(fn (array $one) => $this->findScale($one, $env), $arguments), static fn (?int $scale) => $scale !== null && $scale >= 0) : [];
                        $value = $scales === [] ? $value : Decimal::of($value)->rescale(max(...$scales, ...[Decimal::of($value)->scale]));
                        return $value;
                    }
                }
                return null;
            case 'curdate':
            case 'current_date':
                return gmdate('Y-m-d', $this->now);
            case 'unix_timestamp':
                if ($values === []) {
                    return $this->now;
                }
                break;
            case 'now':
            case 'current_timestamp':
            case 'utc_timestamp':
                return gmdate('Y-m-d H:i:s', $this->now);
            case 'if':
                return self::isTrue($values[0]) ? $values[1] : $values[2];
            case 'concat_ws':
                return $values[0] === null ? null : implode((string) $values[0], array_filter(array_slice($values, 1), static fn (mixed $value) => $value !== null));
            case 'get_lock':
                if (!is_numeric($values[1] ?? null)) {
                    break;
                }
                if ($values[1] != 0) {
                    self::$notes['GET_LOCK() is taken to wait until it has the lock, whatever its timeout is'] = true;
                }
                return (int) $this->lockName((string) $values[0], $process, $values[1] != 0, true);
            case 'release_lock':
                return $this->unlockName((string) $values[0], $process) ? 1 : (isset($this->state['locks']["session#{$values[0]}"]) ? 0 : null);
        }
        if (in_array(null, $values, true) && $name !== 'json_set') {
            return $name === 'nullif' ? $values[0] : null;
        }
        if (in_array($name, Json::FUNCTIONS, true)) {
            return Json::call($name, array_values($values));
        }
        return match ($name) {
            'greatest' => self::extreme($values, 1, $this->kindOfAll($arguments, $env, true)),
            'least' => self::extreme($values, -1, $this->kindOfAll($arguments, $env, true)),
            'abs' => $values[0] instanceof Decimal ? ($values[0]->units < 0 ? Decimal::operate('-', Decimal::of(0), $values[0]) : $values[0]) : abs($values[0] + 0),
            'lower' => self::text('strtolower', $values[0]),
            'upper' => self::text('strtoupper', $values[0]),
            'length', 'char_length' => self::text('strlen', $values[0]),
            'concat' => implode('', $values),
            'round' => match (true) { is_int($values[0]) && ($values[1] ?? 0) >= 0 => $values[0], $values[0] instanceof Decimal && ($values[1] ?? 0) >= 0 => $values[0]->rescale(min($values[0]->scale, (int) ($values[1] ?? 0))), default => round(self::toPlain($values[0]) + 0, (int) ($values[1] ?? 0)) },
            'floor' => (int) floor(self::toPlain($values[0]) + 0),
            'ceil', 'ceiling' => (int) ceil(self::toPlain($values[0]) + 0),
            'mod' => $this->operate('%', $values[0], $values[1]),
            'nullif' => static::compare($values[0], $values[1], $this->kindOfAll($arguments, $env, false)) === 0 ? null : $values[0],
            'date' => substr((string) $values[0], 0, 10),
            'date_add', 'adddate' => Interval::operate('+', $values[0], $values[1]),
            'date_sub', 'subdate' => Interval::operate('-', $values[0], $values[1]),
            'year', 'month', 'day', 'hour', 'minute', 'second' => (int) gmdate(['year' => 'Y', 'month' => 'n', 'day' => 'j', 'hour' => 'G', 'minute' => 'i', 'second' => 's'][$name], self::readSeconds($values[0])),
            'date_format' => self::formatTime(self::readSeconds($values[0]), (string) $values[1]),
            'unix_timestamp' => self::readSeconds($values[0]),
            'substring', 'substr' => self::cut((string) $values[0], (int) $values[1], isset($values[2]) ? (int) $values[2] : null),
            'left' => (int) $values[1] <= 0 ? '' : self::cut((string) $values[0], 1, (int) $values[1]),
            'right' => (int) $values[1] <= 0 ? '' : (self::text('strlen', $values[0]) <= (int) $values[1] ? (string) $values[0] : self::cut((string) $values[0], -(int) $values[1], null)),
            'trim', 'ltrim', 'rtrim' => count($values) === 1 ? $name((string) $values[0], ' ') : throw new NotModelled("{$name}() with two arguments is not modelled"),
            'replace' => $values[1] === '' ? (string) $values[0] : str_replace((string) $values[1], (string) $values[2], (string) $values[0]),
            'lpad', 'rpad' => self::pad((string) $values[0], (int) $values[1], (string) ($values[2] ?? ' '), $name === 'lpad' ? STR_PAD_LEFT : STR_PAD_RIGHT),
            'sign' => self::toPlain($values[0]) <=> 0,
            'cast' => match ($values[1]) {
                'int', 'integer', 'signed', 'unsigned', 'bigint' => $values[0] instanceof Decimal ? $values[0]->rescale(0)->units : (is_float($values[0]) ? (int) round($values[0]) : (int) $values[0]),
                'char', 'text', 'varchar', 'character' => (string) $values[0],
                'date' => substr(ColumnType::readTime((string) $values[0]) ?? throw new NotModelled("'{$values[0]}' as a date is not modelled"), 0, 10),
                'datetime', 'timestamp', 'timestamptz' => ColumnType::readTime((string) $values[0]) ?? throw new NotModelled("'{$values[0]}' as a time is not modelled"),
                'decimal', 'numeric' => self::toDecimal($values[0], $values[2] ?? null),
                'float', 'double', 'real' => (float) self::toPlain($values[0]),
                default => throw new NotModelled("CAST AS {$values[1]} is not modelled"),
            },
            'hex' => $values[0] === null ? null : strtoupper(is_int($values[0]) ? dechex($values[0]) : bin2hex((string) self::toPlain($values[0]))),
            'unhex' => $values[0] === null || !ctype_xdigit($hex = (string) self::toPlain($values[0])) ? null : hex2bin(strlen($hex) % 2 === 0 ? $hex : "0{$hex}"),
            default => throw new NotModelled("The SQL function {$name}() is not modelled"),
        };
    }

    private static function formatTime(int $time, string $format): string
    {
        $letters = ['Y' => 'Y', 'y' => 'y', 'm' => 'm', 'c' => 'n', 'd' => 'd', 'e' => 'j', 'H' => 'H', 'k' => 'G', 'h' => 'h', 'I' => 'h', 'l' => 'g', 'i' => 'i', 's' => 's', 'S' => 's', 'p' => 'A', 'M' => 'F', 'b' => 'M', 'W' => 'l', 'a' => 'D', 'w' => 'w', 'D' => 'jS', 'T' => 'H:i:s', 'r' => 'h:i:s A'];
        return (string) preg_replace_callback('/%(.)/s', static fn (array $match): string => isset($letters[$match[1]]) ? gmdate($letters[$match[1]], $time) : (in_array($match[1], ['j', 'U', 'u', 'V', 'v', 'X', 'x', 'f'], true) ? throw new NotModelled("DATE_FORMAT() with %{$match[1]} is not modelled") : $match[1]), $format);
    }

    protected static function readSeconds(mixed $value): int
    {
        $time = ColumnType::readTime((string) $value) ?? throw new NotModelled("'{$value}' is not a time in SQL");
        return (int) strtotime("{$time} UTC");
    }

    /** Part of a text: its first character is 1, and a number below 0 counts from the end. */
    protected static function cut(string $text, int $from, ?int $length): string
    {
        if ($from === 0 || ($length !== null && $length <= 0)) {
            return '';
        }
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return -$from > count($characters) ? '' : implode('', array_slice($characters, $from > 0 ? $from - 1 : $from, $length));
    }

    protected static function pad(string $text, int $length, string $with, int $side): string
    {
        return preg_match('/[^\x00-\x7F]/', $text . $with) === 1 || $with === '' ? throw new NotModelled('LPAD() and RPAD() of this text are not modelled') : substr(str_pad($text, $length, $with, $side), 0, max(0, $length));
    }

    /** @param list<mixed> $values */
    protected static function extreme(array $values, int $sign, ?string $kind): mixed
    {
        usort($values, static fn (mixed $a, mixed $b) => -$sign * static::compare($a, $b, $kind));
        $scale = max(-1, ...array_map(static fn (mixed $value) => $value instanceof Decimal ? $value->scale : -1, $values));
        return $scale >= 0 && is_int($values[0]) || $values[0] instanceof Decimal ? Decimal::of($values[0])->rescale($scale) : $values[0];
    }

    protected static function toPlain(mixed $value): mixed
    {
        return $value instanceof Decimal ? $value->toFloat() : $value;
    }

    protected static function toDecimal(mixed $value, ?int $scale): Decimal
    {
        $value = is_float($value) ? ColumnType::show($value) : $value;
        $decimal = Decimal::of($value) ?? throw new NotModelled("CAST('{$value}' AS DECIMAL) is not modelled");
        return $scale === null ? $decimal : $decimal->rescale($scale);
    }

    /** @var array<string, true> what comparisons leave to say, since they belong to no database */
    public static array $notes = [];

    /**
     * Compares two values that are not null: as numbers when one of them is a number.
     *
     * @param ?string $kind of the texts, as kindOf() names it
     */
    public static function compare(mixed $a, mixed $b, ?string $kind = null): int
    {
        $a = is_bool($a) ? (int) $a : $a;
        $b = is_bool($b) ? (int) $b : $b;
        if ($a instanceof Decimal || $b instanceof Decimal) {
            if (($a instanceof Decimal || is_int($a)) && ($b instanceof Decimal || is_int($b))) {
                return Decimal::compare(Decimal::of($a), Decimal::of($b));
            }
            // MySQL compares a decimal with a text as numbers.
            return (float) self::toPlain($a) <=> (float) self::toPlain($b);
        }
        if (is_string($a) && is_string($b)) {
            if ($a === $b || $kind === 'exact') {
                return strcmp($a, $b) <=> 0;
            }
            if ($kind === 'time' || $kind === 'date') {
                return strcmp(self::toTime($kind, $a), self::toTime($kind, $b)) <=> 0;
            }
            $order = Collation::compare($a, $b);
            if ($order === 0 && self::$notes === []) {
                self::$notes["The database took '{$a}' and '{$b}' for the same text, as MySQL does by default. PostgreSQL does not, nor does a column with a collation that ends in _bin"] = true;
            }
            return $order;
        }
        foreach ([$a, $b] as $text) {
            if (is_string($text) && !is_numeric($text) && preg_match('/^\d{4}-\d\d-\d\d/', $text) === 1) {
                throw new NotModelled("Comparing the date '{$text}' with a number is not modelled");
            }
        }
        // MySQL compares a text with a number as numbers: 'abc' is 0, and '12 pieces' is 12.
        return (is_string($a) ? (float) $a : $a) <=> (is_string($b) ? (float) $b : $b);
    }

    /** What ORDER BY says of two values. MySQL sorts an ENUM by the place of its values in the type, but compares it as a text. */
    protected static function order(mixed $a, mixed $b, ?string $kind): int
    {
        if ($kind !== null && str_starts_with($kind, 'enum:')) {
            $places = array_flip(json_decode(substr($kind, 5), true, flags: JSON_THROW_ON_ERROR));
            return ($places[$a] ?? -1) <=> ($places[$b] ?? -1);
        }
        return static::compare($a, $b, $kind);
    }

    /** A time as a text that sorts, whatever way it was written in. */
    protected static function toTime(string $kind, string $text): string
    {
        return ColumnType::readTime($text) ?? throw new DatabaseFailure('range', 'SQLSTATE[HY000]: General error: 1525 Incorrect ' . ($kind === 'date' ? 'DATE' : 'DATETIME') . " value: '{$text}'", 'HY000');
    }

    /**
     * How the texts of an expression are compared: `exact` when upper and lower case differ, `time` or `date` when they are
     * times, `text` when a COLLATE says that case does not count, and null for any other.
     *
     * @param list<mixed> $e
     * @param array<string, mixed> $env
     */
    protected function kindOf(array $e, array $env): ?string
    {
        switch ($e[0]) {
            case 'col':
                $position = strrpos($e[1], '.');
                $name = $position === false ? $e[1] : substr($e[1], $position + 1);
                for ($at = $env; $at !== null; $at = $at['outer'] ?? null) {
                    foreach ($position === false ? array_keys($at['of'] ?? []) : [substr($e[1], 0, $position)] as $alias) {
                        if (isset($at['derived'][$alias]) && array_key_exists($name, $at['derived'][$alias])) {
                            return $at['derived'][$alias][$name];
                        }
                        $table = $at['of'][$alias] ?? null;
                        if (isset($this->schema[$table]['columns'][$name])) {
                            return $this->kindOfColumn($table, $name);
                        }
                    }
                    if ($position === false && isset($at['named'][$name]) && $at['named'][$name] !== $e) {
                        return $this->kindOf($at['named'][$name], $at);
                    }
                }
                return null;
            case 'collate':
                return $e[2] ? 'exact' : 'text';
            case 'case':
                return $this->kindOfAll([...array_column($e[2], 1), $e[3]], $env, true);
            case 'sub':
                return $e[1]['columns'][0][0][0] === '*' ? null : $this->kindOf($e[1]['columns'][0][0], $this->envOfQuery($e[1], $env));
            case 'fn':
                return match ($e[1]) {
                    'now', 'current_timestamp', 'utc_timestamp' => 'time',
                    '->', '->>', 'json_extract', 'json_unquote', 'json_value' => 'exact',
                    'date', 'curdate', 'current_date' => 'date',
                    'date_add', 'date_sub', 'adddate', 'subdate', 'date_trunc' => 'time',
                    'lower', 'upper', 'concat' => $this->kindOfAll($e[2], $env, false) === 'exact' ? 'exact' : null,
                    'if' => $this->kindOfAll(array_slice($e[2], 1), $env, true),
                    'nullif' => $this->kindOfAll([$e[2][0]], $env, true),
                    'coalesce', 'ifnull', 'greatest', 'least', 'min', 'max' => $this->kindOfAll($e[2], $env, true),
                    'cast' => match ($e[2][1][1]) { 'binary' => 'exact', 'date' => 'date', 'datetime', 'timestamp', 'timestamptz' => 'time', default => null },
                    default => null,
                };
            case 'op':
                return $e[2][0] === 'interval' ? $this->kindOf($e[3], $env) : ($e[3][0] === 'interval' ? $this->kindOf($e[2], $env) : null);
        }
        return null;
    }

    /**
     * The kind of what is compared or chosen from. A result is a time only when all of its parts are, and one side is enough in a comparison.
     *
     * @param array<list<mixed>> $expressions
     * @param array<string, mixed> $env
     */
    protected function kindOfAll(array $expressions, array $env, bool $isResult): ?string
    {
        $kinds = array_map(fn (array $e) => $this->kindOf($e, $env), array_filter($expressions, static fn (array $e) => $e[0] !== '*' && !($e[0] === 'val' && $e[1] === null)));
        // Anywhere but in ORDER BY, an ENUM is a text.
        $kinds = array_map(static fn (?string $kind) => $kind === null || str_starts_with($kind, 'enum:') ? null : $kind, $kinds);
        foreach (['text', 'exact'] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }
        $times = array_filter($kinds, static fn (?string $kind) => $kind !== null);
        return $times === [] || ($isResult && count($times) < count($kinds)) ? null : (in_array('time', $times, true) ? 'time' : 'date');
    }

    protected function kindOfColumn(string $table, string $name): ?string
    {
        $column = $this->schema[$table]['columns'][$name] ?? null;
        return match (true) {
            $column === null => null,
            ($column['isExact'] ?? false) || ($column['isJson'] ?? false) => 'exact',
            $column['type'] === 'datetime' => 'time',
            $column['type'] === 'date' => 'date',
            isset($column['allowed']) => 'enum:' . json_encode($column['allowed'], JSON_THROW_ON_ERROR),
            default => null,
        };
    }

    /** What is the same for values that a database takes for the same. */
    protected static function keyOf(mixed $value, ?string $kind): mixed
    {
        return is_string($value) && $kind !== 'exact' ? Collation::key($value) : $value;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $outer
     * @return array<string, mixed> what is known of the expressions of a query before it has rows
     */
    protected function envOfQuery(array $query, ?array $outer): array
    {
        $env = ['rows' => [], 'of' => [], 'keys' => [], 'outer' => $outer];
        foreach ([$query['from'], ...array_column($query['joins'] ?? [], 1)] as $from) {
            if (is_array($from[0] ?? null)) {
                $env['derived'][$from[1]] = $this->describeColumns($from[0], null);
                $env['of'][$from[1]] = '';
            } elseif ($from !== null) {
                $env['of'][$from[1]] = $from[0];
            }
        }
        return $env;
    }

    /**
     * The names and kinds of the columns that a query gives, which it has without rows too.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $outer
     * @return array<string, ?string>
     */
    protected function describeColumns(array $query, ?array $outer): array
    {
        return array_column($this->listColumns($query, $outer), 1, 0);
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string>|null null when the columns of a table are not known
     */
    public function listNames(array $query): ?array
    {
        Names::check($query, $this->schema);
        foreach ($query['from'] === null ? [] : [$query['from'], ...array_column($query['joins'] ?? [], 1)] as [$table]) {
            if (is_array($table) ? $this->listNames($table) === null : ($this->schema[$table]['columns'] ?? null) === null && in_array('*', array_map(static fn (array $column) => $column[0][0], $query['columns']), true)) {
                return null;
            }
        }
        return array_column($this->listColumns($query, null), 0);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $outer
     * @return list<array{string, ?string}>
     */
    protected function listColumns(array $query, ?array $outer): array
    {
        $env = $this->envOfQuery($query, $outer);
        $columns = [];
        foreach ($query['columns'] as $column) {
            [$expression, $alias] = $column;
            if ($expression[0] !== '*') {
                $columns[] = [$alias ?? $this->nameOf($expression, $column[2] ?? null), $this->kindOf($expression, $env)];
                continue;
            }
            foreach (isset($expression[1]) ? [$expression[1]] : array_keys($env['of']) as $from) {
                foreach (isset($env['derived'][$from]) ? array_keys($env['derived'][$from]) : $this->getColumns($env['of'][$from]) as $name) {
                    $columns[] = [(string) $name, isset($env['derived'][$from]) ? $env['derived'][$from][$name] : $this->kindOfColumn($env['of'][$from], (string) $name)];
                }
            }
        }
        return $columns;
    }

    /**
     * The table and the column behind each column that a query gives.
     *
     * @param array<string, mixed> $query
     * @return list<array{name: string, alias: ?string, table: ?string, column: ?string, isCount: bool, isOptional: bool}> no table for an expression, or for a column of another query
     */
    public function listOrigins(array $query): array
    {
        $env = $this->envOfQuery($query, null);
        // Those that have no row for each one of the others.
        $optional = $before = [];
        foreach ([[null, $query['from']], ...$query['joins'] ?? []] as [$type, $from]) {
            if ($from !== null) {
                $optional = [...$optional, ...($type === 'left' ? [$from[1]] : []), ...($type === 'right' ? $before : [])];
                $before[] = $from[1];
            }
        }
        $find = static fn (string $name, ?string $alias, ?string $column) => ['name' => $name, 'alias' => $alias, 'table' => ($env['of'][$alias ?? ''] ?? '') ?: null, 'column' => $column, 'isCount' => false, 'isOptional' => in_array($alias, $optional, true)];
        $columns = [];
        foreach ($query['columns'] as $column) {
            [$expression, $alias] = $column;
            $name = $expression[0] === '*' ? '' : $alias ?? $this->nameOf($expression, $column[2] ?? null);
            if ($expression[0] === 'col') {
                $at = strrpos($expression[1], '.');
                $of = $at === false ? null : substr($expression[1], 0, $at);
                $wanted = $at === false ? $expression[1] : substr($expression[1], $at + 1);
                foreach ($of === null ? array_keys($env['of']) : [] as $from) {
                    $of ??= isset($env['derived'][$from]) ? (array_key_exists($wanted, $env['derived'][$from]) ? (string) $from : null) : (isset($this->schema[$env['of'][$from]]['columns'][$wanted]) ? (string) $from : null);
                }
                $columns[] = $find($name, $of, $wanted);
            } elseif ($expression[0] !== '*') {
                $columns[] = ['isCount' => $expression[0] === 'fn' && $expression[1] === 'count'] + $find($name, null, null);
            } else {
                foreach (isset($expression[1]) ? [$expression[1]] : array_keys($env['of']) as $from) {
                    foreach (isset($env['derived'][$from]) ? array_keys($env['derived'][$from]) : $this->getColumns($env['of'][$from]) as $one) {
                        $columns[] = $find((string) $one, (string) $from, (string) $one);
                    }
                }
            }
        }
        return $columns;
    }

    protected static function truth(mixed $value): ?bool
    {
        return $value === null ? null : (is_string($value) || $value instanceof Decimal ? (float) (string) $value != 0 : (bool) $value);
    }

    protected static function isTrue(mixed $value): bool
    {
        return self::truth($value) === true;
    }

    /** The mbstring extension is optional, and plain ASCII does not need it. */
    protected static function text(string $function, mixed $value): string|int
    {
        $text = (string) $value;
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return $function($text);
        }
        return is_callable("mb_{$function}") ? ("mb_{$function}")($text) : throw new NotModelled('SQL functions of text that is not ASCII need the mbstring extension');
    }
}
