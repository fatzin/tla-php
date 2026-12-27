<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Everything the processes of a scenario share, and the operations on it. An
 * operation is atomic; the ones in STEPS are where processes interleave, the
 * others happen together with the step before them.
 */
final class World
{
    /** Operations other processes can come between. */
    public const array STEPS = ['sql', 'statement', 'commit', 'rollback', 'step', 'call', 'sleep', 'cache_get', 'cache_put', 'cache_add', 'cache_forget', 'cache_increment', 'cache_flush', 'cache_untag', 'cache_expire', 'cache_forget_if', 'lock_get', 'lock_block', 'lock_wait', 'lock_release', 'lock_refresh', 'redis', 'redis_read', 'file', 'file_read', 'push', 'job_release', 'job_fail'];
    /** What becomes of a call to another system: it goes well, it never gets there, or the work is done and nobody hears of it. */
    public const int ANSWERED = 0;
    public const int REFUSED = 1;
    public const int UNANSWERED = 2;
    /** Operations that change nothing, allowed in invariants. */
    private const array READS = ['now', 'rows', 'recorded', 'answers', 'waiting', 'failed', 'cache_get', 'cache_ttl', 'columns', 'tables', 'catalog', 'cache_lock_owner', 'dialect', 'redis_read', 'file_read'];

    public readonly Database $database;
    private ?Ddl $ddl = null;
    /**
     * @var array{db: array<string, mixed>, cache: array<string, array{0: mixed, 1: ?int, 2?: int}>, queue: list<array<string, mixed>>, failed: list<array<string, mixed>>, records: array<string, list<mixed>>, now: int, pushed: int}
     */
    public array $state;

    public function __clone()
    {
        $this->database = clone $this->database;
    }

    /** @param string $dialect mysql or postgres */
    public function __construct(string $isolation, string $dialect = 'mysql')
    {
        $this->database = $dialect === 'postgres' ? new PostgresDatabase() : new Database();
        $this->database->isolation = $isolation;
        // 2026-01-01 00:00:00 UTC.
        $this->state = ['db' => $this->database->state, 'cache' => [], 'queue' => [], 'failed' => [], 'records' => [], 'answers' => [], 'now' => 1_767_225_600, 'pushed' => 0];
    }

    /**
     * Does an operation for a process.
     *
     * @param list<mixed> $args
     * @return list<array{list<mixed>, array<string, mixed>}> the possible answers, each with the state after it;
     *     an answer is ['ok', value] or ['fail', kind, message, SQL state]
     * @throws Blocked when it has to wait
     */
    public function apply(int $process, string $operation, array $args, bool $isReadOnly = false): array
    {
        if ($isReadOnly && !in_array($operation, self::READS, true) && !(($operation === 'sql' || $operation === 'statement') && $this->isSelect($operation, $args))) {
            throw new NotModelled('An invariant only looks: it cannot change the database, cache or queue');
        }
        $saved = $this->state;
        $this->database->state = $this->state['db'];
        $this->database->now = $this->state['now'];
        try {
            if ($operation === 'choose') {
                return array_map(fn (mixed $value) => [['ok', $value], $saved], $args[0]);
            }
            if ($operation === 'lock_block' && !$this->isFree($args[0], $args[1])) {
                // name, owner, for how long, how long it waits (null when it may always give up), and until when, once it has begun
                $until = $saved['cache']["lock:{$args[0]}"][1];
                $deadline = $args[4] ?? ($args[3] === null ? null : $saved['now'] + $args[3]);
                if ($deadline === null || $until === null || $until >= $deadline) {
                    // The one that has it may be slow. When it is not, this step comes after it let go.
                    return [[['ok', false], $saved]];
                }
                if (($args[4] ?? null) === null) {
                    return [[['ok', $deadline], $saved]];
                }
                throw new Blocked([], "the lock '{$args[0]}'");
            }
            if ($operation === 'lock_wait' && !$this->isFree($args[0], $args[1])) {
                throw new Blocked([], "the lock '{$args[0]}'");
            }
            $value = $this->perform($process, $operation, $args);
            $answer = ['ok', $value];
        } catch (DatabaseFailure $failure) {
            $answer = ['fail', $failure->kind, TemporaryTables::show($failure->getMessage()), $failure->sqlState];
        } catch (Blocked $blocked) {
            $this->state = $saved;
            throw $blocked->state === null ? $blocked : new Blocked($blocked->by, $blocked->on, ['db' => $blocked->state] + $saved);
        } catch (NotModelled $error) {
            $this->state = $saved;
            throw $error;
        }
        $this->state['db'] = $this->database->state;
        $after = $this->state;
        $this->state = $saved;
        return [[$answer, $after]];
    }

    /**
     * @param list<mixed> $args
     * @return array<string, mixed>
     */
    public function toStatement(string $operation, array $args): array
    {
        $statement = $operation === 'sql' ? Sql::parse($args[0], $args[1] ?? []) : $args[0];
        if (isset($statement['isAll'])) {
            $columns = ($this->database->schema[$statement['table']]['columns'] ?? null) === null ? throw new NotModelled("INSERT INTO {$statement['table']} without names needs the columns of the table") : $this->database->getColumns($statement['table']);
            unset($statement['isAll']);
            if (isset($statement['query'])) {
                $statement['columns'] = $columns;
            }
            foreach ($statement['rows'] as $index => $values) {
                if (count($values) !== count($columns) && !(Sql::$isPostgres && count($values) < count($columns))) {
                    throw new DatabaseFailure('syntax', 'SQLSTATE[21S01]: Insert value list does not match column list: 1136 Column count doesn\'t match value count at row ' . ($index + 1), '21S01');
                }
                $statement['rows'][$index] = array_combine(array_slice($columns, 0, count($values)), $values);
            }
        }
        return $statement;
    }

    /** @param list<mixed> $args */
    private function isSelect(string $operation, array $args): bool
    {
        try {
            return $this->toStatement($operation, $args)['kind'] === 'select';
        } catch (DatabaseFailure) {
            // It answers with an error, and changes nothing.
            return true;
        }
    }

    /** @param list<mixed> $args */
    private function describeStatement(string $operation, array $args): string
    {
        try {
            return Describe::statement($this->toStatement($operation, $args));
        } catch (DatabaseFailure) {
            return trim((string) preg_replace('/\s+/', ' ', is_string($args[0]) ? $args[0] : 'statement'));
        }
    }

    private function endTransaction(int $process, bool $isKept): mixed
    {
        try {
            return $isKept ? $this->commit($process) : $this->database->rollBack($process);
        } finally {
            if (isset($this->state['temporary'][$process]) && !$this->database->isOpen($process)) {
                $this->state = TemporaryTables::endTransaction($this->database, $this->state, $process, $isKept);
            }
        }
    }

    /** @param list<mixed> $args */
    private function perform(int $process, string $operation, array $args): mixed
    {
        $db = $this->database;
        $state = &$this->state;
        switch ($operation) {
            case 'sql':
            case 'statement':
                if (isset($state['temporary'][$process]) && $operation === 'sql') {
                    $args[0] = TemporaryTables::rename($state, $process, $args[0]);
                }
                try {
                    $statement = $this->toStatement($operation, $args);
                } catch (DatabaseFailure $failure) {
                    throw $db->refuse($process, $failure);
                }
                $db->countsFound = $operation === 'sql' ? ($args[2] ?? false) : ($statement['countsFound'] ?? false);
                $db->keepsSame = $operation === 'sql' && ($args[4] ?? false);
                $db->isStrict = !($operation === 'sql' ? ($args[3] ?? false) : ($statement['isLax'] ?? false));
                $db->checksKeys = $operation !== 'sql' || !($args[5] ?? false);
                return match ($statement['kind']) {
                    'begin' => $db->begin($process),
                    'commit' => $this->endTransaction($process, true),
                    'rollback' => $this->endTransaction($process, false),
                    default => $db->run($process, $statement),
                };
            case 'isolate':
                if ($db instanceof PostgresDatabase) {
                    $db->isolate($process, ...$args);
                }
                return null;
            case 'in_transaction':
                return $db->isOpenForDriver($process);
            case 'begin':
                $db->needOpen($process, false);
                $db->begin($process, $args[0] ?? null);
                return null;
            case 'commit':
                $db->needOpen($process, true);
                $this->endTransaction($process, true);
                return null;
            case 'rollback':
                $db->needOpen($process, true);
                $this->endTransaction($process, false);
                return null;
            case 'savepoint':
                $db->savepoint($process, $args[0] ?? null);
                return null;
            case 'release':
                $db->release($process, $args[0] ?? null);
                return null;
            case 'rollback_to':
                $db->rollBackToSavepoint($process, $args[0] ?? null);
                return null;
            case 'insert':
                if (!isset($db->schema[$args[0]])) {
                    $db->declare($args[0], null);
                }
                return $db->run($process, ['kind' => 'insert', 'table' => $args[0], 'rows' => [array_map(static fn (mixed $value) => ['val', $value], $args[1])], 'conflict' => null, 'set' => []])['ids'][0];
            case 'ddl':
                try {
                    $run = fn (string $sql): array => ($this->ddl ??= new Ddl($db, $db instanceof PostgresDatabase))->run($sql);
                    return $process === 0 ? $run($args[0]) : TemporaryTables::change($db, $state, $process, $args[0], $run) ?? throw new NotModelled('A process that changes the tables themselves is not modelled');
                } catch (DatabaseFailure $failure) {
                    throw $db instanceof PostgresDatabase ? Postgres::translate($failure) : $failure;
                }
            case 'declare':
                $db->declare(...$args);
                return null;
            case 'sequence':
                if ($db instanceof PostgresDatabase) {
                    $db->sequences[$args[0]] = [$args[1], $args[2]];
                }
                return null;
            case 'columns':
                return isset($db->schema[$args[0]]) ? ['id' => $db->schema[$args[0]]['id'], 'columns' => $db->schema[$args[0]]['columns'], 'names' => $db->getColumns($args[0]), 'unique' => $db->schema[$args[0]]['unique'], 'foreign' => $db->schema[$args[0]]['foreign']] : null;
            case 'catalog':
                return !$db instanceof PostgresDatabase && Show::isOne($args[0]) ? Show::read($db, $args[0], $args[2], $args[1]) : Catalog::read($db, ...$args);
            case 'tables':
                return array_map(strval(...), array_keys($db->schema));
            case 'dialect':
                return $db instanceof PostgresDatabase ? 'postgres' : 'mysql';
            case 'next_number':
                // Of a sequence, before the row is there.
                return $db instanceof PostgresDatabase ? $db->takeNumber($args[0]) : throw new NotModelled('MySQL has no sequences');
            case 'names':
                // The columns that a query gives, which it has without rows too; null when nothing says which.
                if ($args[0] === 'sql' && !$db instanceof PostgresDatabase && Show::isOne($args[1])) {
                    return Show::listNames($args[1], $args[3] ?? 'app');
                }
                $query = $args[0] === 'sql' ? Sql::parse($args[1], $args[2] ?? []) : $args[1];
                return $query['kind'] === 'select' ? $db->listNames($query) : [];
            case 'origins':
                // The same, with what MySQL tells of each column.
                if ($db instanceof PostgresDatabase || Catalog::isAbout($args[0]) || Show::isOne($args[0])) {
                    return null;
                }
                $query = Sql::parse($args[0], $args[1] ?? []);
                return match (true) {
                    $query['kind'] !== 'select' => [],
                    default => $db->listNames($query) === null ? null : array_map(static fn (array $column) => Catalog::describe($db, $column), $db->listOrigins($query)),
                };
            case 'rows':
                return array_values($db->getCommitted($args[0]));
            case 'step':
                return null;
            case 'call':
                return self::ANSWERED;
            case 'sleep':
                $state['now'] += $args[0];
                return null;
            case 'now':
                return $state['now'];
            case 'record':
                $state['records'][$args[0]][] = $args[1];
                ksort($state['records']);
                return null;
            case 'answer':
                $state['answers'][] = ['by' => $process, 'to' => $args[0], 'status' => $args[1], 'text' => $args[2]];
                // Who was answered first is nobody's business, and would only make more states.
                usort($state['answers'], static fn (array $a, array $b) => $a['by'] <=> $b['by']);
                return null;
            case 'answers':
                return array_column($state['answers'], 'status');
            case 'recorded':
                return $state['records'][$args[0]] ?? [];
            case 'cache_get':
                $value = $this->read($args[0]);
                if ($value === null && ($args[1] ?? false)) {
                    // A store that takes away what it finds too old.
                    unset($state['cache'][$args[0]]);
                }
                return $value;
            case 'cache_flush':
                foreach (array_keys($state['cache']) as $key) {
                    if (str_starts_with((string) $key, $args[0]) && !str_starts_with((string) $key, 'lock:') && !str_starts_with((string) $key, 'redis:') && !str_starts_with((string) $key, 'fs:')) {
                        unset($state['cache'][$key]);
                    }
                }
                return true;
            case 'cache_untag':
                // The items of a tag, and that they have it: see SharedTags in stubs/borders.php.
                foreach (array_keys($state['cache']) as $key) {
                    if (str_starts_with((string) $key, "{$args[0]}\0")) {
                        unset($state['cache'][$key], $state['cache'][substr((string) $key, strlen($args[0]) + 1)]);
                    }
                }
                return true;
            case 'cache_put':
                $this->put($args[0], $args[1], $args[2] ?? null);
                return true;
            case 'cache_add':
                if ($this->read($args[0]) !== null) {
                    return false;
                }
                $this->put($args[0], $args[1], $args[2] ?? null);
                return true;
            case 'cache_forget':
                $had = $this->read($args[0]) !== null;
                unset($state['cache'][$args[0]]);
                return $had;
            case 'cache_expire':
                $value = $this->read($args[0]);
                if ($value !== null) {
                    $this->put($args[0], $value, $args[1]);
                }
                return $value !== null;
            case 'cache_forget_if':
                $isSame = $this->read($args[0]) === $args[1];
                if ($isSame) {
                    unset($state['cache'][$args[0]]);
                }
                return $isSame;
            case 'cache_ttl':
                $until = $this->read($args[0]) === null ? 0 : $state['cache'][$args[0]][1];
                return $until === null ? null : max(0, $until - $state['now']);
            case 'cache_increment':
                // key, amount, and whether the store adds only to what it still has in its table, also when that ran out
                $isInTable = $args[2] ?? false;
                if ($isInTable && !isset($state['cache'][$args[0]])) {
                    return false;
                }
                $kept = ($isInTable ? $state['cache'][$args[0]][0] : $this->read($args[0])) ?? 0;
                // What the store does with something else than a number: it takes the number it begins with, answers false, or fails.
                $otherwise = $args[3] ?? null;
                if ($otherwise === 'cast' || ($otherwise === 'false' && is_numeric($kept))) {
                    $kept = (int) $kept;
                } elseif ($otherwise === 'false') {
                    return false;
                }
                if (!is_numeric($kept) || ($otherwise === 'refuse' && preg_match('/^(0|-?[1-9]\d*)$/', (string) $kept) !== 1)) {
                    throw new NotModelled("Adding to '{$args[0]}', which is not a number, is not modelled");
                }
                $value = $kept + $args[1];
                // One that ran out starts again, and then never does.
                $state['cache'][$args[0]] = [$value, !$isInTable && $this->read($args[0]) === null ? null : $state['cache'][$args[0]][1]];
                ksort($state['cache']);
                return $value;
            case 'lock_get':
            case 'lock_block':
            case 'lock_wait':
                if (!$this->isFree($args[0], $args[1])) {
                    return false;
                }
                $this->put("lock:{$args[0]}", $args[1], $args[2] ?? null);
                if ($args[$operation === 'lock_block' ? 5 : 3] ?? false) {
                    // It lasts as long as the connection or the process that took it.
                    $state['cache']["lock:{$args[0]}"][2] = $process;
                }
                return true;
            case 'lock_release':
                $isOwner = $this->read("lock:{$args[0]}") === $args[1] || $args[1] === null;
                if ($isOwner) {
                    unset($state['cache']["lock:{$args[0]}"]);
                }
                return $isOwner;
            case 'lock_refresh':
                $isOwner = $this->read("lock:{$args[0]}") === $args[1];
                if ($isOwner) {
                    $this->put("lock:{$args[0]}", $args[1], $args[2]);
                }
                return $isOwner;
            case 'cache_lock_owner':
                return $this->read("lock:{$args[0]}");
            case 'redis':
            case 'redis_read':
                // a command of Redis on a hash, a list, a set or a sorted set
                return RedisData::run($state, $args[0], $args[1] ?? []);
            case 'file':
            case 'file_read':
                // a call on the files of a disk
                return FileData::run($state, $args[0], $args[1] ?? []);
            case 'push':
                // name, payload, delay, whether the queue is a table of the database, and how long a worker may keep the job (see Lease)
                $entry = ['id' => ++$state['pushed'], 'name' => $args[0], 'job' => $args[1], 'attempts' => 1, 'delivery' => 1, 'at' => $state['now'] + ($args[2] ?? 0), 'lease' => ($args[4] ?? []) + Lease::NONE];
                if (($args[3] ?? false) && $db->isOpen($process)) {
                    $db->push($process, $entry);
                } else {
                    $state['queue'][] = $entry;
                }
                return $state['pushed'];
            case 'waiting':
                return array_column($state['queue'], 'name');
            case 'failed':
                return array_column($state['failed'], 'name');
            case 'job_release':
                $entry = $args[0];
                $state['queue'][] = ['attempts' => $entry['attempts'] + 1, 'at' => $state['now'] + ($args[1] ?? 0)] + $entry;
                return null;
            case 'job_fail':
                $state['failed'][] = $args[0];
                return null;
        }
        throw new NotModelled("The operation {$operation} does not exist");
    }

    private function commit(int $process): null
    {
        $this->state['queue'] = [...$this->state['queue'], ...$this->database->commit($process)];
        return null;
    }

    private function read(string $key): mixed
    {
        [$value, $until] = $this->state['cache'][$key] ?? [null, null];
        return $until !== null && $until <= $this->state['now'] ? null : $value;
    }

    private function put(string $key, mixed $value, ?int $seconds): void
    {
        $this->state['cache'][$key] = [$value, $seconds === null || $seconds === 0 ? null : $this->state['now'] + $seconds];
        ksort($this->state['cache']);
    }

    /**
     * Without the locks that end with their process.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function withoutLocksOf(array $state, int $process): array
    {
        $state = isset($state['temporary'][$process]) ? TemporaryTables::leave($state, $process) : $state;
        $state['db'] = Database::disconnect($state['db'], $process);
        $state['cache'] = array_filter($state['cache'], static fn (array $kept) => ($kept[2] ?? null) !== $process);
        return $state;
    }

    /**
     * The seconds until the first lock runs out, or null if none does.
     *
     * @param array<string, mixed> $state
     */
    public static function untilLockExpires(array $state): ?int
    {
        $left = [];
        foreach ($state['cache'] as $key => [, $until]) {
            if (str_starts_with((string) $key, 'lock:') && $until !== null && $until > $state['now']) {
                $left[] = $until - $state['now'];
            }
        }
        return $left === [] ? null : min($left);
    }

    private function isFree(string $name, string $owner): bool
    {
        return $this->read("lock:{$name}") === null;
    }

    /**
     * What an operation does, for people.
     *
     * @param list<mixed> $args
     */
    public function describe(string $operation, array $args): string
    {
        $show = static fn (mixed $value) => is_string($value) && strlen($value) > 60 ? "'" . substr($value, 0, 57) . "...'" : (is_string($value) ? "'{$value}'" : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        return match ($operation) {
            'sql', 'statement' => $this->describeStatement($operation, $args),
            'step', 'call' => (string) $args[0],
            'sleep' => $args[0] === 0 ? 'pause' : "sleep {$args[0]} s",
            'cache_get' => "cache: read {$show($args[0])}",
            'cache_put' => "cache: write {$show($args[0])} = {$show($args[1])}",
            'cache_add' => "cache: add {$show($args[0])} if absent",
            'cache_forget' => "cache: forget {$show($args[0])}",
            'lock_refresh' => "lock: keep {$show($args[0])} for {$args[2]} s",
            'cache_expire' => "cache: keep {$show($args[0])} for {$args[1]} s",
            'cache_forget_if' => "cache: forget {$show($args[0])} if it is {$show($args[1])}",
            'cache_flush' => 'cache: forget everything',
            'cache_untag' => "cache: forget what has the tag {$show($args[0])}",
            'cache_increment' => "cache: add {$args[1]} to {$show($args[0])}",
            'lock_get' => "lock: take {$show($args[0])}",
            'lock_block', 'lock_wait' => "lock: wait for {$show($args[0])}",
            'lock_release' => "lock: release {$show($args[0])}" . (($args[2] ?? '') === '' ? '' : " ({$args[2]})"),
            'redis', 'redis_read' => 'redis: ' . strtoupper((string) $args[0]) . (isset($args[1][0]) && is_string($args[1][0]) ? ' ' . preg_replace('/^redis:/', '', $args[1][0]) : ''),
            'file', 'file_read' => 'disk: ' . $args[0] . (isset($args[1][1]) && is_string($args[1][1]) ? " {$args[1][1]}" : ''),
            'push' => "queue: push {$args[0]}" . (($args[2] ?? 0) > 0 ? " in {$args[2]} s" : ''),
            'job_release' => 'queue: put the job back' . (($args[1] ?? 0) > 0 ? " in {$args[1]} s" : ''),
            'job_fail' => 'queue: the job failed for good',
            default => $operation,
        };
    }
}
