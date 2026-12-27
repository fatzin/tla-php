<?php

declare(strict_types=1);

// Laravel, as the interpreter of `tla php` runs it: what its classes do to the
// database, cache and queue. It answers as the framework does, and parts
// follow its code: see THIRD-PARTY.md. What is not here is an error, never ignored. This file is read, never executed.

namespace Illuminate\Contracts\Support {
    interface Arrayable { public function toArray(); }
    interface Jsonable { public function toJson($options = 0); }
    interface Responsable { public function toResponse($request); }
    interface Htmlable { public function toHtml(); }
    interface Renderable { public function render(); }
    interface MessageProvider { public function getMessageBag(); }
    interface MessageBag extends Arrayable, \Countable {}
}

namespace Illuminate\Database {

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

class QueryException extends \PDOException
{
    public $connectionName = 'mysql';
    protected $sql = '';
    protected $bindings = [];
    public function getSql() { return $this->sql; }
    public function getBindings() { return $this->bindings; }
}
class UniqueConstraintViolationException extends QueryException {}
class DeadlockException extends \PDOException {}
class LostConnectionException extends \LogicException {}
class LazyLoadingViolationException extends \RuntimeException
{
    public $model;
    public $relation;
    public function __construct($model, $relation)
    {
        parent::__construct("Attempted to lazy load [{$relation}] on model [" . $model::class . '] but lazy loading is disabled.');
        [$this->model, $this->relation] = [$model::class, $relation];
    }
}
class RecordsNotFoundException extends \RuntimeException {}
class RecordNotFoundException extends RecordsNotFoundException {}
class MultipleRecordsFoundException extends \RuntimeException
{
    public $count;
    public function __construct($count, $code = 0, $previous = null) { $this->count = $count; parent::__construct("{$count} records were found.", $code, $previous); }
    public function getCount() { return $this->count; }
}

interface ConnectionInterface { const MODELLED_BY = Connection::class; }
interface ConnectionResolverInterface { const MODELLED_BY = DatabaseManager::class; }

/** The one database of the model, and the transaction of this process. */
class Connection implements ConnectionInterface
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['run'];
    const IS_SHARED = true;
    private static int $level = 0;
    private static ?ModelledTransactions $manager = null;
    private static function manager(): ModelledTransactions { return self::$manager ??= new ModelledTransactions(); }

    private static function isStrict(): bool
    {
        $name = config('database.default', '') ?: 'mysql';
        $isStrict = config("database.connections.{$name}.strict", true) !== false;
        if (!$isStrict) {
            \TlaPhp\note("'strict' is false: the database cuts or changes a value that does not fit its column, without an error.");
        }
        return $isStrict;
    }
    public static function run(string $operation, mixed ...$arguments): mixed
    {
        try {
            return \TlaPhp\op($operation, ...(self::isStrict() ? $arguments : \TlaPhp\Php\Db::withoutStrict($operation, $arguments)));
        } catch (\TlaPhp\Php\DatabaseError $error) {
            if (!in_array($operation, ['sql', 'statement'], true)) {
                // Laravel asks PDO for these itself, and gives its error as it is.
                $exception = new \PDOException($error->getMessage());
                \TlaPhp\write_property($exception, 'code', $error->kind === 'transaction' ? 0 : $error->sqlState);
                $exception->errorInfo = $error->kind === 'transaction' ? null : [$error->sqlState, $error->errno, $error->text];
                throw $exception;
            }
            $class = $error->kind === 'unique' ? UniqueConstraintViolationException::class : QueryException::class;
            $exception = new $class($error->getMessage() . ' (Connection: mysql)');
            \TlaPhp\write_property($exception, 'code', $error->sqlState);
            $exception->errorInfo = [$error->sqlState, $error->errno, $error->text];
            throw $exception;
        }
    }

    public function connection($name = null): static { return $this; }
    public function getDriverName() { return 'mysql'; }
    public function getName() { return 'mysql'; }
    public function getTablePrefix() { return ''; }
    public function table($table, $as = null): Builder { return (new Builder())->from($table, $as); }
    public function query(): Builder { return new Builder(); }
    public function raw($value): Expression { return new Expression($value); }

    public function select($query, $bindings = [], $useReadPdo = true) { return array_map(fn ($row) => (object) $row, $this->sql($query, $bindings)); }
    public function selectOne($query, $bindings = []) { return $this->select($query, $bindings)[0] ?? null; }
    public function scalar($query, $bindings = []) { $row = $this->sql($query, $bindings)[0] ?? null; return $row === null ? null : reset($row); }
    public function insert($query, $bindings = []) { $this->sql($query, $bindings); return true; }
    public function update($query, $bindings = []) { return $this->sql($query, $bindings); }
    public function delete($query, $bindings = []) { return $this->sql($query, $bindings); }
    public function affectingStatement($query, $bindings = []) { return $this->sql($query, $bindings); }
    public function statement($query, $bindings = []) { $this->sql($query, $bindings); return true; }
    public function unprepared($query) { $this->sql($query, []); return true; }
    private function sql($query, array $bindings): mixed
    {
        $result = self::run('sql', $query instanceof Expression ? $query->getValue() : $query, $bindings);
        return is_array($result) && isset($result['ids']) ? $result['count'] : $result;
    }

    public function transactionLevel() { return self::$level; }

    public function beginTransaction()
    {
        self::$level === 0 ? self::run('begin') : self::run('savepoint', 'trans' . (self::$level + 1));
        self::$level++;
        self::manager()->begin(self::$level);
    }

    public function commit()
    {
        if (self::$level === 0) {
            return;
        }
        self::end();
        self::$level--;
        self::manager()->commit(self::$level + 1, self::$level);
    }

    private static function end(): void
    {
        if (self::$level === 1) {
            self::run('commit');
            return;
        }
        try {
            // Laravel sends nothing for a nested one. Its savepoint is only forgotten here, so nothing goes wrong when there is none any more.
            \TlaPhp\op('release');
        } catch (\TlaPhp\Php\DatabaseError) {
        }
    }

    private static function goBack(int $toLevel): void
    {
        if ($toLevel > 0) {
            self::run('rollback_to', 'trans' . ($toLevel + 1));
        } elseif (\TlaPhp\op('in_transaction')) {
            self::run('rollback');
        }
    }

    public function rollBack($toLevel = null)
    {
        $toLevel ??= self::$level - 1;
        if ($toLevel < 0 || $toLevel >= self::$level) {
            return;
        }
        if ($toLevel !== 0 && $toLevel !== self::$level - 1) {
            \TlaPhp\unsupported('rollBack() to a level between the first and the last is not modelled');
        }
        self::goBack($toLevel);
        self::$level = $toLevel;
        self::manager()->rollback(self::$level);
    }

    public function transaction(\Closure $callback, $attempts = 1)
    {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->beginTransaction();
            try {
                $result = $callback($this);
            } catch (\Throwable $error) {
                $isDeadlock = self::isDeadlock($error);
                if ($isDeadlock && self::$level > 1) {
                    // MySQL ended the whole transaction: the outer one must know.
                    try {
                        self::goBack(self::$level - 1);
                    } catch (\Throwable) {
                    }
                    self::$level--;
                    self::manager()->rollback(self::$level);
                    throw new DeadlockException($error->getMessage(), is_int($error->getCode()) ? $error->getCode() : 0, $error);
                }
                $this->rollBack();
                if ($isDeadlock && $attempt < $attempts) {
                    continue;
                }
                throw $error;
            }
            $level = self::$level;
            try {
                self::end();
            } catch (\Throwable $error) {
                self::$level = max(0, self::$level - 1);
                self::manager()->rollback(self::$level);
                if (self::isDeadlock($error) && $attempt < $attempts) {
                    if (\TlaPhp\op('in_transaction')) {
                        self::run('rollback');
                    }
                    continue;
                }
                throw $error;
            }
            self::$level = max(0, self::$level - 1);
            self::manager()->commit($level, self::$level);
            return $result;
        }
    }

    private static function isDeadlock(\Throwable $error): bool
    {
        if ($error instanceof \PDOException && ($error->getCode() === '40001' || $error->getCode() === 40001)) {
            return true;
        }
        foreach (['Deadlock found when trying to get lock', 'deadlock detected', 'Lock wait timeout exceeded; try restarting transaction'] as $text) {
            if (str_contains($error->getMessage(), $text)) {
                return true;
            }
        }
        return false;
    }

    public function afterCommit($callback) { self::manager()->addCallback($callback); }
    public function afterRollBack($callback) { self::manager()->addCallbackForRollback($callback); }
}

/** A transaction or savepoint, with what waits for its end. */
class ModelledTransactionRecord
{
    public $level;
    public $parent;
    protected $callbacks = [];
    protected $callbacksForRollback = [];
    public function __construct($level, ?ModelledTransactionRecord $parent = null) { [$this->level, $this->parent] = [$level, $parent]; }
    public function addCallback($callback) { $this->callbacks[] = $callback; }
    public function addCallbackForRollback($callback) { $this->callbacksForRollback[] = $callback; }
    public function executeCallbacks() { foreach ($this->callbacks as $callback) { $callback(); } }
    public function executeCallbacksForRollback() { foreach ($this->callbacksForRollback as $callback) { $callback(); } }
}

/** Step by step what the DatabaseTransactionsManager of Laravel does, for the one connection of the model. */
class ModelledTransactions
{
    private array $committed = [];
    private array $pending = [];
    private ?ModelledTransactionRecord $current = null;

    public function begin($level) { $this->pending[] = $this->current = new ModelledTransactionRecord($level, $this->current); }

    public function commit($levelBeingCommitted, $newLevel)
    {
        $isDone = fn ($record) => $record->level >= $levelBeingCommitted;
        // Those that ended earlier come first, so a nested one before the one around it.
        $this->committed = array_merge($this->committed, array_filter($this->pending, $isDone));
        $this->pending = array_values(array_filter($this->pending, fn ($record) => !$isDone($record)));
        $this->current = $this->current?->parent;
        if ($newLevel !== 0) {
            return;
        }
        $committed = $this->committed;
        $this->committed = [];
        foreach ($committed as $record) {
            $record->executeCallbacks();
        }
    }

    public function rollback($newLevel)
    {
        if ($newLevel === 0) {
            $records = $this->committed;
            for ($record = $this->current; $record !== null; $record = $record->parent) {
                $records[] = $record;
            }
            usort($records, fn ($a, $b) => $b->level <=> $a->level);
            foreach ($records as $record) {
                $record->executeCallbacksForRollback();
            }
            $this->current = null;
            $this->pending = $this->committed = [];
            return;
        }
        $this->pending = array_values(array_filter($this->pending, fn ($record) => $record->level <= $newLevel));
        do {
            $this->forgetChildrenOf($this->current);
            $this->current->executeCallbacksForRollback();
            $this->current = $this->current->parent;
        } while ($this->current !== null && $this->current->level > $newLevel);
    }

    /** Those that committed inside of one that is rolled back go with it, and their own children too. */
    private function forgetChildrenOf(ModelledTransactionRecord $parent): void
    {
        $removed = array_filter($this->committed, fn ($record) => $record->parent === $parent);
        $this->committed = array_values(array_filter($this->committed, fn ($record) => $record->parent !== $parent));
        foreach ($removed as $record) {
            $this->forgetChildrenOf($record);
        }
        foreach ($removed as $record) {
            $record->executeCallbacksForRollback();
        }
    }

    public function addCallback($callback)
    {
        if ($this->pending === []) {
            $callback();
        } else {
            $this->pending[array_key_last($this->pending)]->addCallback($callback);
        }
    }

    public function addCallbackForRollback($callback)
    {
        if ($this->pending !== []) {
            $this->pending[array_key_last($this->pending)]->addCallbackForRollback($callback);
        }
    }
}
class DatabaseManager extends Connection {}
class MySqlConnection extends Connection {}

}

namespace Illuminate\Contracts\Database\Query {
    interface Expression {}
    interface Builder {}
}

namespace Illuminate\Contracts\Database\Eloquent {
    interface Builder {}
    interface Castable { public static function castUsing(array $arguments); }
    interface CastsAttributes { public function get($model, string $key, mixed $value, array $attributes); public function set($model, string $key, mixed $value, array $attributes); }
    interface CastsInboundAttributes { public function set($model, string $key, mixed $value, array $attributes); }
    interface ComparesCastableAttributes { public function compare($model, string $key, mixed $firstValue, mixed $secondValue); }
    interface SerializesCastableAttributes { public function serialize($model, string $key, mixed $value, array $attributes); }
}

namespace Illuminate\Database\Query {

use Illuminate\Database\Connection;
use Illuminate\Support\Collection;

class Expression implements \Illuminate\Contracts\Database\Query\Expression
{
    protected $value;
    public function __construct($value) { $this->value = $value; }
    public function getValue($grammar = null) { return $this->value; }
}

/** Builds statements as the model of the database takes them. */
class Builder implements \Illuminate\Contracts\Database\Query\Builder
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['keyName', 'newNested', 'getTable', 'column', 'columns', 'newSubquery', 'add', 'getCondition', 'nested', 'test', 'toStatement', 'rows', 'wrap', 'selection', 'change', 'insertRows', 'shift', 'aggregate'];
    protected ?array $source = null;
    protected ?array $selected = null;
    protected bool $isDistinct = false;
    protected array $joined = [];
    protected ?array $condition = null;
    protected array $grouped = [];
    protected ?array $having = null;
    protected array $ordered = [];
    protected ?int $limited = null;
    protected ?int $skipped = null;
    protected ?string $locked = null;

    /** The key of the table, which find() uses. */
    protected function keyName(): string { return 'id'; }
    protected function newNested(): Builder { return new static(); }

    // What it is about

    public function from($table, $as = null): static
    {
        if (!is_string($table)) {
            return $this->fromSub($table, $as);
        }
        if (preg_match('/^(\S+)\s+as\s+(\S+)$/i', $table, $match) === 1) {
            [$table, $as] = [$match[1], $match[2]];
        }
        $this->source = [$table, $as ?? $table];
        return $this;
    }
    public function fromSub($query, $as): static { $this->source = [$this->subquery_($query), $as]; return $this; }
    private function subquery_($query): array
    {
        if ($query instanceof \Closure) {
            $query($made = $this->newSubquery());
            $query = $made;
        }
        if (is_string($query)) {
            return \TlaPhp\sql('statement', $query);
        }
        return is_object($query) && method_exists($query, 'toStatement') ? $query->toStatement() : \TlaPhp\unsupported('This query in place of a table is not modelled');
    }
    public function getTable(): string { return $this->source[0]; }

    protected function column($column): array
    {
        if ($column instanceof Expression) {
            return \TlaPhp\sql('expression', (string) $column->getValue());
        }
        return ['col', $column];
    }
    protected function columns($columns): array
    {
        $parsed = [];
        foreach (is_array($columns) ? $columns : [$columns] as $alias => $column) {
            if ($column instanceof Expression) {
                array_push($parsed, ...\TlaPhp\sql('columns', (string) $column->getValue()));
            } elseif (!is_string($column)) {
                if ($column instanceof \Closure) {
                    $column($query = $this->newSubquery());
                    $column = $query;
                }
                $parsed[] = [['sub', $column->toStatement()], $alias];
            } elseif ($column === '*') {
                $parsed[] = [['*'], null];
            } elseif (str_ends_with($column, '.*')) {
                $parsed[] = [['*', substr($column, 0, -2)], null];
            } elseif (preg_match('/^(\S+)\s+as\s+(\S+)$/i', $column, $match) === 1) {
                $parsed[] = [['col', $match[1]], $match[2]];
            } else {
                $parsed[] = [['col', $column], null];
            }
        }
        return $parsed;
    }
    protected function newSubquery(): Builder { return new Builder(); }
    protected function value_($value): array
    {
        if ($value instanceof Expression) {
            return \TlaPhp\sql('expression', (string) $value->getValue());
        }
        if ($value instanceof \Closure) {
            $value($query = $this->newSubquery());
            return ['sub', $query->toStatement()];
        }
        if ($value instanceof self) {
            return ['sub', $value->toStatement()];
        }
        if ($value instanceof \Illuminate\Database\Eloquent\Model) {
            \TlaPhp\unsupported('A model is used where a value is needed');
        }
        return ['val', $value];
    }

    public function select($columns = ['*']): static { $this->selected = $this->columns(is_array($columns) ? $columns : func_get_args()); return $this; }
    public function addSelect($column): static { $this->selected = [...($this->selected ?? [[['*'], null]]), ...$this->columns(is_array($column) ? $column : func_get_args())]; return $this; }
    public function selectRaw($expression, array $bindings = []): static { $this->selected = [...($this->selected ?? []), ...\TlaPhp\sql('columns', $expression, $bindings)]; return $this; }
    public function distinct(): static { $this->isDistinct = true; return $this; }

    public function join($table, $first, $operator = null, $second = null, $type = 'inner'): static
    {
        if (is_array($table)) {
            // From joinSub().
            $source = $table;
        } elseif (preg_match('/^(\S+)\s+as\s+(\S+)$/i', $table, $match) === 1) {
            $source = [$match[1], $match[2]];
        } else {
            $source = [$table, $table];
        }
        if ($first instanceof \Closure) {
            $clause = new JoinClause();
            $first($clause);
            $on = $clause->getCondition();
        } else {
            $on = func_num_args() === 3 ? ['op', '=', ['col', $first], ['col', $operator]] : ['op', $operator, ['col', $first], ['col', $second]];
        }
        $this->joined[] = [$type, $source, $on];
        return $this;
    }
    public function leftJoin($table, $first, $operator = null, $second = null): static { return func_num_args() === 3 ? $this->join($table, $first, '=', $operator, 'left') : $this->join($table, $first, $operator, $second, 'left'); }
    public function rightJoin($table, $first, $operator = null, $second = null): static { return func_num_args() === 3 ? $this->join($table, $first, '=', $operator, 'right') : $this->join($table, $first, $operator, $second, 'right'); }
    public function joinSub($query, $as, $first, $operator = null, $second = null, $type = 'inner', $where = false): static
    {
        $where && \TlaPhp\unsupported('joinSub() with a value to compare with is not modelled');
        return func_num_args() === 4 ? $this->join([$this->subquery_($query), $as], $first, '=', $operator, $type) : $this->join([$this->subquery_($query), $as], $first, $operator, $second, $type);
    }
    public function leftJoinSub($query, $as, $first, $operator = null, $second = null): static { return func_num_args() === 4 ? $this->joinSub($query, $as, $first, '=', $operator, 'left') : $this->joinSub($query, $as, $first, $operator, $second, 'left'); }
    public function rightJoinSub($query, $as, $first, $operator = null, $second = null): static { return func_num_args() === 4 ? $this->joinSub($query, $as, $first, '=', $operator, 'right') : $this->joinSub($query, $as, $first, $operator, $second, 'right'); }
    public function crossJoin($table): static { $this->joined[] = ['cross', [$table, $table], null]; return $this; }

    // Conditions

    protected function add(array $test, string $boolean): static
    {
        $isNot = str_ends_with($boolean, ' not');
        $test = $isNot ? ['not', $test] : $test;
        $this->condition = $this->condition === null ? $test : [str_starts_with($boolean, 'or') ? 'or' : 'and', $this->condition, $test];
        return $this;
    }
    public function getCondition(): ?array { return $this->condition; }
    protected function nested(\Closure $callback): ?array
    {
        $query = $this->newNested();
        $callback($query);
        return $query->getCondition();
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and'): static
    {
        if ($column instanceof \Closure && $operator === null) {
            $test = $this->nested($column);
            return $test === null ? $this : $this->add($test, $boolean);
        }
        if (is_array($column)) {
            $test = null;
            foreach ($column as $key => $item) {
                $one = is_int($key) ? $this->test(...(count($item) === 2 ? [$item[0], '=', $item[1]] : $item)) : $this->test($key, '=', $item);
                $test = $test === null ? $one : ['and', $test, $one];
            }
            return $test === null ? $this : $this->add($test, $boolean);
        }
        if ($column instanceof Expression && func_num_args() === 1) {
            return $this->add($this->column($column), $boolean);
        }
        // Without an operator the second argument is the value.
        if (func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }
        return $this->add($this->test($column, $operator, $value), $boolean);
    }
    protected function test($column, $operator, $value): array
    {
        $operator = strtolower((string) $operator);
        $left = $this->column($column);
        if ($value === null) {
            return $operator === '=' ? ['null', $left] : (in_array($operator, ['!=', '<>'], true) ? ['not', ['null', $left]] : throw new \InvalidArgumentException('Illegal operator and value combination.'));
        }
        if (in_array($operator, ['like', 'not like'], true)) {
            $test = ['like', $left, $this->value_($value)];
            return $operator === 'like' ? $test : ['not', $test];
        }
        if (!in_array($operator, ['=', '!=', '<>', '<', '<=', '>', '>=', '<=>'], true)) {
            \TlaPhp\unsupported("The operator {$operator} of where() is not modelled");
        }
        return ['op', $operator === '!=' ? '<>' : $operator, $left, $this->value_($value)];
    }
    public function orWhere($column, $operator = null, $value = null): static
    {
        return match (func_num_args()) { 1 => $this->where($column, null, null, 'or'), 2 => $this->where($column, '=', $operator, 'or'), default => $this->where($column, $operator, $value, 'or') };
    }
    public function whereNot($column, $operator = null, $value = null, $boolean = 'and'): static
    {
        return match (func_num_args()) { 1 => $this->where($column, null, null, $boolean . ' not'), 2 => $this->where($column, '=', $operator, $boolean . ' not'), default => $this->where($column, $operator, $value, $boolean . ' not') };
    }
    public function whereColumn($first, $operator = null, $second = null, $boolean = 'and'): static
    {
        return $this->add(func_num_args() === 2 ? ['op', '=', ['col', $first], ['col', $operator]] : ['op', $operator, ['col', $first], ['col', $second]], $boolean);
    }
    public function whereIn($column, $values, $boolean = 'and', $not = false): static
    {
        if ($values instanceof \Closure || $values instanceof self) {
            $test = ['in', $this->column($column), $this->value_($values)[1]];
        } else {
            $values = $values instanceof \Illuminate\Contracts\Support\Arrayable ? $values->toArray() : $values;
            $test = ['in', $this->column($column), array_map(fn ($value) => $this->value_($value), array_values(is_array($values) ? $values : iterator_to_array($values, false)))];
        }
        return $this->add($not ? ['not', $test] : $test, $boolean);
    }
    public function whereNotIn($column, $values, $boolean = 'and'): static { return $this->whereIn($column, $values, $boolean, true); }
    public function orWhereIn($column, $values): static { return $this->whereIn($column, $values, 'or'); }
    public function orWhereNotIn($column, $values): static { return $this->whereIn($column, $values, 'or', true); }
    public function whereIntegerInRaw($column, $values): static { return $this->whereIn($column, $values); }
    public function whereNull($columns, $boolean = 'and', $not = false): static
    {
        foreach (is_array($columns) ? $columns : [$columns] as $column) {
            $test = ['null', $this->column($column)];
            $this->add($not ? ['not', $test] : $test, $boolean);
        }
        return $this;
    }
    public function whereNotNull($columns, $boolean = 'and'): static { return $this->whereNull($columns, $boolean, true); }
    public function orWhereNull($column): static { return $this->whereNull($column, 'or'); }
    public function orWhereNotNull($column): static { return $this->whereNull($column, 'or', true); }
    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false): static
    {
        [$from, $to] = array_values(is_array($values) ? $values : iterator_to_array($values));
        $test = ['and', ['op', '>=', $this->column($column), $this->value_($from)], ['op', '<=', $this->column($column), $this->value_($to)]];
        return $this->add($not ? ['not', $test] : $test, $boolean);
    }
    public function whereNotBetween($column, iterable $values, $boolean = 'and'): static { return $this->whereBetween($column, $values, $boolean, true); }
    public function whereRaw($sql, $bindings = [], $boolean = 'and'): static { return $this->add(\TlaPhp\sql('expression', $sql, is_array($bindings) ? $bindings : [$bindings]), $boolean); }
    public function orWhereRaw($sql, $bindings = []): static { return $this->whereRaw($sql, $bindings, 'or'); }
    public function whereDate($column, $operator, $value = null, $boolean = 'and'): static
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];
        return $this->add(['op', $operator, ['fn', 'date', [$this->column($column)], false], ['val', $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value]], $boolean);
    }
    public function whereExists($callback, $boolean = 'and', $not = false): static
    {
        $test = ['exists', $this->value_($callback)[1]];
        return $this->add($not ? ['not', $test] : $test, $boolean);
    }
    public function whereNotExists($callback, $boolean = 'and'): static { return $this->whereExists($callback, $boolean, true); }
    public function when($value = null, ?callable $callback = null, ?callable $default = null): mixed
    {
        $value = $value instanceof \Closure ? $value($this) : $value;
        if ($value) {
            return $callback($this, $value) ?? $this;
        }
        return $default === null ? $this : ($default($this, $value) ?? $this);
    }
    public function unless($value = null, ?callable $callback = null, ?callable $default = null): mixed
    {
        $value = $value instanceof \Closure ? $value($this) : $value;
        if (!$value) {
            return $callback($this, $value) ?? $this;
        }
        return $default === null ? $this : ($default($this, $value) ?? $this);
    }
    public function tap($callback) { $callback($this); return $this; }

    // Order, groups and bounds

    public function orderBy($column, $direction = 'asc'): static { $this->ordered[] = [$this->column($column), strtolower($direction)]; return $this; }
    public function orderByDesc($column): static { return $this->orderBy($column, 'desc'); }
    public function orderByRaw($sql, $bindings = []): static { $this->ordered = [...$this->ordered, ...\TlaPhp\sql('order', $sql, $bindings)]; return $this; }
    public function latest($column = null): static { return $this->orderBy($column ?? 'created_at', 'desc'); }
    public function oldest($column = null): static { return $this->orderBy($column ?? 'created_at', 'asc'); }
    public function reorder($column = null, $direction = 'asc'): static { $this->ordered = []; return $column === null ? $this : $this->orderBy($column, $direction); }
    public function inRandomOrder($seed = ''): static { \TlaPhp\unsupported('inRandomOrder() is not modelled: order by a column, or use Model::choose()'); }
    public function groupBy(...$groups): static { foreach ($groups as $group) { foreach (is_array($group) ? $group : [$group] as $column) { $this->grouped[] = $this->column($column); } } return $this; }
    public function having($column, $operator = null, $value = null): static { $test = func_num_args() === 2 ? $this->test($column, '=', $operator) : $this->test($column, $operator, $value); $this->having = $this->having === null ? $test : ['and', $this->having, $test]; return $this; }
    public function havingRaw($sql, array $bindings = []): static { $test = \TlaPhp\sql('expression', $sql, $bindings); $this->having = $this->having === null ? $test : ['and', $this->having, $test]; return $this; }
    public function limit($value): static { $this->limited = $value === null ? null : (int) $value; return $this; }
    public function take($value): static { return $this->limit($value); }
    public function offset($value): static { $this->skipped = (int) $value; return $this; }
    public function skip($value): static { return $this->offset($value); }
    public function forPage($page, $perPage = 15): static { return $this->offset(($page - 1) * $perPage)->limit($perPage); }

    protected function usualPerPage_(): int { return 15; }
    /** Two statements: a row may come or go between the count and the page. */
    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null)
    {
        $page = $page ?: \Illuminate\Pagination\Paginator::resolveCurrentPage($pageName);
        $total = ($total instanceof \Closure ? $total() : $total) ?? $this->getCountForPagination();
        $perPage = ($perPage instanceof \Closure ? $perPage($total) : $perPage) ?: $this->usualPerPage_();
        return new \Illuminate\Pagination\LengthAwarePaginator($total ? $this->forPage($page, $perPage)->get($columns) : new \Illuminate\Support\Collection(), $total, $perPage, $page);
    }
    public function simplePaginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null)
    {
        $page = $page ?: \Illuminate\Pagination\Paginator::resolveCurrentPage($pageName);
        $perPage = $perPage ?: $this->usualPerPage_();
        return new \Illuminate\Pagination\Paginator($this->offset(($page - 1) * $perPage)->limit($perPage + 1)->get($columns), $perPage, $page);
    }

    // Locks

    public function lock($value = true): static
    {
        $this->locked = match (true) {
            $value === true => 'update',
            $value === false => 'share',
            is_string($value) && preg_match('/^\s*for update skip locked\s*$/i', $value) === 1 => 'update skip',
            is_string($value) && preg_match('/^\s*for update nowait\s*$/i', $value) === 1 => 'update nowait',
            is_string($value) && preg_match('/^\s*for update\s*$/i', $value) === 1 => 'update',
            default => \TlaPhp\unsupported('This lock() is not modelled'),
        };
        return $this;
    }
    public function lockForUpdate(): static { return $this->lock(true); }
    public function sharedLock(): static { return $this->lock(false); }

    // Reading

    public function toStatement(?array $columns = null): array
    {
        return [
            'kind' => 'select', 'distinct' => $this->isDistinct, 'columns' => $columns ?? $this->selected ?? [[['*'], null]], 'from' => $this->source, 'joins' => $this->joined,
            'where' => $this->condition, 'group' => $this->grouped, 'having' => $this->having, 'order' => $this->ordered,
            'limit' => $this->limited === null ? null : ['val', $this->limited], 'offset' => $this->skipped === null ? null : ['val', $this->skipped], 'lock' => $this->locked,
        ];
    }
    protected function rows(?array $columns = null): array { return Connection::run('statement', $this->toStatement($columns)); }
    protected function wrap(array $rows): Collection { return new Collection(array_map(fn ($row) => (object) $row, $rows)); }
    protected function selection($columns): ?array { return $columns === ['*'] ? null : ($this->selected ?? $this->columns($columns)); }

    public function get($columns = ['*']) { return $this->wrap($this->rows($this->selection($columns))); }
    public function first($columns = ['*']) { return $this->limit(1)->get($columns)->first(); }
    public function firstOrFail($columns = ['*'], $message = null) { return $this->first($columns) ?? throw new \Illuminate\Database\RecordNotFoundException($message ?? 'No record found for the given query.'); }
    public function find($id, $columns = ['*']) { return $this->where($this->keyName(), '=', $id)->first($columns); }
    public function sole($columns = ['*'])
    {
        $found = $this->limit(2)->get($columns);
        if ($found->count() !== 1) {
            throw $found->count() === 0 ? new \Illuminate\Database\RecordsNotFoundException() : new \Illuminate\Database\MultipleRecordsFoundException($found->count());
        }
        return $found->first();
    }
    public function value($column) { $row = $this->limit(1)->rows($this->columns($column))[0] ?? null; return $row === null ? null : reset($row); }
    public function pluck($column, $key = null)
    {
        $items = [];
        foreach ($this->rows($this->columns($key === null ? [$column] : [$column, $key])) as $row) {
            $values = array_values($row);
            if ($key === null) {
                $items[] = $values[0];
            } else {
                $items[$values[1] ?? $values[0]] = $values[0];
            }
        }
        return new Collection($items);
    }
    public function implode($column, $glue = '') { return $this->pluck($column)->implode($glue); }
    protected function aggregate(string $function, $column): mixed
    {
        $columns = [[['fn', $function, [$column === '*' ? ['*'] : $this->column($column)], $this->isDistinct && $column !== '*'], 'aggregate']];
        if ($this->having !== null) {
            // Only then Laravel counts what the query gives. With groups alone, it is the answer for the first group.
            return $this->aggregateOf_($columns);
        }
        $query = clone $this;
        $query->ordered = $this->grouped === [] ? [] : $this->ordered;
        $query->isDistinct = false;
        return $query->rows($columns)[0]['aggregate'] ?? null;
    }
    /** An aggregate over the rows of this query. */
    private function aggregateOf_(array $columns, ?array $statement = null): mixed { return Connection::run('statement', \TlaPhp\Php\Db::select($statement ?? $this->toStatement(), 'temp_table', ['columns' => $columns]))[0]['aggregate']; }
    public function count($columns = '*') { return (int) $this->aggregate('count', is_array($columns) ? $columns[0] : $columns); }
    /** What paginate() counts: all rows, whatever the limit, and with groups one for each. */
    public function getCountForPagination($columns = ['*'])
    {
        $query = clone $this;
        [$query->ordered, $query->limited, $query->skipped] = [[], null, null];
        if ($this->grouped === [] && $this->having === null) {
            return $query->count($columns);
        }
        $statement = $query->toStatement();
        $statement['columns'] = $this->selected === null && $this->joined !== [] ? [[['*', $this->source[1]], null]] : $statement['columns'];
        return (int) $this->aggregateOf_([[['fn', 'count', [['*']], false], 'aggregate']], $statement);
    }
    public function sum($column) { return \TlaPhp\Php\Db::explainSum($this->aggregate('sum', $column) ?: 0); }
    public function min($column) { return $this->aggregate('min', $column); }
    public function max($column) { return $this->aggregate('max', $column); }
    public function avg($column) { return $this->aggregate('avg', $column); }
    public function average($column) { return $this->avg($column); }
    public function exists() { return $this->rows([[['val', 1], 'exists']]) !== []; }
    public function doesntExist() { return !$this->exists(); }
    protected function needOrder_(): void { if ($this->ordered === []) { throw new \RuntimeException('You must specify an orderBy clause when using this function.'); } }
    public function chunk($count, callable $callback)
    {
        $this->needOrder_();
        for ($page = 1; ; $page++) {
            $results = (clone $this)->forPage($page, $count)->get();
            if ($results->isEmpty()) {
                return true;
            }
            if ($callback($results, $page) === false) {
                return false;
            }
            if ($results->count() < $count) {
                return true;
            }
        }
    }
    public function chunkById($count, callable $callback, $column = null, $alias = null)
    {
        $column ??= $this->keyName();
        for ($last = null, $page = 1; ; $page++) {
            $query = clone $this;
            if ($last !== null) {
                $query->where($column, '>', $last);
            }
            $results = $query->reorder($column)->limit($count)->get();
            if ($results->isEmpty()) {
                return true;
            }
            if ($callback($results, $page) === false) {
                return false;
            }
            if ($results->count() < $count) {
                return true;
            }
            $last = data_get($results->last(), $alias ?? substr($column, (strrpos($column, '.') ?: -1) + 1));
            if ($last === null) {
                throw new \RuntimeException("The chunkById operation was aborted because the [{$column}] column is not present in the query result.");
            }
        }
    }
    public function each(callable $callback, $count = 1000) { return $this->chunk($count, function ($results) use ($callback) { foreach ($results as $key => $value) { if ($callback($value, $key) === false) { return false; } } }); }
    public function eachById(callable $callback, $count = 1000) { return $this->chunkById($count, function ($results) use ($callback) { foreach ($results as $key => $value) { if ($callback($value, $key) === false) { return false; } } }); }
    public function cursor() { return new \Illuminate\Support\LazyCollection($this->get()->all()); }
    public function lazy($chunkSize = 1000) { $items = []; $this->chunk($chunkSize, function ($results) use (&$items) { foreach ($results as $item) { $items[] = $item; } }); return new \Illuminate\Support\LazyCollection($items); }
    public function lazyById($chunkSize = 1000) { $items = []; $this->chunkById($chunkSize, function ($results) use (&$items) { foreach ($results as $item) { $items[] = $item; } }); return new \Illuminate\Support\LazyCollection($items); }

    // Writing

    protected function change(array $statement): mixed
    {
        if ($this->joined !== [] || $this->grouped !== []) {
            \TlaPhp\unsupported('An update or delete with joins is not modelled');
        }
        return Connection::run('statement', $statement + ['table' => $this->source[0], 'alias' => $this->source[1], 'where' => $this->condition, 'order' => $this->ordered, 'limit' => $this->limited === null ? null : ['val', $this->limited]]);
    }
    protected function insertRows(array $rows, ?string $conflict = null, array $set = []): array
    {
        return Connection::run('statement', ['kind' => 'insert', 'table' => $this->source[0], 'rows' => array_map(fn ($row) => array_map(fn ($value) => $this->value_($value), $row), $rows), 'conflict' => $conflict, 'set' => $set]);
    }
    public function insert(array $values) { if ($values === []) { return true; } $this->insertRows(is_array(reset($values)) ? array_values($values) : [$values]); return true; }
    public function insertGetId(array $values, $sequence = null) { return $this->insertRows([$values])['ids'][0]; }
    public function insertOrIgnore(array $values) { return $values === [] ? 0 : $this->insertRows(is_array(reset($values)) ? array_values($values) : [$values], 'ignore')['count']; }
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($values === []) {
            return 0;
        }
        $values = is_array(reset($values)) ? array_values($values) : [$values];
        $set = [];
        foreach ($update ?? array_keys($values[0]) as $key => $column) {
            $set[is_int($key) ? $column : $key] = is_int($key) ? ['col', "excluded.{$column}"] : $this->value_($column);
        }
        return $this->insertRows($values, 'update', $set)['count'];
    }
    public function update(array $values) { return $this->change(['kind' => 'update', 'set' => array_map(fn ($value) => $this->value_($value), $values)]); }
    public function updateOrInsert(array $attributes, $values = [])
    {
        if (!(clone $this)->where($attributes)->exists()) {
            return $this->insert([...$attributes, ...$values]);
        }
        return $values === [] ? true : (bool) $this->where($attributes)->limit(1)->update($values);
    }
    protected function shift(string $operator, $column, $amount, array $extra): int
    {
        if (!is_numeric($amount)) {
            throw new \InvalidArgumentException('Non-numeric value passed to increment method.');
        }
        $name = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
        return $this->change(['kind' => 'update', 'set' => [$name => ['op', $operator, ['col', $name], ['val', $amount]]] + array_map(fn ($value) => $this->value_($value), $extra)]);
    }
    public function increment($column, $amount = 1, array $extra = []) { return $this->shift('+', $column, $amount, $extra); }
    public function decrement($column, $amount = 1, array $extra = []) { return $this->shift('-', $column, $amount, $extra); }
    public function delete($id = null)
    {
        if ($id !== null) {
            $this->where($this->keyName(), '=', $id);
        }
        return $this->change(['kind' => 'delete']);
    }
}

class JoinClause extends Builder
{
    public function on($first, $operator = null, $second = null, $boolean = 'and'): static { return func_num_args() === 2 ? $this->whereColumn($first, '=', $operator, $boolean) : $this->whereColumn($first, $operator, $second, $boolean); }
}
}

namespace Illuminate\Database\Eloquent {

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

class ModelNotFoundException extends \Illuminate\Database\RecordsNotFoundException
{
    protected $model = '';
    protected $ids = [];
    public function setModel($model, $ids = [])
    {
        $this->model = $model;
        $this->ids = is_array($ids) ? $ids : [$ids];
        $this->message = "No query results for model [{$model}]" . ($this->ids === [] ? '.' : ' ' . implode(', ', $this->ids));
        return $this;
    }
    public function getModel() { return $this->model; }
    public function getIds() { return $this->ids; }
}
class MassAssignmentException extends \RuntimeException {}
class MissingAttributeException extends \OutOfBoundsException
{
    public function __construct($model, $key) { parent::__construct("The attribute [{$key}] either does not exist or was not retrieved for model [" . $model::class . '].'); }
}
class JsonEncodingException extends \RuntimeException {}

/**
 * @mixin \Illuminate\Database\Query\Builder
 */
class Builder extends \Illuminate\Database\Query\Builder implements \Illuminate\Contracts\Database\Eloquent\Builder
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['keyName', 'newNested', 'newSubquery', 'scoped', 'toStatement', 'change', 'wrap', 'relationQuery', 'withUpdatedAt'];
    protected ?Model $model = null;
    protected array $eager = [];
    protected array $counted = [];
    /** @var array<string, string> casts that the models of the answer get, by name: withExists() answers a boolean */
    protected array $added = [];
    /** @var array<string, array|\Closure> conditions added to every query, by name */
    protected array $scopes = [];

    public function setModel(Model $model): static { $this->model = $model; return $this->from($model->getTable()); }
    public function getModel(): Model { return $this->model; }
    protected function keyName(): string { return $this->model->getQualifiedKeyName(); }
    protected function newNested(): Builder { $query = new self(); $query->setModel($this->model); return $query; }
    protected function newSubquery(): \Illuminate\Database\Query\Builder { return new \Illuminate\Database\Query\Builder(); }
    public function getQuery() { return $this; }
    public function toBase() { return $this; }
    public function qualifyColumn($column) { return str_contains($column, '.') ? $column : $this->model->getTable() . '.' . $column; }

    public function withGlobalScope(string $name, $scope): static { $this->scopes[$name] = $scope; return $this; }
    public function withoutGlobalScope($scope): static { unset($this->scopes[is_string($scope) ? $scope : $scope::class]); return $this; }
    public function withoutGlobalScopes(?array $scopes = null): static { foreach ($scopes ?? array_keys($this->scopes) as $scope) { unset($this->scopes[$scope]); } return $this; }
    /** The query with the global scopes in its condition. */
    protected function scoped(): static
    {
        if ($this->scopes === []) {
            return $this;
        }
        $query = clone $this;
        $query->scopes = [];
        foreach ($this->scopes as $scope) {
            $added = $query->newNested();
            if ($scope instanceof Scope) {
                $scope->apply($added, $this->model);
            } else {
                $scope($added);
            }
            if ($added->ordered !== []) {
                $query->ordered = [...$query->ordered, ...$added->ordered];
            }
            if ($added->condition !== null) {
                $query->condition = $query->condition === null ? $added->condition : ['and', $query->condition, $added->condition];
            }
        }
        return $query;
    }
    public function toStatement(?array $columns = null): array { $query = $this->scoped(); return $query === $this ? parent::toStatement($columns) : $query->toStatement($columns); }
    protected function change(array $statement): mixed { $query = $this->scoped(); return $query === $this ? parent::change($statement) : $query->change($statement); }

    public function latest($column = null): static { return parent::latest($column ?? $this->model->getCreatedAtColumn()); }
    public function oldest($column = null): static { return parent::oldest($column ?? $this->model->getCreatedAtColumn()); }

    // Reading

    protected function wrap(array $rows): \Illuminate\Support\Collection
    {
        $models = array_map(fn ($row) => $this->model->newFromBuilder($row), $rows);
        if ($this->added !== []) {
            foreach ($models as $model) {
                $model->mergeCasts($this->added);
            }
        }
        Model::markTogether_($models);
        foreach ($models === [] ? [] : $this->eager as $name => $constraint) {
            Relation::eagerLoad($models, $name, $constraint);
        }
        return $this->model->newCollection($models);
    }
    public function get($columns = ['*'])
    {
        if ($this->counted !== []) {
            $this->selected ??= [[['*', $this->source[1]], null]];
            foreach ($this->counted as $alias => $expression) {
                $this->selected[] = [$expression, $alias];
            }
            $this->counted = [];
        }
        return parent::get($columns);
    }
    public function find($id, $columns = ['*'])
    {
        if (is_array($id) || $id instanceof \Illuminate\Contracts\Support\Arrayable) {
            return $this->findMany($id, $columns);
        }
        return $this->whereKey($id)->first($columns);
    }
    public function findMany($ids, $columns = ['*']) { return $this->whereKey($ids)->get($columns); }
    public function whereKey($id): static
    {
        $id = $id instanceof Model ? $id->getKey() : $id;
        return is_array($id) || $id instanceof \Illuminate\Contracts\Support\Arrayable ? $this->whereIn($this->keyName(), $id) : $this->where($this->keyName(), '=', $id);
    }
    public function whereKeyNot($id): static { $id = $id instanceof Model ? $id->getKey() : $id; return is_array($id) ? $this->whereNotIn($this->keyName(), $id) : $this->where($this->keyName(), '!=', $id); }
    protected function needOrder_(): void { if ($this->ordered === []) { $this->orderBy($this->model->getQualifiedKeyName()); } }
    public function findOrFail($id, $columns = ['*'])
    {
        $found = $this->find($id, $columns);
        $id = $id instanceof \Illuminate\Contracts\Support\Arrayable ? $id->toArray() : $id;
        if (is_array($id) ? $found->count() !== count(array_unique($id)) : $found === null) {
            throw (new ModelNotFoundException())->setModel($this->model::class, is_array($id) ? array_diff($id, $found->modelKeys()) : $id);
        }
        return $found;
    }
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($values === []) {
            return 0;
        }
        $values = is_array(reset($values)) ? array_values($values) : [$values];
        $update ??= array_keys($values[0]);
        if ($this->model->usesTimestamps()) {
            $time = $this->model->freshTimestampString();
            foreach ([$this->model->getCreatedAtColumn(), $this->model->getUpdatedAtColumn()] as $column) {
                $values = $column === null ? $values : array_map(fn ($row) => $row + [$column => $time], $values);
            }
            $updated = $this->model->getUpdatedAtColumn();
            if ($updated !== null && !array_key_exists($updated, $update) && !in_array($updated, $update, true)) {
                $update[] = $updated;
            }
        }
        return parent::upsert($values, $uniqueBy, $update);
    }
    public function findOr($id, $columns = ['*'], ?\Closure $callback = null) { [$columns, $callback] = $columns instanceof \Closure ? [['*'], $columns] : [$columns, $callback]; return $this->find($id, $columns) ?? $callback(); }
    public function findOrNew($id, $columns = ['*']) { return $this->find($id, $columns) ?? $this->newModelInstance(); }
    public function firstOrFail($columns = ['*'], $message = null) { return $this->first($columns) ?? throw (new ModelNotFoundException())->setModel($this->model::class); }
    public function sole($columns = ['*'])
    {
        $found = $this->limit(2)->get($columns);
        return match ($found->count()) { 1 => $found->first(), 0 => throw (new ModelNotFoundException())->setModel($this->model::class), default => throw new \Illuminate\Database\MultipleRecordsFoundException($found->count()) };
    }
    public function pluck($column, $key = null)
    {
        $values = parent::pluck($column, $key);
        $name = is_string($column) ? (str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column) : '';
        return $this->model->hasCast($name) || $this->model->hasAccessor_($name) ? $values->map(fn ($value) => $this->model->newFromBuilder([$name => $value])->{$name}) : $values;
    }
    public function value($column) { $values = $this->limit(1)->pluck($column); return $values->first(); }
    protected function usualPerPage_(): int { return $this->model->getPerPage(); }

    // Relations

    public function with($relations, $callback = null): static
    {
        $relations = $callback instanceof \Closure ? [$relations => $callback] : (is_array($relations) ? $relations : func_get_args());
        foreach ($relations as $name => $constraint) {
            [$name, $constraint] = is_int($name) ? [$constraint, null] : [$name, $constraint];
            $this->eager[$name] = $constraint;
        }
        return $this;
    }
    public function without($relations): static { foreach (is_array($relations) ? $relations : func_get_args() as $name) { unset($this->eager[$name]); } return $this; }
    protected function relationQuery(string $name, ?\Closure $callback): Builder
    {
        [$first, $rest] = explode('.', $name, 2) + [1 => null];
        $relation = $this->model->newInstance()->{$first}();
        $query = $relation->forExistence($this->source[1]);
        if ($rest !== null) {
            $query->whereHas($rest, $callback);
        } elseif ($callback !== null) {
            $added = $query->newNested();
            $callback($added);
            if ($added->condition !== null) {
                $query->add($added->condition, 'and');
            }
        }
        return $query;
    }
    public function has($relation, $operator = '>=', $count = 1, $boolean = 'and', ?\Closure $callback = null): static
    {
        $statement = $this->relationQuery($relation, $callback)->toStatement([[['val', 1], 'one']]);
        if ($operator === '>=' && $count === 1) {
            return $this->add(['exists', $statement], $boolean);
        }
        if ($operator === '<' && $count === 1) {
            return $this->add(['not', ['exists', $statement]], $boolean);
        }
        $statement['columns'] = [[['fn', 'count', [['*']], false], 'count']];
        return $this->add(['op', $operator, ['sub', $statement], ['val', $count]], $boolean);
    }
    public function whereHas($relation, ?\Closure $callback = null, $operator = '>=', $count = 1): static { return $this->has($relation, $operator, $count, 'and', $callback); }
    public function orWhereHas($relation, ?\Closure $callback = null): static { return $this->has($relation, '>=', 1, 'or', $callback); }
    public function doesntHave($relation, $boolean = 'and', ?\Closure $callback = null): static { return $this->has($relation, '<', 1, $boolean, $callback); }
    public function whereDoesntHave($relation, ?\Closure $callback = null): static { return $this->doesntHave($relation, 'and', $callback); }
    public function orHas($relation, $operator = '>=', $count = 1): static { return $this->has($relation, $operator, $count, 'or'); }
    public function orDoesntHave($relation): static { return $this->doesntHave($relation, 'or'); }
    public function orWhereDoesntHave($relation, ?\Closure $callback = null): static { return $this->doesntHave($relation, 'or', $callback); }
    public function whereDoesntHaveRelation($relation, $column, $operator = null, $value = null): static
    {
        $count = func_num_args();
        return $this->whereDoesntHave($relation, fn ($query) => $count === 3 ? $query->where($column, '=', $operator) : $query->where($column, $operator, $value));
    }
    public function orWhereRelation($relation, $column, $operator = null, $value = null): static
    {
        $count = func_num_args();
        return $this->orWhereHas($relation, fn ($query) => $count === 3 ? $query->where($column, '=', $operator) : $query->where($column, $operator, $value));
    }
    public function whereRelation($relation, $column, $operator = null, $value = null): static
    {
        $count = func_num_args();
        return $this->whereHas($relation, fn ($query) => $count === 3 ? $query->where($column, '=', $operator) : $query->where($column, $operator, $value));
    }
    public function whereBelongsTo($related, $relation = null): static
    {
        $relation = $this->model->newInstance()->{$relation ?? Str::camel(class_basename($related))}();
        return $this->where($relation->getForeignKeyName(), '=', $related->getAttribute($relation->getOwnerKeyName()));
    }
    protected function withAggregate_(array|string $relations, string $function, $column): static
    {
        foreach (is_array($relations) ? $relations : [$relations] as $name => $constraint) {
            [$name, $constraint] = is_int($name) ? [$constraint, null] : [$name, $constraint];
            [$name, $alias] = preg_match('/^(\S+)\s+as\s+(\S+)$/i', $name, $match) === 1 ? [$match[1], $match[2]] : [$name, Str::snake($name) . "_{$function}" . ($column === '*' ? '' : "_{$column}")];
            if ($function === 'exists') {
                $this->counted[$alias] = ['exists', $this->relationQuery($name, $constraint)->toStatement([[['val', 1], 'one']])];
                $this->added[$alias] = 'bool';
                continue;
            }
            $statement = $this->relationQuery($name, $constraint)->toStatement([[['fn', $function, [$column === '*' ? ['*'] : ['col', $column]], false], 'aggregate']]);
            $this->counted[$alias] = ['sub', $statement];
        }
        return $this;
    }
    public function withCount($relations): static { return $this->withAggregate_(is_array($relations) ? $relations : func_get_args(), 'count', '*'); }
    public function withSum($relation, $column): static { return $this->withAggregate_($relation, 'sum', $column); }
    public function withMax($relation, $column): static { return $this->withAggregate_($relation, 'max', $column); }
    public function withMin($relation, $column): static { return $this->withAggregate_($relation, 'min', $column); }
    public function withAvg($relation, $column): static { return $this->withAggregate_($relation, 'avg', $column); }
    public function withExists($relation): static { return $this->withAggregate_($relation, 'exists', '*'); }

    // Writing

    public function newModelInstance($attributes = []): Model { return $this->model->newInstance($attributes); }
    public function make(array $attributes = []) { return $this->newModelInstance($attributes); }
    public function create(array $attributes = []) { $model = $this->newModelInstance($attributes); $model->save(); return $model; }
    public function createQuietly(array $attributes = []) { $model = $this->newModelInstance($attributes); $model->saveQuietly(); return $model; }
    public function forceCreate(array $attributes) { $model = $this->newModelInstance(); $model->forceFill($attributes)->save(); return $model; }
    public function firstWhere($column, $operator = null, $value = null, $boolean = 'and') { return $this->where(...func_get_args())->first(); }
    public function firstOr($columns = ['*'], ?\Closure $callback = null) { [$columns, $callback] = $columns instanceof \Closure ? [['*'], $columns] : [$columns, $callback]; return $this->first($columns) ?? $callback(); }
    public function firstOrNew(array $attributes = [], $values = []) { return (clone $this)->where($attributes)->first() ?? $this->newModelInstance([...$attributes, ...value($values)]); }
    public function firstOrCreate(array $attributes = [], $values = []) { return (clone $this)->where($attributes)->first() ?? $this->createOrFirst($attributes, $values); }
    public function createOrFirst(array $attributes = [], $values = [])
    {
        $values = $values instanceof \Closure ? $values() : $values;
        $create = fn () => $this->create([...$attributes, ...$values]);
        try {
            $connection = new Connection();
            return $connection->transactionLevel() > 0 ? $connection->transaction($create) : $create();
        } catch (\Illuminate\Database\UniqueConstraintViolationException $error) {
            return (clone $this)->where($attributes)->first() ?? throw $error;
        }
    }
    public function updateOrCreate(array $attributes, $values = [])
    {
        $model = $this->firstOrCreate($attributes, $values);
        if (!$model->wasRecentlyCreated) {
            $model->fill($values instanceof \Closure ? $values() : $values)->save();
        }
        return $model;
    }
    public function incrementOrCreate(array $attributes, string $column = 'count', $default = 1, $step = 1, array $extra = [])
    {
        $model = $this->firstOrCreate($attributes, [...$extra, $column => $default]);
        if (!$model->wasRecentlyCreated) {
            $model->increment($column, $step, $extra);
        }
        return $model;
    }
    protected function withUpdatedAt(array $values): array
    {
        $column = $this->model->getUpdatedAtColumn();
        return !$this->model->usesTimestamps() || $column === null || array_key_exists($column, $values) ? $values : [...$values, $column => $this->model->freshTimestampString()];
    }
    public function update(array $values) { return parent::update($this->withUpdatedAt(array_map(fn ($value) => $value instanceof \BackedEnum ? $value->value : $value, $values))); }
    public function increment($column, $amount = 1, array $extra = []) { return $this->shift('+', $column, $amount, $this->withUpdatedAt($extra)); }
    public function decrement($column, $amount = 1, array $extra = []) { return $this->shift('-', $column, $amount, $this->withUpdatedAt($extra)); }
    public function touch($column = null) { return parent::update([$column ?? $this->model->getUpdatedAtColumn() => $this->model->freshTimestampString()]); }
    public function delete($id = null) { return $this->model->softDeletes_() ? $this->update([$this->model->getDeletedAtColumn() => $this->model->freshTimestampString()]) : parent::delete($id); }
    public function forceDelete() { return parent::delete(); }

    // Soft deletes

    public function withTrashed($withTrashed = true): static { return $withTrashed ? $this->withoutGlobalScope('soft deletes') : $this->withoutTrashed(); }
    public function withoutTrashed(): static { return $this->withoutGlobalScope('soft deletes')->whereNull($this->model->getDeletedAtColumn()); }
    public function onlyTrashed(): static { return $this->withoutGlobalScope('soft deletes')->whereNotNull($this->model->getDeletedAtColumn()); }
    public function restore() { return $this->withTrashed()->update([$this->model->getDeletedAtColumn() => null]); }

    public function __call(string $name, array $arguments): mixed
    {
        $scope = 'scope' . ucfirst($name);
        $class = $this->model::class;
        if (method_exists($class, $scope)) {
            $scoped = \TlaPhp\call($this->model, $scope, [$this, ...$arguments]);
            return $scoped ?? $this;
        }
        if (method_exists($class, $name) && in_array('Illuminate\\Database\\Eloquent\\Attributes\\Scope', array_column(\TlaPhp\attributes($class, $name), 0), true)) {
            return \TlaPhp\call($this->model, $name, [$this, ...$arguments]) ?? $this;
        }
        if (preg_match('/^where((?!Json|FullText|Vector|Like|NotLike|Any|All|None|Raw|Row|Has|Doesnt|Morph|Relation|Attached|Past|Future|Now|Today|Before|After)[A-Z]\w*)$/', $name, $match) === 1 && !str_contains($match[1], 'And') && !str_contains($match[1], 'Or')) {
            return $this->where(Str::snake($match[1]), ...(count($arguments) === 1 ? ['=', $arguments[0]] : $arguments));
        }
        \TlaPhp\unsupported("{$class}::{$name}(), or {$name}() of its queries, is not modelled");
    }
}

interface Scope { public function apply(Builder $builder, Model $model); }

abstract class Model implements \ArrayAccess, \JsonSerializable, \Illuminate\Contracts\Support\Arrayable, \Illuminate\Contracts\Support\Jsonable
{
    const CREATED_AT = 'created_at';
    const UPDATED_AT = 'updated_at';
    /** What a subclass may declare that this model of Eloquent would not notice. */
    const NOT_MODELLED = ['$dateFormat', '$observables', '$withCount', 'newEloquentBuilder', 'newBaseQueryBuilder', 'performInsert', 'performUpdate', 'getAttribute', 'setAttribute', 'getConnection', 'newQuery', 'newModelQuery', 'finishSave', 'usesTimestamps'];

    protected $connection = null;
    protected $table = null;
    protected $primaryKey = 'id';
    protected $keyType = 'int';
    public $incrementing = true;
    public $timestamps = true;
    protected $fillable = [];
    protected $guarded = ['*'];
    protected $casts = [];
    protected $hidden = [];
    protected $visible = [];
    protected $appends = [];
    protected $with = [];
    protected $touches = [];
    protected $perPage = 15;
    protected $dispatchesEvents = [];
    protected $attributes = [];
    protected $original = [];
    protected $changes = [];
    protected $relations = [];
    /** What a class cast gave for a key: it is the same object each time, and what is changed inside of it is a change of the model. */
    private array $classCastCache = [];
    public $exists = false;
    public $wasRecentlyCreated = false;

    /** @var array<string, array<string, list<\Closure>>> what models of a class listen to, by class and event */
    private static array $listeners = [];
    private static array $booted = [];
    private static array $globalScopes = [];
    private static int $quiet = 0;
    private static bool $isUnguarded = false;

    public function __construct(array $attributes = [])
    {
        self::bootOnce();
        $this->fill($attributes);
    }

    // Booting

    private static function bootOnce(): void
    {
        if (isset(self::$booted[static::class])) {
            return;
        }
        self::$booted[static::class] = true;
        static::booting();
        static::boot();
        foreach (\TlaPhp\traits(static::class) as $trait) {
            $method = 'boot' . class_basename($trait);
            if (method_exists(static::class, $method)) {
                static::{$method}();
            }
            if (method_exists(static::class, 'initialize' . class_basename($trait))) {
                \TlaPhp\unsupported("initialize" . class_basename($trait) . '() is not modelled');
            }
        }
        foreach (\TlaPhp\attributes(static::class) as [$name, $arguments]) {
            if ($name === 'Illuminate\\Database\\Eloquent\\Attributes\\ObservedBy') {
                static::observe($arguments[0]);
            } elseif ($name === 'Illuminate\\Database\\Eloquent\\Attributes\\ScopedBy') {
                foreach ((array) $arguments[0] as $scope) {
                    static::addGlobalScope(new $scope());
                }
            } elseif (str_starts_with($name, 'Illuminate\\') && !in_array($name, ['Illuminate\\Database\\Eloquent\\Attributes\\UseFactory', 'Illuminate\\Database\\Eloquent\\Attributes\\UsePolicy'], true)) {
                \TlaPhp\unsupported("The attribute {$name} is not modelled");
            }
        }
        static::booted();
    }
    protected static function booting() {}
    protected static function boot() {}
    protected static function booted() {}
    public static function addGlobalScope($scope, $implementation = null)
    {
        self::$globalScopes[static::class][is_string($scope) ? $scope : ($scope instanceof \Closure ? 'closure ' . count(self::$globalScopes[static::class] ?? []) : $scope::class)] = $implementation ?? $scope;
    }

    // Events

    private static function listen(string $event, $callback): void { self::$listeners[static::class][$event][] = $callback; }
    public static function creating($callback) { self::listen('creating', $callback); }
    public static function created($callback) { self::listen('created', $callback); }
    public static function updating($callback) { self::listen('updating', $callback); }
    public static function updated($callback) { self::listen('updated', $callback); }
    public static function saving($callback) { self::listen('saving', $callback); }
    public static function saved($callback) { self::listen('saved', $callback); }
    public static function deleting($callback) { self::listen('deleting', $callback); }
    public static function deleted($callback) { self::listen('deleted', $callback); }
    public static function restoring($callback) { self::listen('restoring', $callback); }
    public static function restored($callback) { self::listen('restored', $callback); }
    public static function retrieved($callback) { self::listen('retrieved', $callback); }
    public static function forceDeleting($callback) { self::listen('forceDeleting', $callback); }
    public static function forceDeleted($callback) { self::listen('forceDeleted', $callback); }
    public static function softDeleted($callback) { self::listen('trashed', $callback); }
    public static function replicating($callback) { self::listen('replicating', $callback); }
    public static function observe($classes)
    {
        self::bootOnce();
        foreach (is_array($classes) ? $classes : [$classes] as $class) {
            $class = is_object($class) ? $class::class : $class;
            foreach (['retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved', 'restoring', 'restored', 'replicating', 'trashed', 'deleting', 'deleted', 'forceDeleting', 'forceDeleted'] as $event) {
                if (method_exists($class, $event)) {
                    self::listen($event, "{$class}@{$event}");
                }
            }
        }
    }
    /** `$touches`: the owners get a new updated_at when this is saved or deleted. */
    protected function touchOwners_(): void
    {
        foreach ($this->touches as $relation) {
            $this->{$relation}()->touch();
            foreach ($this->{$relation} instanceof self ? [$this->{$relation}] : ($this->{$relation} ?? []) as $owner) {
                if ($this->{$relation} instanceof self) {
                    $owner->fire_('saved');
                }
                $owner->touchOwners_();
            }
        }
    }
    /** The first answer of a listener ends an event that comes before the change; after the change only `false` does. */
    protected function fire_(string $event): bool
    {
        if (self::$quiet > 0) {
            return true;
        }
        $halt = in_array($event, ['creating', 'updating', 'saving', 'deleting', 'restoring', 'forceDeleting', 'replicating'], true);
        if (isset($this->dispatchesEvents[$event])) {
            $answer = app(\Illuminate\Events\Dispatcher::class)->dispatch(new ($this->dispatchesEvents[$event])($this), [], $halt);
            if ($answer === false) {
                return false;
            }
            if (is_array($answer) ? array_filter($answer, fn ($one) => $one !== null) !== [] : (bool) $answer) {
                // An event of its own that was answered takes the place of the others.
                return true;
            }
        }
        $events = null;
        foreach (self::$listeners[static::class][$event] ?? [] as $listener) {
            $answer = $listener instanceof \Closure ? $listener($this) : ($events ??= app(\Illuminate\Events\Dispatcher::class))->tell_($listener, [$this]);
            if ($halt && $answer !== null) {
                return $answer !== false;
            }
            if ($answer === false) {
                return true;
            }
        }
        $name = "eloquent.{$event}: " . static::class;
        $events ??= app(\Illuminate\Events\Dispatcher::class);
        return !$events->hasListeners($name) || $events->dispatch($name, [$this], $halt) !== false || !$halt;
    }
    public static function withoutEvents(callable $callback)
    {
        self::$quiet++;
        try {
            return $callback();
        } finally {
            self::$quiet--;
        }
    }
    public static function unguarded(callable $callback)
    {
        $before = self::$isUnguarded;
        self::$isUnguarded = true;
        try {
            return $callback();
        } finally {
            self::$isUnguarded = $before;
        }
    }
    public static function unguard($state = true) { self::$isUnguarded = $state; }
    /** @var array<string, bool> what Model::shouldBeStrict() and the methods it calls forbid */
    private static array $forbidden = ['lazy' => false, 'discarding' => false, 'missing' => false];
    private static array $violations = [];
    /** Whether this one came with others, so that reading a relation of each is a query of each. */
    private bool $isOneOfMany = false;
    public static function preventLazyLoading($value = true) { self::$forbidden['lazy'] = $value; }
    public static function preventSilentlyDiscardingAttributes($value = true) { self::$forbidden['discarding'] = $value; }
    public static function preventAccessingMissingAttributes($value = true) { self::$forbidden['missing'] = $value; }
    public static function shouldBeStrict($shouldBeStrict = true) { self::$forbidden = ['lazy' => $shouldBeStrict, 'discarding' => $shouldBeStrict, 'missing' => $shouldBeStrict]; }
    public static function preventsLazyLoading() { return self::$forbidden['lazy']; }
    public static function preventsSilentlyDiscardingAttributes() { return self::$forbidden['discarding']; }
    public static function preventsAccessingMissingAttributes() { return self::$forbidden['missing']; }
    public static function handleLazyLoadingViolationUsing($callback) { self::$violations['lazy'] = $callback; }
    public static function handleDiscardedAttributeViolationUsing($callback) { self::$violations['discarding'] = $callback; }
    public static function handleMissingAttributeViolationUsing($callback) { self::$violations['missing'] = $callback; }
    public static function automaticallyEagerLoadRelationships($value = true) { if ($value) { \TlaPhp\note('Relations that load themselves for every model of a collection are read here one by one.'); } }
    private function violate(string $what, $of, \Throwable $error): mixed
    {
        if (isset(self::$violations[$what])) {
            return self::$violations[$what]($this, $of, $error);
        }
        throw $error;
    }
    private function miss(string $key): mixed { return $this->exists && !$this->wasRecentlyCreated && self::$forbidden['missing'] ? $this->violate('missing', $key, new MissingAttributeException($this, $key)) : null; }
    /** @internal */
    public static function markTogether_(array $models): void { if (self::$forbidden['lazy'] && count($models) > 1) { foreach ($models as $model) { $model->isOneOfMany = true; } } }

    // Names

    public function getTable() { return $this->table ?? Str::snake(Str::pluralStudly(class_basename($this))); }
    public function setTable($table) { $this->table = $table; return $this; }
    public function getKeyName() { return $this->primaryKey; }
    public function getKeyType() { return $this->keyType; }
    public function getIncrementing() { return $this->incrementing; }
    public function getQualifiedKeyName() { return $this->getTable() . '.' . $this->getKeyName(); }
    public function getForeignKey() { return Str::snake(class_basename($this)) . '_' . $this->getKeyName(); }
    public function getKey() { return $this->getAttribute($this->getKeyName()); }
    public function getRouteKeyName() { return $this->getKeyName(); }
    public function getRouteKey() { return $this->getAttribute($this->getRouteKeyName()); }
    public function getPerPage() { return $this->perPage; }
    public function getMorphClass() { return array_search(static::class, Relation::$morphMap, true) ?: static::class; }
    public function getCreatedAtColumn() { return static::CREATED_AT; }
    public function getUpdatedAtColumn() { return static::UPDATED_AT; }
    public function usesTimestamps() { return $this->timestamps; }
    public function freshTimestamp() { return now(); }
    public function freshTimestampString() { return now()->format('Y-m-d H:i:s'); }
    public function softDeletes_(): bool { return false; }
    public function getConnectionName() { return $this->connection; }
    public function qualifyColumn($column) { return str_contains($column, '.') ? $column : $this->getTable() . '.' . $column; }

    // Queries

    public function newQuery()
    {
        $query = $this->newQueryWithoutScopes();
        foreach (self::$globalScopes[static::class] ?? [] as $name => $scope) {
            $query->withGlobalScope($name, $scope);
        }
        if ($this->softDeletes_()) {
            $query->withGlobalScope('soft deletes', fn ($query) => $query->whereNull($this->getQualifiedDeletedAtColumn()));
        }
        return $this->with === [] ? $query : $query->with($this->with);
    }
    public function newQueryWithoutScopes()
    {
        $class = Builder::class;
        if (property_exists($this, 'builder') && \TlaPhp\declared_in(static::class, 'builder', true)) {
            \TlaPhp\unsupported('A builder class of a model is not modelled');
        }
        if ($this->connection !== null) {
            \TlaPhp\note('The database connection ' . $this->connection . ' is taken as the only one: the model has one database.');
        }
        return (new $class())->setModel($this);
    }
    public static function query() { return (new static())->newQuery(); }
    public static function on($connection = null) { return static::query(); }
    public static function all($columns = ['*']) { return static::query()->get($columns); }
    public static function with($relations) { return static::query()->with(is_string($relations) ? func_get_args() : $relations); }
    public static function destroy($ids)
    {
        $count = 0;
        foreach (static::query()->whereKey($ids instanceof \Illuminate\Contracts\Support\Arrayable ? $ids->toArray() : (is_array($ids) ? $ids : func_get_args()))->get() as $model) {
            $count += $model->delete() ? 1 : 0;
        }
        return $count;
    }
    public function newInstance($attributes = [], $exists = false)
    {
        $model = new static((array) $attributes);
        $model->exists = $exists;
        $model->setTable($this->getTable());
        return $model;
    }
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $model = $this->newInstance([], true);
        $model->attributes = (array) $attributes;
        $model->original = $model->attributes;
        $model->fire_('retrieved');
        return $model;
    }
    public function newCollection(array $models = []) { return new Collection($models); }

    // Attributes

    public function fill(array $attributes)
    {
        $isGuarded = $this->fillable === [] && $this->guarded === ['*'];
        $fillable = $this->fillable !== [] && !self::$isUnguarded ? array_intersect_key($attributes, array_flip($this->fillable)) : $attributes;
        foreach ($fillable as $key => $value) {
            if ($this->isFillable((string) $key)) {
                $this->setAttribute($key, $value);
            } elseif ($isGuarded || self::$forbidden['discarding']) {
                $this->violate('discarding', [$key], new MassAssignmentException("Add [{$key}] to fillable property to allow mass assignment on [" . static::class . '].'));
            }
        }
        if (count($attributes) !== count($fillable) && self::$forbidden['discarding']) {
            $keys = array_diff(array_keys($attributes), array_keys($fillable));
            $this->violate('discarding', $keys, new MassAssignmentException('Add fillable property [' . implode(', ', $keys) . '] to allow mass assignment on [' . static::class . '].'));
        }
        return $this;
    }
    public function forceFill(array $attributes) { foreach ($attributes as $key => $value) { $this->setAttribute($key, $value); } return $this; }
    public function isFillable($key)
    {
        if (self::$isUnguarded || in_array($key, $this->fillable, true)) {
            return true;
        }
        if ($this->isGuarded($key)) {
            return false;
        }
        return $this->fillable === [] && !str_contains($key, '.') && !str_starts_with($key, '_');
    }
    /** @var array<string, list<string>> the columns of the table of a model, by its class */
    private static array $columns = [];
    public function isGuarded($key)
    {
        if ($this->guarded === [] || $this->guarded === ['*']) {
            return $this->guarded !== [];
        }
        foreach ($this->guarded as $guarded) {
            if (strcasecmp($guarded, $key) === 0 || strcasecmp(Str::studly($guarded), Str::studly($key)) === 0) {
                return true;
            }
        }
        // What is not a column is dropped too, as soon as anything is guarded.
        $cast = $this->castOf($key);
        if (method_exists($this, 'set' . Str::studly($key) . 'Attribute') || $this->accessor($key)?->set !== null || ($cast !== null && self::isCaster(explode(':', $cast, 2)[0]))) {
            return false;
        }
        self::$columns[static::class] ??= \TlaPhp\op('columns', $this->getTable())['names'] ?? [];
        return self::$columns[static::class] !== [] && !in_array($key, self::$columns[static::class], true);
    }
    public function getGuarded() { return $this->guarded; }
    public function totallyGuarded() { return $this->fillable === [] && $this->guarded === ['*']; }
    public function getFillable() { return $this->fillable; }

    private function castOf(string $key): ?string
    {
        $casts = [...$this->casts, ...$this->casts()];
        if (isset($casts[$key])) {
            return $casts[$key];
        }
        if ($this->getIncrementing() && $key === $this->primaryKey) {
            return $this->getKeyType();
        }
        $dates = $this->timestamps ? [static::CREATED_AT, static::UPDATED_AT] : [];
        return in_array($key, $dates, true) || ($this->softDeletes_() && $key === $this->getDeletedAtColumn()) ? 'datetime' : null;
    }
    protected function casts(): array { return []; }
    public function hasCast($key, $types = null) { return $this->castOf($key) !== null; }
    public function mergeCasts($casts) { $this->casts = [...$this->casts, ...$casts]; return $this; }
    public function hasAccessor_(string $key): bool { return method_exists($this, 'get' . Str::studly($key) . 'Attribute') || $this->accessor($key) !== null; }
    private function accessor(string $key): ?Attribute
    {
        $method = Str::camel($key);
        $info = method_exists($this, $method) && !method_exists(self::class, $method) ? \TlaPhp\method_info(static::class, $method) : null;
        return $info !== null && $info['returns'] === Attribute::class ? \TlaPhp\call($this, $method) : null;
    }

    public function getAttribute($key)
    {
        if (array_key_exists($key, $this->attributes) || $this->hasAccessor_($key)) {
            return $this->transform($key, $this->attributes[$key] ?? null);
        }
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }
        if (method_exists($this, $key) && !method_exists(self::class, $key)) {
            if ($this->isOneOfMany && (isset(self::$violations['lazy']) || !$this->wasRecentlyCreated)) {
                return $this->violate('lazy', $key, new \Illuminate\Database\LazyLoadingViolationException($this, $key));
            }
            $relation = $this->{$key}();
            if (!$relation instanceof Relation) {
                throw new \LogicException(static::class . "::{$key} must return a relationship instance.");
            }
            return $this->relations[$key] = $relation->getResults();
        }
        return $this->miss($key);
    }
    private function transform(string $key, mixed $value): mixed
    {
        $method = 'get' . Str::studly($key) . 'Attribute';
        if (method_exists($this, $method)) {
            return $this->{$method}($value);
        }
        $accessor = $this->accessor($key);
        if ($accessor !== null && $accessor->get !== null) {
            return ($accessor->get)($value, $this->attributes);
        }
        $cast = $this->castOf($key);
        if ($cast !== null && self::isCaster(explode(':', $cast, 2)[0])) {
            return $this->classCast_($key, $cast, $value);
        }
        return $cast === null ? $value : $this->readCast($key, $cast, $value);
    }
    private function classCast_(string $key, string $cast, mixed $value): mixed
    {
        if (isset($this->classCastCache[$key])) {
            return $this->classCastCache[$key];
        }
        $made = $this->readCast($key, $cast, $value);
        if (is_object($made)) {
            $this->classCastCache[$key] = $made;
        } else {
            unset($this->classCastCache[$key]);
        }

        return $made;
    }
    /** What the objects of the class casts hold goes back into the attributes. */
    private function mergeClassCasts_(): void
    {
        foreach ($this->classCastCache as $key => $value) {
            [$type, $argument] = explode(':', (string) $this->castOf($key), 2) + [1 => null];
            $caster = $this->caster($type, $argument);
            if ($caster instanceof \Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes || !is_object($value)) {
                unset($this->classCastCache[$key]);
                continue;
            }
            $set = $caster->set($this, $key, $value, $this->attributes);
            $this->attributes = [...$this->attributes, ...(is_array($set) ? $set : [$key => $set])];
        }
    }
    /** The text of an amount with so many digits, half away from zero. Never through a float, which would lose digits of a long one. */
    private static function toDecimal(string $value, int $digits): string
    {
        if (preg_match('/^([+-]?)(\d*)\.?(\d*)(?:[eE]([+-]?\d+))?$/D', $value, $part) !== 1 || $part[2] . $part[3] === '' || abs((int) ($part[4] ?? 0)) > 1000) {
            throw new \Illuminate\Support\Exceptions\MathException('Unable to cast value to a decimal.');
        }
        [$whole, $places] = [$part[2] . $part[3], strlen($part[3]) - (int) ($part[4] ?? 0)];
        $whole = $places < 0 ? $whole . str_repeat('0', -$places) : str_pad($whole, $places + 1, '0', STR_PAD_LEFT);
        $amount = $places > 0 ? substr($whole, 0, -$places) . '.' . substr($whole, -$places) : $whole;
        $rounded = bcadd($amount, '0.' . str_repeat('0', $digits) . '5', $digits);
        return $part[1] === '-' && bccomp($rounded, '0', $digits) !== 0 ? "-{$rounded}" : $rounded;
    }
    private function readCast(string $key, string $cast, mixed $value): mixed
    {
        [$type, $argument] = explode(':', $cast, 2) + [1 => null];
        if (self::isCaster($type)) {
            $caster = $this->caster($type, $argument);
            return $caster instanceof \Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes ? $value : $caster->get($this, $key, $value, $this->attributes);
        }
        if ($value === null) {
            return null;
        }
        if (enum_exists($type)) {
            return $value instanceof $type ? $value : $type::from($value);
        }
        switch (strtolower($type)) {
            case 'int':
            case 'integer':
                return (int) $value;
            case 'real':
            case 'float':
            case 'double':
                return (float) $value;
            case 'decimal':
                return self::toDecimal((string) $value, (int) $argument);
            case 'string':
                return (string) $value;
            case 'bool':
            case 'boolean':
                return (bool) $value;
            case 'object':
                return json_decode($value);
            case 'array':
            case 'json':
                return json_decode($value, true);
            case 'collection':
                return new \Illuminate\Support\Collection(json_decode($value, true));
            case 'date':
                return \Illuminate\Support\Carbon::parse($value)->startOfDay();
            case 'datetime':
                return \Illuminate\Support\Carbon::parse($value);
            case 'immutable_date':
                return \Carbon\CarbonImmutable::parse($value)->startOfDay();
            case 'immutable_datetime':
                return \Carbon\CarbonImmutable::parse($value);
            case 'timestamp':
                return \Illuminate\Support\Carbon::parse($value)->getTimestamp();
            case 'hashed':
                return $value;
        }
        \TlaPhp\unsupported("The cast {$cast} of \${$key} is not modelled");
    }
    /** `datetime` is a cast of its own, although PHP has a class with that name. */
    private static function isCaster(string $type): bool { return !in_array(strtolower($type), ['datetime', 'date'], true) && !enum_exists($type) && class_exists($type); }
    private function caster(string $class, ?string $argument): object
    {
        $arguments = $argument === null ? [] : explode(',', $argument);
        if (is_subclass_of($class, \Illuminate\Contracts\Database\Eloquent\Castable::class)) {
            $caster = $class::castUsing($arguments);
            return is_string($caster) ? new $caster(...$arguments) : $caster;
        }
        return new $class(...$arguments);
    }

    public function setAttribute($key, $value)
    {
        $method = 'set' . Str::studly($key) . 'Attribute';
        if (method_exists($this, $method)) {
            $this->{$method}($value);
            return $this;
        }
        $accessor = $this->accessor($key);
        if ($accessor !== null && $accessor->set !== null) {
            $set = ($accessor->set)($value, $this->attributes);
            $this->attributes = [...$this->attributes, ...(is_array($set) ? $set : [$key => $set])];
            return $this;
        }
        if (str_contains($key, '->')) {
            \TlaPhp\unsupported('Setting a part of a JSON attribute is not modelled');
        }
        $cast = $this->castOf($key);
        if ($cast === null) {
            $this->attributes[$key] = $value instanceof \BackedEnum ? $value->value : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value);
            return $this;
        }
        [$type, $argument] = explode(':', $cast, 2) + [1 => null];
        if (self::isCaster($type)) {
            $caster = $this->caster($type, $argument);
            $set = $caster->set($this, $key, $value, $this->attributes);
            $this->attributes = [...$this->attributes, ...(is_array($set) ? $set : [$key => $set])];
            if ($caster instanceof \Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes || !is_object($value)) {
                unset($this->classCastCache[$key]);
            } else {
                $this->classCastCache[$key] = $value;
            }
            return $this;
        }
        if ($value !== null) {
            $value = match (true) {
                enum_exists($type) => ($value instanceof $type ? $value : $type::from($value))->value,
                in_array(strtolower($type), ['array', 'json', 'object', 'collection'], true) => json_encode($value),
                in_array(strtolower($type), ['datetime', 'immutable_datetime', 'timestamp'], true) => (is_int($value) ? \Illuminate\Support\Carbon::createFromTimestamp($value) : \Illuminate\Support\Carbon::parse($value))->format('Y-m-d H:i:s'),
                in_array(strtolower($type), ['date', 'immutable_date'], true) => \Illuminate\Support\Carbon::parse($value)->format('Y-m-d H:i:s'),
                strtolower($type) === 'hashed' => \password_hash($value, PASSWORD_BCRYPT),
                default => $value,
            };
        }
        $this->attributes[$key] = $value;
        return $this;
    }
    public function __get($key) { return $this->getAttribute($key); }
    public function __set($key, $value) { $this->setAttribute($key, $value); }
    /** Asking whether something is there is not reading what is missing. */
    private function has_($key): bool { $before = self::$forbidden['missing']; self::$forbidden['missing'] = false; try { return $this->getAttribute($key) !== null; } finally { self::$forbidden['missing'] = $before; } }
    public function __isset($key) { return $this->has_($key); }
    public function __unset($key) { unset($this->attributes[$key], $this->relations[$key]); }
    public function offsetExists($offset): bool { return $this->has_($offset); }
    public function offsetGet($offset): mixed { return $this->getAttribute($offset); }
    public function offsetSet($offset, $value): void { $this->setAttribute($offset, $value); }
    public function offsetUnset($offset): void { unset($this->attributes[$offset], $this->relations[$offset]); }
    public function getAttributes() { $this->mergeClassCasts_(); return $this->attributes; }
    public function setRawAttributes(array $attributes, $sync = false) { $this->attributes = $attributes; $this->classCastCache = []; if ($sync) { $this->original = $attributes; } return $this; }
    public function getRawOriginal($key = null, $default = null) { return $key === null ? $this->original : ($this->original[$key] ?? $default); }
    public function getOriginal($key = null, $default = null)
    {
        if ($key === null) {
            \TlaPhp\unsupported('getOriginal() without a name is not modelled');
        }
        return array_key_exists($key, $this->original) ? $this->transform($key, $this->original[$key]) : $default;
    }
    public function only($attributes) { $values = []; foreach (is_array($attributes) ? $attributes : func_get_args() as $key) { $values[$key] = $this->getAttribute($key); } return $values; }
    public function syncOriginal() { $this->mergeClassCasts_(); $this->original = $this->attributes; return $this; }
    public function getDirty() { $this->mergeClassCasts_(); return array_filter($this->attributes, fn ($key) => !$this->originalIsEquivalent($key), ARRAY_FILTER_USE_KEY); }
    public function originalIsEquivalent($key)
    {
        if (!array_key_exists($key, $this->original)) {
            return false;
        }
        [$new, $old] = [$this->attributes[$key] ?? null, $this->original[$key]];
        if ($new === $old || $new === null) {
            return $new === $old;
        }
        $cast = $this->castOf($key);
        $type = $cast === null ? '' : strtolower(explode(':', $cast, 2)[0]);
        if (in_array($type, ['date', 'datetime', 'immutable_date', 'immutable_datetime'], true)) {
            return $old !== null && \Illuminate\Support\Carbon::parse($new)->format('Y-m-d H:i:s') === \Illuminate\Support\Carbon::parse($old)->format('Y-m-d H:i:s');
        }
        if (in_array($type, ['object', 'collection'], true)) {
            return $old !== null && json_decode($new, true) === json_decode($old, true);
        }
        if (in_array($type, ['real', 'float', 'double'], true)) {
            return $old !== null && abs((float) $new - (float) $old) < PHP_FLOAT_EPSILON * 4;
        }
        if (in_array($type, ['array', 'json', 'int', 'integer', 'string', 'bool', 'boolean', 'decimal', 'timestamp'], true)) {
            return $this->readCast($key, $cast, $new) === $this->readCast($key, $cast, $old);
        }
        if ($cast !== null && self::isCaster(explode(':', $cast, 2)[0])) {
            if (str_starts_with($cast, \Illuminate\Database\Eloquent\Casts\AsArrayObject::class) || str_starts_with($cast, \Illuminate\Database\Eloquent\Casts\AsCollection::class)) {
                return json_decode($new, true) === json_decode($old, true);
            }
            [$class, $argument] = explode(':', $cast, 2) + [1 => null];
            $caster = $this->caster($class, $argument);
            if ($caster instanceof \Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes) {
                return $caster->compare($this, $key, $old, $new);
            }
        }
        return is_numeric($new) && is_numeric($old) && (string) $new === (string) $old;
    }
    public function isDirty($attributes = null) { return $this->hasAny($this->getDirty(), $attributes === null ? null : (is_array($attributes) ? $attributes : func_get_args())); }
    public function isClean($attributes = null) { return !$this->isDirty(...func_get_args()); }
    public function wasChanged($attributes = null) { return $this->hasAny($this->changes, $attributes === null ? null : (is_array($attributes) ? $attributes : func_get_args())); }
    public function getChanges() { return $this->changes; }
    private function hasAny(array $changes, ?array $keys): bool { return $keys === null ? $changes !== [] : array_intersect(array_keys($changes), $keys) !== []; }

    // Saving

    public function save(array $options = [])
    {
        if (!$this->fire_('saving')) {
            return false;
        }
        if ($this->exists) {
            if ($this->isDirty()) {
                if (!$this->fire_('updating')) {
                    return false;
                }
                if ($this->timestamps && static::UPDATED_AT !== null && !$this->isDirty(static::UPDATED_AT)) {
                    $this->attributes[static::UPDATED_AT] = $this->freshTimestampString();
                }
                $dirty = $this->getDirty();
                $this->whereThis()->toUpdate($dirty);
                $this->changes = $dirty;
                $this->fire_('updated');
            }
        } else {
            if (!$this->fire_('creating')) {
                return false;
            }
            if ($this->timestamps) {
                foreach ([static::UPDATED_AT, static::CREATED_AT] as $column) {
                    if ($column !== null && !isset($this->attributes[$column])) {
                        $this->attributes[$column] = $this->freshTimestampString();
                    }
                }
            }
            $this->mergeClassCasts_();
            $id = $this->newQueryWithoutScopes()->insertGetId($this->attributes);
            if ($this->getIncrementing()) {
                $this->attributes[$this->primaryKey] = $id;
            }
            $this->exists = true;
            $this->wasRecentlyCreated = true;
            $this->fire_('created');
        }
        $this->fire_('saved');
        if ($this->isDirty()) {
            $this->touchOwners_();
        }
        $this->mergeClassCasts_();
        $this->original = $this->attributes;
        return true;
    }
    private function whereThis(): ModelQuery { return new ModelQuery($this->newQueryWithoutScopes()->where($this->getKeyName(), '=', $this->original[$this->getKeyName()] ?? $this->getKey())); }
    public function saveQuietly(array $options = []) { return static::withoutEvents(fn () => $this->save($options)); }
    public function saveOrFail(array $options = []) { return (new Connection())->transaction(fn () => $this->save($options)); }
    public function push() { $this->save(); foreach ($this->relations as $related) { foreach ($related instanceof Model ? [$related] : ($related ?? []) as $model) { $model->push(); } } return true; }
    public function update(array $attributes = [], array $options = []) { return $this->exists ? $this->fill($attributes)->save($options) : false; }
    public function updateQuietly(array $attributes = [], array $options = []) { return $this->exists ? $this->fill($attributes)->saveQuietly($options) : false; }
    public function updateOrFail(array $attributes = [], array $options = []) { return $this->exists ? $this->fill($attributes)->saveOrFail($options) : false; }
    public function touch($attribute = null) { $this->setAttribute($attribute ?? static::UPDATED_AT, $this->freshTimestampString()); return $this->save(); }
    public function increment($column, $amount = 1, array $extra = []) { return $this->shift($column, $amount, $extra, 'increment'); }
    public function decrement($column, $amount = 1, array $extra = []) { return $this->shift($column, $amount, $extra, 'decrement'); }
    public function incrementQuietly($column, $amount = 1, array $extra = []) { return static::withoutEvents(fn () => $this->shift($column, $amount, $extra, 'increment')); }
    public function decrementQuietly($column, $amount = 1, array $extra = []) { return static::withoutEvents(fn () => $this->shift($column, $amount, $extra, 'decrement')); }
    private function shift(string $column, $amount, array $extra, string $method)
    {
        if (!$this->exists) {
            return $this->newQueryWithoutScopes()->{$method}($column, $amount, $extra);
        }
        // The object changes from what it had in memory; the row from what it has now.
        $this->attributes[$column] = ($this->attributes[$column] ?? 0) + ($method === 'increment' ? $amount : -$amount);
        $this->forceFill($extra);
        if (!$this->fire_('updating')) {
            return false;
        }
        $result = $this->newQueryWithoutScopes()->where($this->getKeyName(), '=', $this->getKey())->{$method}($column, $amount, $extra);
        $this->changes = $this->getDirty();
        $this->fire_('updated');
        $this->original[$column] = $this->attributes[$column];
        return $result;
    }
    public function delete()
    {
        if (!$this->exists) {
            return null;
        }
        if (!$this->fire_('deleting')) {
            return false;
        }
        $this->touchOwners_();
        $this->performDelete_();
        $this->fire_('deleted');
        return true;
    }
    protected function performDelete_(): void
    {
        $this->whereThis()->toDelete();
        $this->exists = false;
    }
    public function deleteQuietly() { return static::withoutEvents(fn () => $this->delete()); }
    public function deleteOrFail() { return $this->exists ? (new Connection())->transaction(fn () => $this->delete()) : false; }
    public function forceDelete() { return $this->delete(); }
    public function fresh($with = []) { return $this->exists ? $this->newQueryWithoutScopes()->with(is_string($with) ? func_get_args() : $with)->where($this->getKeyName(), '=', $this->getKey())->first() : null; }
    public function refresh()
    {
        if ($this->exists) {
            $found = $this->newQueryWithoutScopes()->where($this->getKeyName(), '=', $this->getKey())->firstOrFail();
            $this->attributes = $this->original = $found->attributes;
            $this->classCastCache = [];
            $names = array_keys($this->relations);
            $this->relations = [];
            $this->load($names);
        }
        return $this;
    }
    public function replicate(?array $except = null) { $copy = new static(); $copy->attributes = array_diff_key($this->attributes, array_flip([$this->getKeyName(), static::CREATED_AT, static::UPDATED_AT, ...($except ?? [])])); $copy->relations = $this->relations; return $copy; }
    public function is($model) { return $model !== null && $this->getKey() === $model->getKey() && $this->getTable() === $model->getTable(); }
    public function isNot($model) { return !$this->is($model); }

    // Relations

    public function load($relations) { foreach (is_string($relations) ? func_get_args() : $relations as $name => $constraint) { is_int($name) ? Relation::eagerLoad([$this], $constraint, null) : Relation::eagerLoad([$this], $name, $constraint); } return $this; }
    public function loadMissing($relations) { foreach (is_string($relations) ? func_get_args() : $relations as $name) { if (!$this->relationLoaded(explode('.', $name)[0]) || str_contains($name, '.')) { Relation::eagerLoad([$this], $name, null); } } return $this; }
    public function loadCount($relations) { foreach (is_array($relations) ? $relations : func_get_args() as $name) { $this->attributes[Str::snake($name) . '_count'] = $this->{$name}()->count(); } return $this; }
    private function loadAggregate_($relations, $column, string $function): static
    {
        foreach (is_array($relations) ? $relations : [$relations] as $name) {
            $this->attributes[Str::snake($name) . "_{$function}_{$column}"] = $this->{$name}()->{$function}($column);
        }

        return $this;
    }
    public function loadSum($relations, $column) { return $this->loadAggregate_($relations, $column, 'sum'); }
    public function loadMax($relations, $column) { return $this->loadAggregate_($relations, $column, 'max'); }
    public function loadMin($relations, $column) { return $this->loadAggregate_($relations, $column, 'min'); }
    public function loadAvg($relations, $column) { return $this->loadAggregate_($relations, $column, 'avg'); }
    public function loadExists($relations) { foreach (is_array($relations) ? $relations : [$relations] as $name) { $this->attributes[Str::snake($name) . '_exists'] = $this->{$name}()->exists(); } return $this; }
    public function relationLoaded($key) { return array_key_exists($key, $this->relations); }
    public function getRelation($relation) { return $this->relations[$relation]; }
    public function getRelations() { return $this->relations; }
    public function setRelation($relation, $value) { $this->relations[$relation] = $value; return $this; }
    public function unsetRelation($relation) { unset($this->relations[$relation]); return $this; }
    public function withoutRelations() { $copy = clone $this; $copy->relations = []; return $copy; }

    public function hasOne($related, $foreignKey = null, $localKey = null) { return new HasOne($this, new $related(), $foreignKey ?? $this->getForeignKey(), $localKey ?? $this->getKeyName()); }
    public function hasMany($related, $foreignKey = null, $localKey = null) { return new HasMany($this, new $related(), $foreignKey ?? $this->getForeignKey(), $localKey ?? $this->getKeyName()); }
    public function belongsTo($related, $foreignKey = null, $ownerKey = null, $relation = null)
    {
        $related = new $related();
        // Laravel names the column after the method that calls belongsTo().
        $relation ??= \TlaPhp\caller();
        return new BelongsTo($this, $related, $foreignKey ?? Str::snake($relation) . '_' . $related->getKeyName(), $ownerKey ?? $related->getKeyName(), $relation);
    }
    public function belongsToMany($related, $table = null, $foreignPivotKey = null, $relatedPivotKey = null, $parentKey = null, $relatedKey = null)
    {
        $related = new $related();
        $names = [Str::snake(class_basename($this)), Str::snake(class_basename($related))];
        sort($names);
        return new BelongsToMany($this, $related, $table ?? implode('_', $names), $foreignPivotKey ?? $this->getForeignKey(), $relatedPivotKey ?? $related->getForeignKey(), $parentKey ?? $this->getKeyName(), $relatedKey ?? $related->getKeyName());
    }
    public function hasManyThrough($related, $through, $firstKey = null, $secondKey = null, $localKey = null, $secondLocalKey = null)
    {
        $through = new $through();
        return new HasManyThrough($this, new $related(), $through, $firstKey ?? $this->getForeignKey(), $secondKey ?? $through->getForeignKey(), $localKey ?? $this->getKeyName(), $secondLocalKey ?? $through->getKeyName());
    }
    public function morphMany($related, $name, $type = null, $id = null, $localKey = null) { return new MorphMany($this, new $related(), $type ?? "{$name}_type", $id ?? "{$name}_id", $localKey ?? $this->getKeyName()); }
    public function morphOne($related, $name, $type = null, $id = null, $localKey = null) { return new MorphOne($this, new $related(), $type ?? "{$name}_type", $id ?? "{$name}_id", $localKey ?? $this->getKeyName()); }
    public function morphTo($name = null, $type = null, $id = null, $ownerKey = null) { $name ??= \TlaPhp\caller(); return new MorphTo($this, $type ?? Str::snake($name) . '_type', $id ?? Str::snake($name) . '_id'); }

    // As arrays

    public function attributesToArray()
    {
        $this->mergeClassCasts_();
        $values = [];
        foreach ([...array_keys($this->attributes), ...$this->appends] as $key) {
            if (in_array($key, $this->hidden, true) || ($this->visible !== [] && !in_array($key, $this->visible, true))) {
                continue;
            }
            $value = $this->getAttribute($key);
            $cast = $this->castOf($key);
            if ($cast !== null && is_object($value) && self::isCaster(explode(':', $cast, 2)[0])) {
                [$class, $argument] = explode(':', $cast, 2) + [1 => null];
                $caster = $this->caster($class, $argument);
                $value = $caster instanceof \Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes ? $caster->serialize($this, $key, $value, $this->attributes) : $value;
            }
            $values[$key] = $value instanceof \JsonSerializable ? $value->jsonSerialize() : ($value instanceof \BackedEnum ? $value->value : $value);
        }
        return $values;
    }
    public function toArray()
    {
        $values = $this->attributesToArray();
        foreach ($this->relations as $name => $related) {
            if (!in_array($name, $this->hidden, true)) {
                $values[Str::snake($name)] = $related === null ? null : $related->toArray();
            }
        }
        return $values;
    }
    public function toJson($options = 0) { return json_encode($this->toArray(), $options); }
    public function jsonSerialize(): mixed { return $this->toArray(); }
    public function makeHidden($attributes) { $this->hidden = [...$this->hidden, ...(is_array($attributes) ? $attributes : func_get_args())]; return $this; }
    public function makeVisible($attributes) { $this->hidden = array_values(array_diff($this->hidden, is_array($attributes) ? $attributes : func_get_args())); return $this; }
    public function __toString(): string { return $this->toJson(); }

    public function __call($method, $parameters) { return $this->newQuery()->{$method}(...$parameters); }
    /** A method of the model that is out of reach from outside, such as newFactory(), runs on a new model; the rest goes to a query. */
    public static function __callStatic($method, $parameters) { return method_exists(static::class, $method) ? (new static())->{$method}(...$parameters) : static::query()->{$method}(...$parameters); }
}

/** The statements of save() and delete(), which bypass what a model's own queries add. */
final class ModelQuery
{
    private Builder $query;
    public function __construct(Builder $query) { $this->query = $query; }
    public function toUpdate(array $values): int
    {
        $statement = $this->query->toStatement();
        return Connection::run('statement', ['kind' => 'update', 'table' => $statement['from'][0], 'alias' => $statement['from'][1], 'where' => $statement['where'], 'set' => array_map(fn ($value) => $value instanceof \Illuminate\Database\Query\Expression ? \TlaPhp\sql('expression', (string) $value->getValue()) : ['val', $value], $values)]);
    }
    public function toDelete(): int
    {
        $statement = $this->query->toStatement();
        return Connection::run('statement', ['kind' => 'delete', 'table' => $statement['from'][0], 'alias' => $statement['from'][1], 'where' => $statement['where']]);
    }
}

trait SoftDeletes
{
    public function softDeletes_(): bool { return true; }
    public function getDeletedAtColumn() { return defined(static::class . '::DELETED_AT') ? static::DELETED_AT : 'deleted_at'; }
    public function getQualifiedDeletedAtColumn() { return $this->getTable() . '.' . $this->getDeletedAtColumn(); }
    public function trashed() { return $this->getAttribute($this->getDeletedAtColumn()) !== null; }
    protected function performDelete_(): void
    {
        $time = $this->freshTimestampString();
        $values = [$this->getDeletedAtColumn() => $time] + ($this->timestamps && static::UPDATED_AT !== null ? [static::UPDATED_AT => $time] : []);
        (new ModelQuery($this->newQueryWithoutScopes()->where($this->getKeyName(), '=', $this->getKey())))->toUpdate($values);
        $this->attributes = [...$this->attributes, ...$values];
        $this->original = [...$this->original, ...$values];
        $this->fire_('trashed');
    }
    public function restore()
    {
        if (!$this->fire_('restoring')) {
            return false;
        }
        $this->setAttribute($this->getDeletedAtColumn(), null);
        $this->exists = true;
        $result = $this->save();
        if ($result) {
            $this->fire_('restored');
        }
        return $result;
    }
    public function forceDelete()
    {
        if (!$this->fire_('forceDeleting')) {
            return false;
        }
        if (!$this->exists) {
            return null;
        }
        if (!$this->fire_('deleting')) {
            return false;
        }
        $this->touchOwners_();
        (new ModelQuery($this->newQueryWithoutScopes()->where($this->getKeyName(), '=', $this->getKey())))->toDelete();
        $this->exists = false;
        $this->fire_('deleted');
        $this->fire_('forceDeleted');
        return true;
    }
}

class Collection extends \Illuminate\Support\Collection
{
    /** What these make is a collection of models only while it holds nothing else. */
    private static function modelsOrNot_($made) { foreach ($made->all() as $item) { if (!$item instanceof Model) { return new \Illuminate\Support\Collection($made->all()); } } return new static($made->all()); }
    public function map(callable $callback) { return self::modelsOrNot_(parent::map($callback)); }
    public function mapWithKeys(callable $callback) { return self::modelsOrNot_(parent::mapWithKeys($callback)); }
    private static function keys_($items): array { $keys = []; foreach ($items as $item) { $keys[] = $item->getKey(); } return $keys; }
    public function diff($items) { $keys = self::keys_($items); return new static(array_values(array_filter($this->items, fn ($model) => !in_array($model->getKey(), $keys)))); }
    public function intersect($items) { $keys = self::keys_($items); return new static($this->items === [] ? [] : array_values(array_filter($this->items, fn ($model) => in_array($model->getKey(), $keys)))); }
    public function unique($key = null, $strict = false) { if ($key !== null) { return parent::unique($key, $strict); } $found = []; foreach ($this->items as $model) { $found[$model->getKey()] = $model; } return new static(array_values($found)); }
    public function find($key, $default = null) { $key = $key instanceof Model ? $key->getKey() : $key; return is_array($key) ? $this->filter(fn ($model) => in_array($model->getKey(), $key))->values() : ($this->first(fn ($model) => $model->getKey() == $key) ?? $default); }
    public function findOrFail($key) { return $this->find($key) ?? throw (new ModelNotFoundException())->setModel($this->items === [] ? '' : $this->first()::class, $key); }
    public function modelKeys() { return array_map(fn ($model) => $model->getKey(), array_values($this->items)); }
    public function load($relations) { foreach (is_string($relations) ? func_get_args() : $relations as $name => $constraint) { is_int($name) ? Relation::eagerLoad($this->items, $constraint, null) : Relation::eagerLoad($this->items, $name, $constraint); } return $this; }
    public function loadMissing($relations) { return $this->load(is_string($relations) ? func_get_args() : $relations); }
    public function contains($key, $operator = null, $value = null) { return $key instanceof Model ? parent::contains(fn ($model) => $model->is($key)) : (func_num_args() === 1 && !$key instanceof \Closure ? in_array($key, $this->modelKeys()) : parent::contains(...func_get_args())); }
    public function fresh($with = []) { return $this->items === [] ? $this : $this->first()->newQueryWithoutScopes()->with($with)->whereKey($this->modelKeys())->get(); }
    public function toQuery() { return $this->first()->newQuery()->whereKey($this->modelKeys()); }
}
}

namespace Illuminate\Database\Console\Seeds {
trait WithoutModelEvents
{
    public function withoutModelEvents(callable $callback) { return fn () => \Illuminate\Database\Eloquent\Model::withoutEvents($callback); }
}
}

namespace Illuminate\Database {
/** What `db:seed` runs. A seeder that was not given a container makes the next one with `new`. */
abstract class Seeder
{
    protected $container;
    protected static $called = [];

    public function call($class, $silent = false, array $parameters = [])
    {
        foreach (\Illuminate\Support\Arr::wrap($class) as $class) {
            $seeder = $this->resolve($class);
            $seeder->__invoke($parameters);
            static::$called[] = $class;
        }

        return $this;
    }
    public function callWith($class, array $parameters = []) { $this->call($class, false, $parameters); }
    public function callSilent($class, array $parameters = []) { $this->call($class, true, $parameters); }
    public function callOnce($class, $silent = false, array $parameters = [])
    {
        foreach (\Illuminate\Support\Arr::wrap($class) as $class) {
            if (in_array($class, static::$called)) {
                continue;
            }
            $this->call($class, $silent, $parameters);
        }
    }
    protected function resolve($class)
    {
        if (isset($this->container)) {
            $instance = $this->container->make($class);
            $instance->setContainer($this->container);
        } else {
            $instance = new $class();
        }

        return $instance;
    }
    public function setContainer($container) { $this->container = $container; return $this; }
    public function setCommand($command) { return $this; }
    public function __invoke(array $parameters = [])
    {
        if (!method_exists($this, 'run')) {
            throw new \InvalidArgumentException('Method [run] missing from ' . static::class);
        }
        $callback = fn () => isset($this->container) ? $this->container->call([$this, 'run'], $parameters) : $this->run(...$parameters);
        if (in_array(\Illuminate\Database\Console\Seeds\WithoutModelEvents::class, \TlaPhp\traits(static::class), true)) {
            $callback = $this->withoutModelEvents($callback);
        }

        return $callback();
    }
}
}

namespace Illuminate\Database\Eloquent\Casts {
class Json
{
    public static function encode(mixed $value, int $flags = 0) { return json_encode($value, $flags); }
    public static function decode($value, ?bool $associative = true) { return json_decode($value, $associative); }
}
class ArrayObject extends \ArrayObject implements \Illuminate\Contracts\Support\Arrayable, \JsonSerializable
{
    public function collect() { return new \Illuminate\Support\Collection($this->getArrayCopy()); }
    public function toArray() { return $this->getArrayCopy(); }
    public function jsonSerialize(): array { return $this->getArrayCopy(); }
    public function __get($key) { return $this[$key] ?? null; }
    public function __set($key, $value) { $this[$key] = $value; }
    public function __isset($key) { return isset($this[$key]); }
    public function __unset($key) { unset($this[$key]); }
}
class ArrayObjectCaster implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes, \Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes
{
    public function __construct(protected array $arguments) {}
    public function get($model, $key, $value, $attributes)
    {
        if (!isset($attributes[$key])) {
            return;
        }
        $data = Json::decode($attributes[$key]);

        return is_array($data) ? new ArrayObject($data) : null;
    }
    public function set($model, $key, $value, $attributes)
    {
        if ($value === null && in_array('nullable', $this->arguments, true)) {
            return [$key => null];
        }
        if (($json = Json::encode($value)) === false) {
            throw new \Illuminate\Database\Eloquent\JsonEncodingException('Unable to encode attribute [' . $key . '] for model [' . $model::class . '] to JSON: ' . json_last_error_msg() . '.');
        }

        return [$key => $json];
    }
    public function serialize($model, string $key, $value, array $attributes) { return $value->getArrayCopy(); }
}
class AsArrayObject implements \Illuminate\Contracts\Database\Eloquent\Castable
{
    public static function castUsing(array $arguments) { return new ArrayObjectCaster($arguments); }
    public static function nullable() { return static::class . ':nullable'; }
}
class CollectionCaster implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    protected array $arguments;
    public function __construct(array $arguments) { $this->arguments = array_pad(array_values($arguments), 2, ''); }
    public function get($model, $key, $value, $attributes)
    {
        if (!isset($attributes[$key])) {
            return;
        }
        $data = Json::decode($attributes[$key]);
        $collectionClass = empty($this->arguments[0]) ? \Illuminate\Support\Collection::class : $this->arguments[0];
        if (!is_a($collectionClass, \Illuminate\Support\Collection::class, true)) {
            throw new \InvalidArgumentException('The provided class must extend [' . \Illuminate\Support\Collection::class . '].');
        }
        if (!is_array($data)) {
            return null;
        }
        $instance = new $collectionClass($data);
        if (!isset($this->arguments[1]) || !$this->arguments[1]) {
            return $instance;
        }
        \TlaPhp\unsupported('AsCollection::using() and of() with a map are not modelled');
    }
    public function set($model, $key, $value, $attributes)
    {
        if ($value === null && in_array('nullable', $this->arguments, true)) {
            return [$key => null];
        }
        if (($json = Json::encode($value)) === false) {
            throw new \Illuminate\Database\Eloquent\JsonEncodingException('Unable to encode attribute [' . $key . '] for model [' . $model::class . '] to JSON: ' . json_last_error_msg() . '.');
        }

        return [$key => $json];
    }
}
class AsCollection implements \Illuminate\Contracts\Database\Eloquent\Castable
{
    public static function castUsing(array $arguments) { return new CollectionCaster($arguments); }
    public static function of($map) { return static::using('', $map); }
    public static function using($class, $map = null) { return static::class . ':' . implode(',', [$class, $map]); }
    public static function nullable($class = null, $map = null) { return static::class . ':' . implode(',', [$class, $map, 'nullable']); }
}
class StringableCaster implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public function get($model, $key, $value, $attributes) { return isset($value) ? \Illuminate\Support\Str::of($value) : null; }
    public function set($model, $key, $value, $attributes) { return isset($value) ? (string) $value : null; }
}
class AsStringable implements \Illuminate\Contracts\Database\Eloquent\Castable
{
    public static function castUsing(array $arguments) { return new StringableCaster(); }
}
class Attribute
{
    public $get;
    public $set;
    public function __construct(?callable $get = null, ?callable $set = null) { $this->get = $get; $this->set = $set; }
    public static function make(?callable $get = null, ?callable $set = null): static { return new static($get, $set); }
    public static function get(callable $get) { return new static($get); }
    public static function set(callable $set) { return new static(null, $set); }
    public function shouldCache() { return $this; }
    public function withoutObjectCaching() { return $this; }
}
}

namespace Illuminate\Database\Eloquent\Factories {

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

trait HasFactory
{
    public static function factory($count = null, $state = [])
    {
        $factory = static::newFactory() ?? Factory::factoryForModel(static::class);

        return $factory
            ->count(Factory::isNumber_($count) ? $count : null)
            ->state(is_callable($count) || is_array($count) ? $count : $state);
    }

    protected static function newFactory()
    {
        if (property_exists(static::class, 'factory') && isset(static::$factory)) {
            return static::$factory::new();
        }
        foreach (\TlaPhp\attributes(static::class) as [$name, $arguments]) {
            if ($name === 'Illuminate\\Database\\Eloquent\\Attributes\\UseFactory') {
                $factory = ($arguments[0] ?? $arguments['factoryClass'])::new();
                $factory->guessModelNamesUsing(fn () => static::class);

                return $factory;
            }
        }

        return null;
    }
}

/** Follows Factory of Laravel 13.48. What is random there is made up from tokens here: see Faker\Generator. */
abstract class Factory
{
    /** What is_numeric() says, which the interpreter does not say of an object. */
    public static function isNumber_($value): bool { return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)); }
    protected $model;
    protected $count;
    protected $states;
    protected $has;
    protected $for;
    protected $recycle;
    protected $afterMaking;
    protected $afterCreating;
    protected $expandRelationships = true;
    protected $excludeRelationships = [];
    protected $connection;
    protected $faker;
    public static $namespace = 'Database\\Factories\\';
    protected static $modelNameResolver;
    protected static $modelNameResolvers = [];
    protected static $factoryNameResolver;
    protected static $expandRelationshipsByDefault = true;

    public function __construct($count = null, ?Collection $states = null, ?Collection $has = null, ?Collection $for = null, ?Collection $afterMaking = null, ?Collection $afterCreating = null, $connection = null, ?Collection $recycle = null, ?bool $expandRelationships = null, array $excludeRelationships = [])
    {
        $this->count = $count;
        $this->states = $states ?? new Collection();
        $this->has = $has ?? new Collection();
        $this->for = $for ?? new Collection();
        $this->afterMaking = $afterMaking ?? new Collection();
        $this->afterCreating = $afterCreating ?? new Collection();
        $this->connection = $connection;
        $this->recycle = $recycle ?? new Collection();
        $this->faker = $this->withFaker();
        $this->expandRelationships = $expandRelationships ?? self::$expandRelationshipsByDefault;
        $this->excludeRelationships = $excludeRelationships;
    }

    abstract public function definition();

    public static function new($attributes = []) { return (new static())->state($attributes)->configure(); }
    public static function times(int $count) { return static::new()->count($count); }
    public function configure() { return $this; }

    public function raw($attributes = [], ?Model $parent = null)
    {
        if ($this->count === null) {
            return $this->state($attributes)->getExpandedAttributes($parent);
        }
        if ($this->count < 1) {
            return [];
        }

        return array_map(function () use ($attributes, $parent) {
            return $this->state($attributes)->getExpandedAttributes($parent);
        }, range(1, $this->count));
    }

    public function createOne($attributes = []) { return $this->count(null)->create($attributes); }
    public function createOneQuietly($attributes = []) { return $this->count(null)->createQuietly($attributes); }

    public function createMany(int|iterable|null $records = null)
    {
        $records ??= ($this->count ?? 1);
        $this->count = null;
        if (self::isNumber_($records)) {
            $records = array_fill(0, $records, []);
        }

        return new EloquentCollection((new Collection($records))->map(function ($record) {
            return $this->state($record)->create();
        })->all());
    }

    public function createManyQuietly(int|iterable|null $records = null) { return Model::withoutEvents(fn () => $this->createMany($records)); }

    public function create($attributes = [], ?Model $parent = null)
    {
        if (!empty($attributes)) {
            return $this->state($attributes)->create([], $parent);
        }
        $results = $this->make($attributes, $parent);
        if ($results instanceof Model) {
            $this->store(new Collection([$results]));
            $this->callAfterCreating(new Collection([$results]), $parent);
        } else {
            $this->store(new Collection($results->all()));
            $this->callAfterCreating(new Collection($results->all()), $parent);
        }

        return $results;
    }

    public function createQuietly($attributes = [], ?Model $parent = null) { return Model::withoutEvents(fn () => $this->create($attributes, $parent)); }
    public function lazy(array $attributes = [], ?Model $parent = null) { return fn () => $this->create($attributes, $parent); }

    protected function store(Collection $results)
    {
        $results->each(function ($model): void {
            $model->save();
            foreach ($model->getRelations() as $name => $items) {
                if ($items instanceof \Illuminate\Support\Enumerable && $items->isEmpty()) {
                    $model->unsetRelation($name);
                }
            }
            $this->createChildren($model);
        });
    }

    protected function createChildren(Model $model)
    {
        Model::unguarded(function () use ($model): void {
            $this->has->each(function ($has) use ($model): void {
                $has->recycle($this->recycle)->createFor($model);
            });
        });
    }

    public function makeOne($attributes = []) { return $this->count(null)->make($attributes); }

    public function make($attributes = [], ?Model $parent = null)
    {
        if (!empty($attributes)) {
            return $this->state($attributes)->make([], $parent);
        }
        if ($this->count === null) {
            return tap($this->makeInstance($parent), function ($instance): void {
                $this->callAfterMaking(new Collection([$instance]));
            });
        }
        if ($this->count < 1) {
            return $this->newModel()->newCollection();
        }
        $instances = $this->newModel()->newCollection(array_map(function () use ($parent) {
            return $this->makeInstance($parent);
        }, range(1, $this->count)));
        $this->callAfterMaking(new Collection($instances->all()));

        return $instances;
    }

    public function makeMany(iterable|int|null $records = null)
    {
        $records ??= ($this->count ?? 1);
        $this->count = null;
        if (self::isNumber_($records)) {
            $records = array_fill(0, $records, []);
        }

        return new EloquentCollection((new Collection($records))->map(function ($record) {
            return $this->state($record)->make();
        })->all());
    }

    public function insert(array $attributes = [], ?Model $parent = null): void { \TlaPhp\unsupported('insert() of a factory is not modelled: use create()'); }

    protected function makeInstance(?Model $parent)
    {
        return Model::unguarded(function () use ($parent) {
            return $this->newModel($this->getExpandedAttributes($parent));
        });
    }

    protected function getExpandedAttributes(?Model $parent) { return $this->expandAttributes($this->getRawAttributes($parent)); }

    protected function getRawAttributes(?Model $parent)
    {
        $states = $this->for->isEmpty() ? $this->states : new Collection(array_merge([function () {
            return $this->parentResolvers();
        }], $this->states->all()));

        return $states->reduce(function ($carry, $state) use ($parent) {
            if ($state instanceof \Closure) {
                $state = $state->bindTo($this);
            }

            return array_merge($carry, $state($carry, $parent));
        }, $this->definition());
    }

    protected function parentResolvers()
    {
        return $this->for->map(fn (BelongsToRelationship $for) => $for->recycle($this->recycle)->attributesFor($this->newModel()))->collapse()->all();
    }

    protected function expandAttributes(array $definition)
    {
        return (new Collection($definition))
            ->map($evaluateRelations = function ($attribute, $key) {
                if (!$this->expandRelationships && $attribute instanceof self) {
                    $attribute = null;
                } elseif ($attribute instanceof self && array_intersect([$attribute->modelName(), $key], $this->excludeRelationships)) {
                    $attribute = null;
                } elseif ($attribute instanceof self) {
                    $attribute = $this->getRandomRecycledModel($attribute->modelName())?->getKey()
                        ?? $attribute->recycle($this->recycle)->create()->getKey();
                } elseif ($attribute instanceof Model) {
                    $attribute = $attribute->getKey();
                }

                return $attribute;
            })
            ->map(function ($attribute, $key) use (&$definition, $evaluateRelations) {
                if (is_callable($attribute) && !is_string($attribute) && !is_array($attribute)) {
                    $attribute = $attribute($definition);
                }
                $attribute = $evaluateRelations($attribute, $key);
                $definition[$key] = $attribute;

                return $attribute;
            })
            ->all();
    }

    public function state($state) { return $this->newInstance(['states' => $this->states->concat([is_callable($state) ? $state : fn () => $state])]); }
    public function prependState($state) { return $this->newInstance(['states' => $this->states->prepend(is_callable($state) ? $state : fn () => $state)]); }
    public function set($key, $value) { return $this->state([$key => $value]); }
    public function sequence(...$sequence) { return $this->state(new Sequence(...$sequence)); }
    public function forEachSequence(...$sequence) { return $this->state(new Sequence(...$sequence))->count(count($sequence)); }
    public function crossJoinSequence(...$sequence) { return $this->state(new CrossJoinSequence(...$sequence)); }

    public function has(self $factory, $relationship = null)
    {
        return $this->newInstance(['has' => $this->has->concat([new Relationship($factory, $relationship ?? $this->guessRelationship($factory->modelName()))])]);
    }

    protected function guessRelationship(string $related)
    {
        $guess = Str::camel(Str::plural(class_basename($related)));

        return method_exists($this->modelName(), $guess) ? $guess : Str::singular($guess);
    }

    public function hasAttached($factory, $pivot = [], $relationship = null)
    {
        if (is_array($pivot) && $pivot !== [] && array_is_list($pivot) && array_all($pivot, fn ($p) => is_array($p))) {
            $factory = $factory instanceof Factory && $factory->count === null ? $factory->count(count($pivot)) : $factory;
            $pivot = new Sequence(...$pivot);
        }

        return $this->newInstance(['has' => $this->has->concat([new BelongsToManyRelationship($factory, $pivot, $relationship ?? Str::camel(Str::plural(class_basename($factory instanceof Factory ? $factory->modelName() : Collection::wrap($factory)->first()))))])]);
    }

    public function for($factory, $relationship = null)
    {
        return $this->newInstance(['for' => $this->for->concat([new BelongsToRelationship($factory, $relationship ?? Str::camel(class_basename($factory instanceof Factory ? $factory->modelName() : $factory)))])]);
    }

    public function recycle($model)
    {
        return $this->newInstance(['recycle' => $this->recycle->flatten()->merge(Collection::wrap($model instanceof Model ? func_get_args() : $model)->flatten())->groupBy(fn ($model) => $model::class)]);
    }

    public function getRandomRecycledModel($modelClassName)
    {
        $recycled = $this->recycle->get($modelClassName);

        return $recycled === null ? null : $recycled->values()->get(hexdec(substr(\TlaPhp\token(), 0, 6)) % $recycled->count());
    }

    public function afterMaking(\Closure $callback) { return $this->newInstance(['afterMaking' => $this->afterMaking->concat([$callback])]); }
    public function afterCreating(\Closure $callback) { return $this->newInstance(['afterCreating' => $this->afterCreating->concat([$callback])]); }
    public function withoutAfterMaking() { return $this->newInstance(['afterMaking' => new Collection()]); }
    public function withoutAfterCreating() { return $this->newInstance(['afterCreating' => new Collection()]); }

    protected function callAfterMaking(Collection $instances)
    {
        $instances->each(function ($model): void {
            $this->afterMaking->each(function ($callback) use ($model): void {
                $callback($model);
            });
        });
    }

    protected function callAfterCreating(Collection $instances, ?Model $parent = null)
    {
        $instances->each(function ($model) use ($parent): void {
            $this->afterCreating->each(function ($callback) use ($model, $parent): void {
                $callback($model, $parent);
            });
        });
    }

    public function count(?int $count) { return $this->newInstance(['count' => $count]); }
    public function withoutParents($parents = []) { return $this->newInstance(!$parents ? ['expandRelationships' => false] : ['excludeRelationships' => $parents]); }
    public function getConnectionName() { return $this->connection instanceof \UnitEnum ? ($this->connection->value ?? $this->connection->name) : $this->connection; }
    public function connection($connection) { return $this->newInstance(['connection' => $connection]); }
    public function when($value = null, ?callable $callback = null, ?callable $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $value ? ($callback($this, $value) ?? $this) : ($default === null ? $this : ($default($this, $value) ?? $this)); }
    public function unless($value = null, ?callable $callback = null, ?callable $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $this->when(!$value, $callback, $default); }

    protected function newInstance(array $arguments = [])
    {
        return new static(...array_values(array_merge([
            'count' => $this->count,
            'states' => $this->states,
            'has' => $this->has,
            'for' => $this->for,
            'afterMaking' => $this->afterMaking,
            'afterCreating' => $this->afterCreating,
            'connection' => $this->connection,
            'recycle' => $this->recycle,
            'expandRelationships' => $this->expandRelationships,
            'excludeRelationships' => $this->excludeRelationships,
        ], $arguments)));
    }

    public function newModel(array $attributes = [])
    {
        $model = $this->modelName();

        return new $model($attributes);
    }

    public function modelName()
    {
        foreach (\TlaPhp\attributes(static::class) as [$name, $arguments]) {
            if ($name === 'Illuminate\\Database\\Eloquent\\Factories\\Attributes\\UseModel') {
                return $arguments[0] ?? $arguments['class'];
            }
        }
        if ($this->model !== null) {
            return $this->model;
        }
        $resolver = static::$modelNameResolvers[static::class] ?? static::$modelNameResolvers[self::class] ?? static::$modelNameResolver ?? function (self $factory) {
            $namespacedFactoryBasename = Str::replaceLast('Factory', '', Str::replaceFirst(static::$namespace, '', $factory::class));
            $factoryBasename = Str::replaceLast('Factory', '', class_basename($factory));
            $appNamespace = static::appNamespace();

            return class_exists($appNamespace . 'Models\\' . $namespacedFactoryBasename) ? $appNamespace . 'Models\\' . $namespacedFactoryBasename : $appNamespace . $factoryBasename;
        };

        return $resolver($this);
    }

    public static function guessModelNamesUsing(callable $callback) { static::$modelNameResolvers[static::class] = $callback; }
    public static function useNamespace(string $namespace) { static::$namespace = $namespace; }
    public static function factoryForModel(string $modelName) { $factory = static::resolveFactoryName($modelName); return $factory::new(); }
    public static function guessFactoryNamesUsing(callable $callback) { static::$factoryNameResolver = $callback; }
    public static function expandRelationshipsByDefault() { static::$expandRelationshipsByDefault = true; }
    public static function dontExpandRelationshipsByDefault() { static::$expandRelationshipsByDefault = false; }

    protected function withFaker() { return app(\Faker\Generator::class); }

    public static function resolveFactoryName(string $modelName)
    {
        $resolver = static::$factoryNameResolver ?? function (string $modelName): string {
            $appNamespace = static::appNamespace();
            $modelName = Str::startsWith($modelName, $appNamespace . 'Models\\') ? Str::after($modelName, $appNamespace . 'Models\\') : Str::after($modelName, $appNamespace);

            return static::$namespace . $modelName . 'Factory';
        };

        return $resolver($modelName);
    }

    protected static function appNamespace() { return 'App\\'; }

    public static function flushState()
    {
        static::$modelNameResolver = null;
        static::$modelNameResolvers = [];
        static::$factoryNameResolver = null;
        static::$namespace = 'Database\\Factories\\';
        static::$expandRelationshipsByDefault = true;
    }

    public function __call($method, $parameters)
    {
        if ($method === 'trashed' && $this->newModel()->softDeletes_()) {
            return $this->state([$this->newModel()->getDeletedAtColumn() => $parameters[0] ?? \Illuminate\Support\Carbon::now()->subDay()]);
        }
        if (!Str::startsWith($method, ['for', 'has'])) {
            throw new \BadMethodCallException(sprintf('Call to undefined method %s::%s()', static::class, $method));
        }
        $relationship = Str::camel(Str::substr($method, 3));
        $relatedModel = get_class($this->newModel()->{$relationship}()->getRelated());
        if (method_exists($relatedModel, 'newFactory')) {
            $factory = $relatedModel::newFactory() ?? static::factoryForModel($relatedModel);
        } else {
            $factory = static::factoryForModel($relatedModel);
        }
        if (str_starts_with($method, 'for')) {
            return $this->for($factory->state($parameters[0] ?? []), $relationship);
        }
        if (count($parameters) > 1 && array_all($parameters, fn ($p) => is_array($p))) {
            return $this->has($factory->forEachSequence(...$parameters), $relationship);
        }

        $first = $parameters[0] ?? null;

        return $this->has(
            $factory->count(is_int($first) || is_float($first) || (is_string($first) && is_numeric($first)) ? $first : 1)->state((is_callable($parameters[0] ?? null) || is_array($parameters[0] ?? null)) ? $parameters[0] : ($parameters[1] ?? [])),
            $relationship
        );
    }
}

class Sequence implements \Countable
{
    protected $sequence;
    public $count;
    public $index = 0;

    public function __construct(...$sequence)
    {
        $this->sequence = $sequence;
        $this->count = count($sequence);
    }

    public function count(): int { return $this->count; }

    public function __invoke($attributes = [], $parent = null)
    {
        $value = value($this->sequence[$this->index % $this->count], $this, $attributes, $parent);
        $this->index = $this->index + 1;

        return $value;
    }
}

class CrossJoinSequence extends Sequence
{
    public function __construct(...$sequences)
    {
        parent::__construct(...array_map(fn ($a) => array_merge(...$a), \Illuminate\Support\Arr::crossJoin(...$sequences)));
    }
}

class Relationship
{
    protected $factory;
    protected $relationship;

    public function __construct(Factory $factory, $relationship)
    {
        $this->factory = $factory;
        $this->relationship = $relationship;
    }

    public function createFor(Model $parent)
    {
        $relationship = $parent->{$this->relationship}();
        if ($relationship instanceof \Illuminate\Database\Eloquent\Relations\MorphMany || $relationship instanceof \Illuminate\Database\Eloquent\Relations\MorphOne) {
            $this->factory->state([
                $relationship->getMorphType() => $relationship->getMorphClass(),
                $relationship->getForeignKeyName() => $relationship->getParentKey(),
            ])->create([], $parent);
        } elseif ($relationship instanceof \Illuminate\Database\Eloquent\Relations\HasOneOrMany) {
            $this->factory->state([$relationship->getForeignKeyName() => $relationship->getParentKey()])->create([], $parent);
        } elseif ($relationship instanceof \Illuminate\Database\Eloquent\Relations\BelongsToMany) {
            $relationship->attach($this->factory->create([], $parent));
        }
    }

    public function recycle($recycle)
    {
        $relationship = clone $this;
        $relationship->factory = $this->factory->recycle($recycle);

        return $relationship;
    }
}

class BelongsToRelationship
{
    protected $resolved;
    protected $factory;
    protected $relationship;

    public function __construct($factory, $relationship)
    {
        $this->factory = $factory;
        $this->relationship = $relationship;
    }

    public function attributesFor(Model $model)
    {
        $relationship = $model->{$this->relationship}();

        return $relationship instanceof \Illuminate\Database\Eloquent\Relations\MorphTo ? [
            $relationship->getMorphType() => $this->factory instanceof Factory ? $this->factory->newModel()->getMorphClass() : $this->factory->getMorphClass(),
            $relationship->getForeignKeyName() => $this->resolver($relationship->getOwnerKeyName()),
        ] : [
            $relationship->getForeignKeyName() => $this->resolver($relationship->getOwnerKeyName()),
        ];
    }

    protected function resolver($key)
    {
        return function () use ($key) {
            if (!$this->resolved) {
                $instance = $this->factory instanceof Factory
                    ? ($this->factory->getRandomRecycledModel($this->factory->modelName()) ?? $this->factory->create())
                    : $this->factory;

                return $this->resolved = $key ? $instance->{$key} : $instance->getKey();
            }

            return $this->resolved;
        };
    }

    public function recycle($recycle)
    {
        if ($this->factory instanceof Factory) {
            $this->factory = $this->factory->recycle($recycle);
        }

        return $this;
    }
}

class BelongsToManyRelationship
{
    protected $factory;
    protected $pivot;
    protected $relationship;

    public function __construct($factory, $pivot, $relationship)
    {
        $this->factory = $factory;
        $this->pivot = $pivot;
        $this->relationship = $relationship;
    }

    public function createFor(Model $model)
    {
        $factoryInstance = $this->factory instanceof Factory;
        Collection::wrap($factoryInstance ? $this->factory->create([], $model) : $this->factory)->each(function ($attachable) use ($model): void {
            $model->{$this->relationship}()->attach($attachable, is_callable($this->pivot) ? call_user_func($this->pivot, $model) : $this->pivot);
        });
    }

    public function recycle($recycle)
    {
        $relationship = clone $this;
        if ($this->factory instanceof Factory) {
            $relationship->factory = $this->factory->recycle($recycle);
        }

        return $relationship;
    }
}
}

namespace Faker {

class Factory
{
    public static function create($locale = 'en_US') { return app(Generator::class); }
}

/**
 * Faker makes random data. Here the values are made up from the tokens of the process: the same in every run, different in every call and
 * in every process. Only their shape is like those of Faker. A scenario that needs a value says it in state([...]).
 */
class Generator
{
    const IS_SHARED = true;
    const FIRST_NAMES = ['Alice', 'Bruno', 'Carla', 'Diego', 'Elena', 'Felix', 'Gita', 'Hugo', 'Irene', 'Jonas', 'Karen', 'Lucas', 'Maria', 'Nadia', 'Omar', 'Paula', 'Quinn', 'Rita', 'Sofia', 'Tomas'];
    const LAST_NAMES = ['Adams', 'Barros', 'Chen', 'Dubois', 'Evans', 'Fischer', 'Garcia', 'Hughes', 'Ito', 'Jones', 'Kovac', 'Lopez', 'Meyer', 'Novak', 'Olsen', 'Pereira', 'Quist', 'Rossi', 'Silva', 'Tanaka'];
    const WORDS = ['alpha', 'bravo', 'cargo', 'delta', 'ember', 'fable', 'grove', 'harbor', 'ivory', 'jungle', 'kernel', 'lantern', 'meadow', 'nebula', 'orchid', 'prairie', 'quartz', 'river', 'summit', 'timber', 'union', 'velvet', 'willow', 'xenon', 'yonder', 'zephyr', 'amber', 'breeze', 'copper', 'dune', 'echo', 'flint', 'glacier', 'horizon', 'island', 'juniper', 'koala', 'lagoon', 'marble', 'nectar'];
    const CITIES = ['Springfield', 'Riverton', 'Lakeside', 'Fairview', 'Georgetown', 'Franklin', 'Clinton', 'Madison'];
    const COMPANIES = ['Acme', 'Globex', 'Initech', 'Umbrella', 'Hooli', 'Stark', 'Wayne', 'Wonka'];
    private ?UniqueGenerator $unique = null;
    private bool $isNoted = false;

    /** @internal */
    public function pick_(int $size): int
    {
        if (!$this->isNoted) {
            $this->isNoted = true;
            \TlaPhp\note('Faker makes up its values here from tokens: they are the same in every run and differ in every call and process. Faker gives random ones.');
        }

        return $size <= 1 ? 0 : hexdec(substr(\TlaPhp\token(), 0, 12)) % $size;
    }
    private function of_(array $list) { return $list[$this->pick_(count($list))]; }
    private function hex_(int $length): string { return substr(\TlaPhp\token(), 0, $length); }

    public function seed($seed = null) { return $this; }
    public function unique($reset = false, $maxRetries = 10000) { return $reset || $this->unique === null ? $this->unique = new UniqueGenerator($this, $maxRetries) : $this->unique; }
    public function optional($weight = 0.5, $default = null) { return new OptionalGenerator($this, $weight, $default); }
    public function valid($validator = null, $maxRetries = 10000) { \TlaPhp\unsupported('valid() of Faker is not modelled'); }

    public function __get($formatter) { return $this->{$formatter}(); }
    public function __call($formatter, $arguments) { \TlaPhp\unsupported("The Faker formatter {$formatter}() is not modelled: give the value in state([...]), or write it in the factory"); }

    public function randomDigit() { return $this->pick_(10); }
    public function randomDigitNotNull() { return 1 + $this->pick_(9); }
    public function randomDigitNot($except) { $digit = $this->randomDigit(); return $digit === $except ? ($digit + 1) % 10 : $digit; }
    public function randomNumber($nbDigits = null, $strict = false)
    {
        $nbDigits ??= $this->randomDigitNotNull();
        $max = 10 ** $nbDigits - 1;
        if ($max > 2147483647) {
            \TlaPhp\unsupported('randomNumber() with more than 9 digits is not modelled');
        }

        return $strict ? 10 ** ($nbDigits - 1) + $this->pick_($max - 10 ** ($nbDigits - 1) + 1) : $this->pick_($max + 1);
    }
    public function numberBetween($int1 = 0, $int2 = 2147483647)
    {
        [$min, $max] = $int1 < $int2 ? [$int1, $int2] : [$int2, $int1];

        return $min + $this->pick_($max - $min + 1);
    }
    public function randomFloat($nbMaxDecimals = null, $min = 0, $max = null)
    {
        $max ??= $this->randomNumber();
        [$min, $max] = $min > $max ? [$max, $min] : [$min, $max];
        $value = $min + ($max - $min) * ($this->pick_(1000001) / 1000000);

        return $nbMaxDecimals === null ? $value : round($value, $nbMaxDecimals);
    }
    public function boolean($chanceOfGettingTrue = 50) { return $this->pick_(100) < $chanceOfGettingTrue; }
    public function randomElement($array = ['a', 'b', 'c'])
    {
        $array = $array instanceof \Illuminate\Support\Collection ? $array->all() : $array;

        return $array === [] ? null : array_values($array)[$this->pick_(count($array))];
    }
    public function randomElements($array = ['a', 'b', 'c'], $count = 1, $allowDuplicates = false)
    {
        $array = array_values($array instanceof \Illuminate\Support\Collection ? $array->all() : $array);
        if (!$allowDuplicates && $count > count($array)) {
            throw new \LengthException(sprintf('Cannot get %d elements, only %d in array', $count, count($array)));
        }
        $found = [];
        while (count($found) < $count) {
            $at = $this->pick_(count($array));
            if ($allowDuplicates || !array_key_exists($at, $found)) {
                $found[$at] = $array[$at];
            }
        }

        return array_values($found);
    }
    public function numerify($string = '###') { return preg_replace_callback('/[#%]/', fn ($match) => $match[0] === '%' ? $this->randomDigitNotNull() : $this->randomDigit(), $string); }
    public function lexify($string = '????') { return preg_replace_callback('/\?/', fn () => chr(97 + $this->pick_(26)), $string); }
    public function bothify($string = '## ??') { return $this->lexify($this->numerify($string)); }

    public function firstName($gender = null) { return $this->of_(self::FIRST_NAMES); }
    public function firstNameMale() { return $this->firstName(); }
    public function firstNameFemale() { return $this->firstName(); }
    public function lastName() { return $this->of_(self::LAST_NAMES); }
    public function title($gender = null) { return $this->of_(['Mr.', 'Mrs.', 'Ms.', 'Dr.']); }
    public function name($gender = null) { return $this->firstName() . ' ' . $this->lastName(); }
    public function userName() { return strtolower($this->firstName() . '.' . $this->lastName()) . $this->hex_(4); }
    public function email() { return $this->userName() . '@' . $this->domainName(); }
    public function safeEmail() { return $this->userName() . '@example.' . $this->of_(['org', 'com', 'net']); }
    public function freeEmail() { return $this->userName() . '@' . $this->of_(['gmail.com', 'yahoo.com', 'hotmail.com']); }
    public function companyEmail() { return $this->userName() . '@' . $this->domainName(); }
    public function domainName() { return $this->domainWord() . '.' . $this->of_(['com', 'net', 'org', 'info']); }
    public function domainWord() { return strtolower($this->of_(self::WORDS)) . $this->hex_(4); }
    public function url() { return 'https://www.' . $this->domainName() . '/' . $this->slug(2); }
    public function slug($nbWords = 6, $variableNbWords = true) { return implode('-', $this->words($nbWords)) . '-' . $this->hex_(4); }
    public function ipv4() { return $this->numberBetween(1, 254) . '.' . $this->numberBetween(0, 255) . '.' . $this->numberBetween(0, 255) . '.' . $this->numberBetween(1, 254); }
    public function password($minLength = 6, $maxLength = 20) { return substr($this->hex_(32), 0, max($minLength, 12)); }
    public function uuid() { $hex = \TlaPhp\token(); return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12); }
    public function sha256() { return hash('sha256', \TlaPhp\token()); }
    public function md5() { return md5(\TlaPhp\token()); }
    public function hexColor() { return '#' . $this->hex_(6); }

    public function word() { return $this->of_(self::WORDS); }
    public function words($nb = 3, $asText = false)
    {
        $words = [];
        for ($i = 0; $i < $nb; $i++) {
            $words[] = $this->word();
        }

        return $asText ? implode(' ', $words) : $words;
    }
    public function sentence($nbWords = 6, $variableNbWords = true) { return ucfirst(implode(' ', $this->words($nbWords))) . '.'; }
    public function sentences($nb = 3, $asText = false)
    {
        $sentences = [];
        for ($i = 0; $i < $nb; $i++) {
            $sentences[] = $this->sentence();
        }

        return $asText ? implode(' ', $sentences) : $sentences;
    }
    public function paragraph($nbSentences = 3, $variableNbSentences = true) { return implode(' ', $this->sentences($nbSentences)); }
    public function paragraphs($nb = 3, $asText = false)
    {
        $paragraphs = [];
        for ($i = 0; $i < $nb; $i++) {
            $paragraphs[] = $this->paragraph();
        }

        return $asText ? implode("\n\n", $paragraphs) : $paragraphs;
    }
    public function text($maxNbChars = 200)
    {
        if ($maxNbChars < 5) {
            throw new \InvalidArgumentException('text() can only generate text of at least 5 characters');
        }
        $text = '';
        while (true) {
            $next = $this->sentence();
            if (strlen($text) + strlen($next) + 1 > $maxNbChars) {
                break;
            }
            $text .= ($text === '' ? '' : ' ') . $next;
        }

        return $text === '' ? substr($this->sentence(), 0, $maxNbChars - 1) . '.' : $text;
    }

    public function company() { return $this->of_(self::COMPANIES) . ' ' . $this->of_(['Inc', 'LLC', 'Group', 'and Sons']); }
    public function jobTitle() { return $this->of_(['Engineer', 'Designer', 'Analyst', 'Manager', 'Clerk']); }
    public function city() { return $this->of_(self::CITIES); }
    public function streetName() { return $this->of_(self::LAST_NAMES) . ' ' . $this->of_(['Street', 'Avenue', 'Road', 'Lane']); }
    public function buildingNumber() { return (string) $this->randomNumber(4); }
    public function streetAddress() { return $this->buildingNumber() . ' ' . $this->streetName(); }
    public function postcode() { return $this->numerify('#####'); }
    public function state() { return $this->of_(['Alabama', 'Colorado', 'Nevada', 'Ohio', 'Texas']); }
    public function country() { return $this->of_(['Brazil', 'Canada', 'France', 'Japan', 'Kenya']); }
    public function countryCode() { return $this->of_(['BR', 'CA', 'FR', 'JP', 'KE']); }
    public function address() { return $this->streetAddress() . ', ' . $this->city() . ', ' . $this->state() . ' ' . $this->postcode(); }
    public function phoneNumber() { return $this->numerify('###-###-####'); }
    public function latitude($min = -90, $max = 90) { return $this->randomFloat(6, $min, $max); }
    public function longitude($min = -180, $max = 180) { return $this->randomFloat(6, $min, $max); }
    public function currencyCode() { return $this->of_(['USD', 'EUR', 'BRL', 'JPY', 'GBP']); }
    public function locale() { return 'en_US'; }
    public function imageUrl($width = 640, $height = 480, $category = null, $randomize = true, $word = null, $gray = false, $format = 'png') { return "https://via.placeholder.com/{$width}x{$height}.{$format}/" . $this->hex_(6); }

    private function at_(int $timestamp): \DateTime { return (new \DateTime('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC')); }
    private static function timestamp_($when): int { return $when instanceof \DateTimeInterface ? $when->getTimestamp() : (is_numeric($when) ? (int) $when : strtotime($when)); }
    public function unixTime($max = 'now') { return $this->pick_(self::timestamp_($max) + 1); }
    public function dateTime($max = 'now', $timezone = null) { return $this->at_($this->unixTime($max)); }
    public function dateTimeAD($max = 'now', $timezone = null) { return $this->dateTime($max); }
    public function dateTimeBetween($startDate = '-30 years', $endDate = 'now', $timezone = null)
    {
        [$start, $end] = [self::timestamp_($startDate), self::timestamp_($endDate)];
        if ($start > $end) {
            throw new \InvalidArgumentException('Start date must be anterior to end date.');
        }

        return $this->at_($start + $this->pick_($end - $start + 1));
    }
    public function dateTimeThisYear($max = 'now', $timezone = null) { return $this->dateTimeBetween('first day of january this year', $max); }
    public function dateTimeThisMonth($max = 'now', $timezone = null) { return $this->dateTimeBetween('first day of this month', $max); }
    public function dateTimeThisDecade($max = 'now', $timezone = null) { return $this->dateTimeBetween('-10 years', $max); }
    public function date($format = 'Y-m-d', $max = 'now') { return $this->dateTime($max)->format($format); }
    public function time($format = 'H:i:s', $max = 'now') { return $this->dateTime($max)->format($format); }
    public function iso8601($max = 'now') { return $this->dateTime($max)->format(\DateTime::ISO8601); }
    public function year($max = 'now') { return $this->date('Y', $max); }
    public function month($max = 'now') { return $this->date('m', $max); }
    public function dayOfMonth($max = 'now') { return $this->date('d', $max); }
}

class UniqueGenerator
{
    protected $generator;
    protected $maxRetries;
    protected $uniques = [];

    public function __construct(Generator $generator, $maxRetries)
    {
        $this->generator = $generator;
        $this->maxRetries = $maxRetries;
    }

    public function __get($attribute) { return $this->__call($attribute, []); }

    public function __call($name, $arguments)
    {
        $this->uniques[$name] ??= [];
        // A range that has been used up gives no new value, however long it tries.
        if ($name === 'numberBetween' && count($this->uniques[$name]) >= abs(($arguments[1] ?? 2147483647) - ($arguments[0] ?? 0)) + 1) {
            throw new \OverflowException(sprintf('Maximum retries of %d reached without finding a unique value', $this->maxRetries));
        }
        $i = 0;
        do {
            $result = $this->generator->{$name}(...$arguments);
            ++$i;
            if ($i > $this->maxRetries) {
                throw new \OverflowException(sprintf('Maximum retries of %d reached without finding a unique value', $this->maxRetries));
            }
        } while (array_key_exists(serialize($result), $this->uniques[$name]));
        $this->uniques[$name][serialize($result)] = null;

        return $result;
    }
}

class OptionalGenerator
{
    protected $generator;
    protected $weight;
    protected $default;

    public function __construct($generator, $weight, $default = null)
    {
        $this->generator = $generator;
        $this->weight = $weight;
        $this->default = $default;
    }

    public function __get($attribute) { return $this->__call($attribute, []); }

    /** In a method of its own: a stand-in's internal methods are out of reach for __call(). */
    private function isWanted(): bool { return $this->generator->pick_(100) / 100 <= $this->weight; }

    public function __call($name, $arguments)
    {
        if ($this->isWanted()) {
            return $this->generator->{$name}(...$arguments);
        }

        return $this->default;
    }
}
}

namespace Illuminate\Database\Eloquent\Concerns {
trait HasUuids
{
    protected static function bootHasUuids() { static::creating(function ($model) { if ($model->getKey() === null) { $model->setAttribute($model->getKeyName(), (string) \Illuminate\Support\Str::uuid()); } }); }
    public function getIncrementing() { return false; }
    public function getKeyType() { return 'string'; }
}
trait HasUlids
{
    protected static function bootHasUlids() { static::creating(function ($model) { if ($model->getKey() === null) { $model->setAttribute($model->getKeyName(), (string) \Illuminate\Support\Str::ulid()); } }); }
    public function getIncrementing() { return false; }
    public function getKeyType() { return 'string'; }
}
}

namespace Illuminate\Database\Eloquent\Relations {

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

abstract class Relation extends Builder
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['start', 'newNested', 'forExistence', 'related', 'eagerLoad', 'none', 'eagerly', 'eagerQuery', 'constrain', 'attributesOfNew', 'shape', 'wrap', 'selection'];
    public static array $morphMap = [];
    protected Model $parent;

    public static function morphMap(?array $map = null, $merge = true) { self::$morphMap = [...self::$morphMap, ...($map ?? [])]; return self::$morphMap; }
    public static function enforceMorphMap(array $map, $merge = true) { return self::morphMap($map); }

    protected function start(Model $parent, Model $related): void
    {
        $this->parent = $parent;
        $query = $related->newQuery();
        $this->setModel($related);
        $this->scopes = $query->scopes;
        $this->eager = $query->eager;
    }
    protected function newNested(): Builder { $query = new Builder(); return $query->setModel($this->model); }
    public function getRelated() { return $this->model; }
    public function getParent() { return $this->parent; }
    abstract public function getResults();
    /** The query of the related rows of a row of $alias, for whereHas() and withCount(). */
    abstract public function forExistence(string $alias): Builder;
    protected function related(): Builder { return $this->model->newQuery(); }

    /** Loads a relation of many models with one query, as with() does. */
    public static function eagerLoad(array $models, string $name, ?\Closure $constraint): void
    {
        $models = array_values(array_filter($models));
        if ($models === []) {
            return;
        }
        [$name, $rest] = explode('.', $name, 2) + [1 => null];
        [$name, $columns] = explode(':', $name, 2) + [1 => null];
        $query = $models[0]->{$name}();
        if (!$models[0]->relationLoaded($name) || $rest === null) {
            $query->eagerly($models, $name, $rest === null ? $constraint : null, $columns);
        }
        if ($rest !== null) {
            $next = [];
            foreach ($models as $model) {
                $related = $model->getRelation($name);
                $next = [...$next, ...($related instanceof Model ? [$related] : ($related === null ? [] : $related->all()))];
            }
            self::eagerLoad($next, $rest, $constraint);
        }
    }
    /** The value of a relation nothing was found for. */
    protected function none(): mixed { return $this->model->newCollection(); }
    protected function eagerly(array $models, string $name, ?\Closure $constraint, ?string $columns): void { \TlaPhp\unsupported('with() of ' . $this::class . ' is not modelled'); }
    protected function eagerQuery(?\Closure $constraint, ?string $columns): Builder
    {
        $query = $this->related();
        if ($constraint !== null) {
            $constraint($query);
        }
        return $columns === null ? $query : $query->select(explode(',', $columns));
    }
}

abstract class HasOneOrMany extends Relation
{
    protected string $foreignKey;
    protected string $localKey;

    public function __construct(Model $parent, Model $related, string $foreignKey, string $localKey)
    {
        $this->start($parent, $related);
        $this->foreignKey = $foreignKey;
        $this->localKey = $localKey;
        $this->constrain($this);
        if ($parent->getAttribute($localKey) !== null) {
            $this->where($related->getTable() . '.' . $foreignKey, '=', $parent->getAttribute($localKey));
        } else {
            $this->whereRaw('0 = 1');
        }
    }
    /** What the rows of this relation have besides the key. */
    protected function constrain(Builder $query): void {}
    protected function attributesOfNew(): array { return [$this->foreignKey => $this->parent->getAttribute($this->localKey)]; }
    public function getForeignKeyName() { return $this->foreignKey; }
    public function getLocalKeyName() { return $this->localKey; }
    public function getParentKey() { return $this->parent->getAttribute($this->localKey); }
    public function forExistence(string $alias): Builder
    {
        $query = $this->related()->whereColumn($this->model->getTable() . '.' . $this->foreignKey, '=', "{$alias}.{$this->localKey}");
        $this->constrain($query);
        return $query;
    }
    protected function eagerly(array $models, string $name, ?\Closure $constraint, ?string $columns): void
    {
        $query = $this->eagerQuery($constraint, $columns)->whereIn($this->foreignKey, array_values(array_unique(array_map(fn ($model) => $model->getAttribute($this->localKey), $models))));
        $this->constrain($query);
        $found = $query->get();
        foreach ($models as $model) {
            $own = $found->filter(fn ($related) => $related->getAttribute($this->foreignKey) == $model->getAttribute($this->localKey))->values();
            $model->setRelation($name, $this->shape($own));
        }
    }
    protected function shape($found): mixed { return $found; }
    public function newModelInstance($attributes = []): Model { return parent::newModelInstance($attributes)->forceFill($this->attributesOfNew()); }
    public function save(Model $model) { $model->forceFill($this->attributesOfNew())->save(); return $model; }
    public function saveMany($models) { foreach ($models as $model) { $this->save($model); } return $models; }
    public function createMany(iterable $records) { $made = []; foreach ($records as $record) { $made[] = $this->create($record); } return $this->model->newCollection($made); }
}
class HasMany extends HasOneOrMany
{
    public function getResults() { return $this->get(); }
}
class HasOne extends HasOneOrMany
{
    protected $default = null;
    public function withDefault($callback = true) { $this->default = $callback; return $this; }
    public function latestOfMany($column = 'id') { return $this->orderBy($column, 'desc'); }
    public function oldestOfMany($column = 'id') { return $this->orderBy($column); }
    public function getResults() { return $this->first() ?? $this->none(); }
    protected function none(): mixed { return $this->default === null ? null : $this->newModelInstance(is_array($this->default) ? $this->default : []); }
    protected function shape($found): mixed { return $found->first() ?? $this->none(); }
}
class MorphMany extends HasMany
{
    protected string $typeKey;
    public function __construct(Model $parent, Model $related, string $type, string $id, string $localKey) { $this->typeKey = $type; parent::__construct($parent, $related, $id, $localKey); }
    protected function constrain(Builder $query): void { $query->where($this->typeKey, '=', $this->parent->getMorphClass()); }
    protected function attributesOfNew(): array { return [...parent::attributesOfNew(), $this->typeKey => $this->parent->getMorphClass()]; }
    public function getMorphType() { return $this->typeKey; }
    public function getMorphClass() { return $this->parent->getMorphClass(); }
}
class MorphOne extends HasOne
{
    protected string $typeKey;
    public function __construct(Model $parent, Model $related, string $type, string $id, string $localKey) { $this->typeKey = $type; parent::__construct($parent, $related, $id, $localKey); }
    protected function constrain(Builder $query): void { $query->where($this->typeKey, '=', $this->parent->getMorphClass()); }
    protected function attributesOfNew(): array { return [...parent::attributesOfNew(), $this->typeKey => $this->parent->getMorphClass()]; }
    public function getMorphType() { return $this->typeKey; }
    public function getMorphClass() { return $this->parent->getMorphClass(); }
}
class MorphTo extends Relation
{
    private string $typeKey;
    private string $idKey;
    public function __construct(Model $parent, string $type, string $id)
    {
        [$this->typeKey, $this->idKey] = [$type, $id];
        $class = $parent->getAttribute($type);
        $class = self::$morphMap[$class] ?? $class;
        $this->start($parent, $class === null ? $parent : new $class());
        $this->whereKey($parent->getAttribute($id));
    }
    public function getResults() { return $this->parent->getAttribute($this->typeKey) === null ? null : $this->first(); }
    public function getMorphType() { return $this->typeKey; }
    public function getForeignKeyName() { return $this->idKey; }
    public function getOwnerKeyName() { return $this->model->getKeyName(); }
    public function forExistence(string $alias): Builder { \TlaPhp\unsupported('whereHas() of a morphTo relation is not modelled'); }
    protected function eagerly(array $models, string $name, ?\Closure $constraint, ?string $columns): void { foreach ($models as $model) { $model->setRelation($name, $model->{$name}()->getResults()); } }
    public function associate($model) { $this->parent->setAttribute($this->idKey, $model->getKey()); $this->parent->setAttribute($this->typeKey, $model->getMorphClass()); return $this->parent; }
}
class BelongsTo extends Relation
{
    private string $foreignKey;
    private string $ownerKey;
    private string $name;
    private $default = null;

    public function __construct(Model $child, Model $related, string $foreignKey, string $ownerKey, string $name)
    {
        $this->start($child, $related);
        [$this->foreignKey, $this->ownerKey, $this->name] = [$foreignKey, $ownerKey, $name];
        $this->where($related->getTable() . '.' . $ownerKey, '=', $child->getAttribute($foreignKey));
    }
    public function getForeignKeyName() { return $this->foreignKey; }
    public function getOwnerKeyName() { return $this->ownerKey; }
    public function withDefault($callback = true) { $this->default = $callback; return $this; }
    protected function none(): mixed { return $this->default === null ? null : $this->newModelInstance(is_array($this->default) ? $this->default : []); }
    public function getResults() { return ($this->parent->getAttribute($this->foreignKey) === null ? null : $this->first()) ?? $this->none(); }
    public function forExistence(string $alias): Builder { return $this->related()->whereColumn($this->model->getTable() . '.' . $this->ownerKey, '=', "{$alias}.{$this->foreignKey}"); }
    protected function eagerly(array $models, string $name, ?\Closure $constraint, ?string $columns): void
    {
        $keys = array_values(array_unique(array_filter(array_map(fn ($model) => $model->getAttribute($this->foreignKey), $models), fn ($key) => $key !== null)));
        $found = $keys === [] ? $this->model->newCollection() : $this->eagerQuery($constraint, $columns)->whereIn($this->ownerKey, $keys)->get();
        foreach ($models as $model) {
            $model->setRelation($name, $found->first(fn ($related) => $related->getAttribute($this->ownerKey) == $model->getAttribute($this->foreignKey)) ?? $this->none());
        }
    }
    public function associate($model)
    {
        $this->parent->setAttribute($this->foreignKey, $model instanceof Model ? $model->getAttribute($this->ownerKey) : $model);
        $model instanceof Model ? $this->parent->setRelation($this->name, $model) : $this->parent->unsetRelation($this->name);
        return $this->parent;
    }
    public function dissociate() { $this->parent->setAttribute($this->foreignKey, null); return $this->parent->setRelation($this->name, null); }
}
class HasManyThrough extends Relation
{
    private Model $through;
    private array $keys;
    public function __construct(Model $parent, Model $related, Model $through, string $firstKey, string $secondKey, string $localKey, string $secondLocalKey)
    {
        $this->start($parent, $related);
        [$this->through, $this->keys] = [$through, [$firstKey, $secondKey, $localKey, $secondLocalKey]];
        $this->select($related->getTable() . '.*')->join($through->getTable(), $through->getTable() . ".{$secondLocalKey}", '=', $related->getTable() . ".{$secondKey}")->where($through->getTable() . ".{$firstKey}", '=', $parent->getAttribute($localKey));
    }
    public function getResults() { return $this->get(); }
    public function forExistence(string $alias): Builder { return $this->related()->join($this->through->getTable(), $this->through->getTable() . ".{$this->keys[3]}", '=', $this->model->getTable() . ".{$this->keys[1]}")->whereColumn($this->through->getTable() . ".{$this->keys[0]}", '=', "{$alias}.{$this->keys[2]}"); }
}
class Pivot extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    public $incrementing = false;
}
class BelongsToMany extends Relation
{
    private string $pivotTable;
    private array $keys;
    private array $pivotColumns = [];
    private bool $hasTimes = false;
    private string $accessor = 'pivot';

    public function __construct(Model $parent, Model $related, string $table, string $foreignPivotKey, string $relatedPivotKey, string $parentKey, string $relatedKey)
    {
        $this->start($parent, $related);
        $this->pivotTable = $table;
        $this->keys = [$foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey];
        $this->join($table, "{$table}.{$relatedPivotKey}", '=', $related->getTable() . ".{$relatedKey}")->where("{$table}.{$foreignPivotKey}", '=', $parent->getAttribute($parentKey));
    }
    public function withPivot($columns) { $this->pivotColumns = [...$this->pivotColumns, ...(is_array($columns) ? $columns : func_get_args())]; return $this; }
    public function withTimestamps($createdAt = null, $updatedAt = null) { $this->hasTimes = true; return $this->withPivot(['created_at', 'updated_at']); }
    public function as($accessor) { $this->accessor = $accessor; return $this; }
    public function using($class) { \TlaPhp\unsupported('A pivot class is not modelled'); }
    public function wherePivot($column, $operator = null, $value = null, $boolean = 'and') { return func_num_args() === 2 ? $this->where("{$this->pivotTable}.{$column}", '=', $operator) : $this->where("{$this->pivotTable}.{$column}", $operator, $value, $boolean); }
    private function pivotSelection(): array
    {
        $columns = [[['*', $this->model->getTable()], null]];
        foreach ([$this->keys[0], $this->keys[1], ...$this->pivotColumns] as $column) {
            $columns[] = [['col', "{$this->pivotTable}.{$column}"], "pivot_{$column}"];
        }
        return $columns;
    }
    protected function wrap(array $rows): \Illuminate\Support\Collection
    {
        $models = parent::wrap($rows);
        foreach ($models as $model) {
            $pivot = [];
            foreach ($model->getAttributes() as $key => $value) {
                if (str_starts_with($key, 'pivot_')) {
                    $pivot[substr($key, 6)] = $value;
                }
            }
            $model->setRawAttributes(array_filter($model->getAttributes(), fn ($key) => !str_starts_with($key, 'pivot_'), ARRAY_FILTER_USE_KEY), true);
            $model->setRelation($this->accessor, (new Pivot())->setRawAttributes($pivot, true)->setTable($this->pivotTable));
        }
        return $models;
    }
    protected function selection($columns): ?array { return $columns === ['*'] && $this->selected === null ? $this->pivotSelection() : parent::selection($columns); }
    public function getResults() { return $this->get(); }
    public function forExistence(string $alias): Builder { return $this->related()->join($this->pivotTable, "{$this->pivotTable}.{$this->keys[1]}", '=', $this->model->getTable() . ".{$this->keys[3]}")->whereColumn("{$this->pivotTable}.{$this->keys[0]}", '=', "{$alias}.{$this->keys[2]}"); }
    protected function eagerly(array $models, string $name, ?\Closure $constraint, ?string $columns): void
    {
        $query = $models[0]->{$name}();
        $query->condition = null;
        $query->whereIn("{$this->pivotTable}.{$this->keys[0]}", array_map(fn ($model) => $model->getAttribute($this->keys[2]), $models));
        if ($constraint !== null) {
            $constraint($query);
        }
        $found = $query->get();
        foreach ($models as $model) {
            $model->setRelation($name, $found->filter(fn ($related) => $related->getRelation($this->accessor)->getAttribute($this->keys[0]) == $model->getAttribute($this->keys[2]))->values());
        }
    }

    private function pivot(): \Illuminate\Database\Query\Builder { return (new Connection())->table($this->pivotTable)->where($this->keys[0], '=', $this->parent->getAttribute($this->keys[2])); }
    private function parse($ids, array $attributes = []): array
    {
        $ids = $ids instanceof Model ? [$ids->getAttribute($this->keys[3])] : ($ids instanceof \Illuminate\Database\Eloquent\Collection ? $ids->modelKeys() : ($ids instanceof \Illuminate\Support\Collection ? $ids->all() : $ids));
        $parsed = [];
        foreach (is_array($ids) ? $ids : [$ids] as $key => $value) {
            [$id, $extra] = is_array($value) ? [$key, $value] : [$value, []];
            $parsed[$id] = [...$attributes, ...$extra];
        }
        return $parsed;
    }
    public function attach($ids, array $attributes = [], $touch = true)
    {
        $times = $this->hasTimes ? ['created_at' => now(), 'updated_at' => now()] : [];
        $rows = [];
        foreach ($this->parse($ids, $attributes) as $id => $extra) {
            $rows[] = [$this->keys[0] => $this->parent->getAttribute($this->keys[2]), $this->keys[1] => $id, ...$extra, ...$times];
        }
        (new Connection())->table($this->pivotTable)->insert($rows);
    }
    public function detach($ids = null, $touch = true) { return $ids === null ? $this->pivot()->delete() : $this->pivot()->whereIn($this->keys[1], array_keys($this->parse($ids)))->delete(); }
    public function sync($ids, $detaching = true)
    {
        $wanted = $this->parse($ids);
        $current = $this->pivot()->pluck($this->keys[1])->all();
        $changes = ['attached' => [], 'detached' => [], 'updated' => []];
        $gone = array_diff($current, array_keys($wanted));
        if ($detaching && $gone !== []) {
            $this->detach($gone);
            $changes['detached'] = $gone;
        }
        foreach ($wanted as $id => $attributes) {
            if (!in_array($id, $current)) {
                $this->attach($id, $attributes);
                $changes['attached'][] = $id;
            } elseif ($attributes !== [] && $this->updateExistingPivot($id, $attributes)) {
                $changes['updated'][] = $id;
            }
        }
        return $changes;
    }
    public function syncWithoutDetaching($ids) { return $this->sync($ids, false); }
    public function toggle($ids, $touch = true)
    {
        $records = $this->parse($ids);
        $detached = array_values(array_intersect($this->pivot()->pluck($this->keys[1])->all(), array_keys($records)));
        if ($detached !== []) {
            $this->detach($detached);
        }
        $attached = array_diff_key($records, array_flip($detached));
        if ($attached !== []) {
            $this->attach($attached);
        }
        return ['attached' => array_keys($attached), 'detached' => $detached];
    }
    public function updateExistingPivot($id, array $attributes, $touch = true) { return $this->pivot()->where($this->keys[1], '=', $id)->update([...$attributes, ...($this->hasTimes ? ['updated_at' => now()] : [])]); }
    public function save(Model $model, array $pivotAttributes = []) { $model->save(); $this->attach($model, $pivotAttributes); return $model; }
    public function create(array $attributes = [], array $joining = []) { $model = $this->model->newInstance($attributes); $model->save(); $this->attach($model, $joining); return $model; }
}
}

namespace Illuminate\Pagination {
/** The addresses of the pages are not modelled. */
abstract class AbstractPaginator implements \IteratorAggregate, \Countable, \ArrayAccess
{
    protected $items;
    protected int $perPage;
    protected int $page;
    /** The page that the request of this process asks for, or the first. */
    public static function resolveCurrentPage($pageName = 'page', $default = 1)
    {
        $page = \TlaPhp\Php\Container::get()->isGiven(\Illuminate\Http\Request::class) ? app(\Illuminate\Http\Request::class)->input($pageName) : null;
        return filter_var($page, FILTER_VALIDATE_INT) !== false && (int) $page >= 1 ? (int) $page : 1;
    }
    protected function start_($items, $perPage, $currentPage): void
    {
        $page = $currentPage ?: static::resolveCurrentPage();
        $this->perPage = (int) $perPage;
        $this->page = filter_var($page, FILTER_VALIDATE_INT) !== false && $page >= 1 ? (int) $page : 1;
        $this->items = $items instanceof \Illuminate\Support\Collection ? $items : new \Illuminate\Support\Collection($items);
    }
    abstract public function hasMorePages();
    public function items() { return $this->items->all(); }
    public function getCollection() { return $this->items; }
    public function setCollection(\Illuminate\Support\Collection $collection) { $this->items = $collection; return $this; }
    public function through(callable $callback) { $this->items->transform($callback); return $this; }
    public function firstItem() { return count($this->items) > 0 ? ($this->page - 1) * $this->perPage + 1 : null; }
    public function lastItem() { return count($this->items) > 0 ? $this->firstItem() + $this->count() - 1 : null; }
    public function perPage() { return $this->perPage; }
    public function currentPage() { return $this->page; }
    public function onFirstPage() { return $this->page <= 1; }
    public function onLastPage() { return !$this->hasMorePages(); }
    public function hasPages() { return $this->page !== 1 || $this->hasMorePages(); }
    public function isEmpty() { return $this->items->isEmpty(); }
    public function isNotEmpty() { return $this->items->isNotEmpty(); }
    public function count(): int { return $this->items->count(); }
    public function getIterator(): \Traversable { return $this->items->getIterator(); }
    public function offsetExists($key): bool { return $this->items->has($key); }
    public function offsetGet($key): mixed { return $this->items->get($key); }
    public function offsetSet($key, $value): void { $this->items->put($key, $value); }
    public function offsetUnset($key): void { $this->items->forget($key); }
}
class Paginator extends AbstractPaginator
{
    private bool $hasMore;
    public function __construct($items, $perPage, $currentPage = null, array $options = [])
    {
        $this->start_($items, $perPage, $currentPage);
        $this->hasMore = $this->items->count() > $this->perPage;
        $this->items = $this->items->slice(0, $this->perPage);
    }
    public function hasMorePagesWhen($hasMore = true) { $this->hasMore = $hasMore; return $this; }
    public function hasMorePages() { return $this->hasMore; }
}
class LengthAwarePaginator extends AbstractPaginator
{
    private $total;
    private int $lastPage;
    public function __construct($items, $total, $perPage, $currentPage = null, array $options = [])
    {
        $this->start_($items, $perPage, $currentPage);
        $this->total = $total;
        $this->lastPage = max((int) ceil($total / max($this->perPage, 1)), 1);
    }
    public function total() { return $this->total; }
    public function lastPage() { return $this->lastPage; }
    public function hasMorePages() { return $this->page < $this->lastPage; }
}
}

namespace Illuminate\Support\Exceptions {
class MathException extends \RuntimeException {}
}

namespace Illuminate\Support {

use Illuminate\Contracts\Support\Arrayable;

interface Enumerable extends Arrayable, \Countable, \IteratorAggregate, \JsonSerializable {}


class Collection implements Enumerable, \ArrayAccess
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['arrayOf', 'plain', 'reader', 'tester'];
    protected $items = [];

    public function __construct($items = []) { $this->items = self::arrayOf($items); }
    protected static function arrayOf($items): array
    {
        return match (true) {
            is_array($items) => $items,
            $items instanceof Collection => $items->all(),
            $items instanceof Arrayable => $items->toArray(),
            $items instanceof \Traversable => iterator_to_array($items),
            $items === null => [],
            default => [$items],
        };
    }
    public static function make($items = []) { return new static($items); }
    public static function wrap($value) { return new static($value instanceof Collection ? $value->all() : (is_array($value) ? $value : ($value === null ? [] : [$value]))); }
    public static function times($number, ?callable $callback = null) { $items = $number < 1 ? [] : range(1, $number); return new static($callback === null ? $items : array_map($callback, $items)); }
    public static function range($from, $to, $step = 1) { return new static(range($from, $to, $step)); }
    /** @return Collection a collection for results that need not be models */
    protected function plain(array $items) { return new Collection($items); }
    protected static function reader($value): \Closure { return !is_string($value) && is_callable($value) ? $value(...) : fn ($item) => data_get($item, $value); }

    public function all() { return $this->items; }
    public function collect() { return new Collection($this->items); }
    public function toBase() { return new Collection($this->items); }
    public function count(): int { return count($this->items); }
    public function getIterator(): \Iterator { return new \ArrayIterator($this->items); }
    public function offsetExists($key): bool { return isset($this->items[$key]); }
    public function offsetGet($key): mixed { return $this->items[$key]; }
    public function offsetSet($key, $value): void { if ($key === null) { $this->items[] = $value; } else { $this->items[$key] = $value; } }
    public function offsetUnset($key): void { unset($this->items[$key]); }
    public function toArray() { return array_map(fn ($item) => $item instanceof Arrayable ? $item->toArray() : $item, $this->items); }
    public function jsonSerialize(): array { return array_map(fn ($item) => $item instanceof \JsonSerializable ? $item->jsonSerialize() : ($item instanceof Arrayable ? $item->toArray() : $item), $this->items); }
    public function toJson($options = 0) { return json_encode($this->jsonSerialize(), $options); }
    public function __toString(): string { return $this->toJson(); }

    public function isEmpty() { return $this->items === []; }
    public function isNotEmpty() { return $this->items !== []; }
    public function get($key, $default = null) { return array_key_exists($key, $this->items) ? $this->items[$key] : value($default); }
    public function has($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if (!array_key_exists($one, $this->items)) { return false; } } return true; }
    public function first(?callable $callback = null, $default = null)
    {
        foreach ($this->items as $key => $item) {
            if ($callback === null || $callback($item, $key)) {
                return $item;
            }
        }
        return value($default);
    }
    public function firstOrFail($key = null, $operator = null, $value = null) { return $this->first($key === null ? null : $this->tester(...func_get_args())) ?? throw new ItemNotFoundException(); }
    public function firstWhere($key, $operator = null, $value = null) { return $this->first($this->tester(...func_get_args())); }
    public function last(?callable $callback = null, $default = null) { return $this->reverse()->first($callback, $default); }
    public function sole($key = null, $operator = null, $value = null) { $items = $key === null ? $this : $this->filter($this->tester(...func_get_args())); return match ($items->count()) { 1 => $items->first(), 0 => throw new ItemNotFoundException(), default => throw new MultipleItemsFoundException($items->count()) }; }

    /** The test of where(), contains() and others: a callback, or a key, an operator and a value. */
    protected function tester($key, $operator = null, $value = null): \Closure
    {
        if ($key instanceof \Closure) {
            return $key;
        }
        $count = func_num_args();
        if ($count === 1) {
            return fn ($item) => (bool) data_get($item, $key);
        }
        if ($count === 2) {
            [$operator, $value] = ['=', $operator];
        }
        return function ($item) use ($key, $operator, $value) {
            $found = data_get($item, $key);
            $found = $found instanceof \BackedEnum && !$value instanceof \UnitEnum ? $found->value : $found;
            return match ($operator) {
                '=', '==' => $found == $value,
                '===' => $found === $value,
                '!=', '<>' => $found != $value,
                '!==' => $found !== $value,
                '<' => $found < $value,
                '<=' => $found <= $value,
                '>' => $found > $value,
                '>=' => $found >= $value,
                default => \TlaPhp\unsupported("The operator {$operator} is not modelled"),
            };
        };
    }
    public function filter(?callable $callback = null) { return new static($callback === null ? array_filter($this->items) : array_filter($this->items, $callback, ARRAY_FILTER_USE_BOTH)); }
    public function reject($callback = true) { return $this->filter(fn ($item, $key) => $callback instanceof \Closure ? !$callback($item, $key) : $item != $callback); }
    public function where($key, $operator = null, $value = null) { return $this->filter($this->tester(...func_get_args())); }
    public function whereStrict($key, $value) { return $this->where($key, '===', $value); }
    public function whereIn($key, $values, $strict = false) { $values = self::arrayOf($values); return $this->filter(fn ($item) => in_array(data_get($item, $key), $values, $strict)); }
    public function whereNotIn($key, $values, $strict = false) { $values = self::arrayOf($values); return $this->reject(fn ($item) => in_array(data_get($item, $key), $values, $strict)); }
    public function whereNull($key = null) { return $this->filter(fn ($item) => data_get($item, $key) === null); }
    public function whereNotNull($key = null) { return $this->filter(fn ($item) => data_get($item, $key) !== null); }
    public function whereInstanceOf($type) { return $this->filter(fn ($item) => $item instanceof $type); }
    public function contains($key, $operator = null, $value = null)
    {
        if (func_num_args() === 1) {
            return $key instanceof \Closure ? $this->indexOf($key) !== null : in_array($key, $this->items);
        }
        return $this->indexOf($this->tester(...func_get_args())) !== null;
    }
    private function indexOf(\Closure $test): int|string|null { foreach ($this->items as $key => $item) { if ($test($item, $key)) { return $key; } } return null; }
    public function some($key, $operator = null, $value = null) { return $this->contains(...func_get_args()); }
    public function doesntContain($key, $operator = null, $value = null) { return !$this->contains(...func_get_args()); }
    public function containsStrict($key) { return in_array($key, $this->items, true); }
    public function every($key, $operator = null, $value = null) { $test = $this->tester(...func_get_args()); foreach ($this->items as $index => $item) { if (!$test($item, $index)) { return false; } } return true; }
    public function search($value, $strict = false) { return $value instanceof \Closure ? ($this->indexOf($value) ?? false) : array_search($value, $this->items, $strict); }

    public function map(callable $callback) { $items = []; foreach ($this->items as $key => $item) { $items[$key] = $callback($item, $key); } return $this->plain($items); }
    public function mapWithKeys(callable $callback) { $items = []; foreach ($this->items as $key => $item) { foreach ($callback($item, $key) as $newKey => $value) { $items[$newKey] = $value; } } return $this->plain($items); }
    public function mapInto($class) { return $this->map(fn ($item) => new $class($item)); }
    public function mapToGroups(callable $callback) { $groups = []; foreach ($this->items as $key => $item) { foreach ($callback($item, $key) as $group => $value) { $groups[$group][] = $value; } } return $this->plain(array_map(fn ($group) => new Collection($group), $groups)); }
    public function flatMap(callable $callback) { return $this->map($callback)->collapse(); }
    public function collapse() { $items = []; foreach ($this->items as $item) { foreach (self::arrayOf($item) as $key => $value) { if (is_int($key)) { $items[] = $value; } else { $items[$key] = $value; } } } return $this->plain($items); }
    public function flatten($depth = INF) { return $this->plain(Arr::flatten($this->items, $depth)); }
    public function each(callable $callback) { foreach ($this->items as $key => $item) { if ($callback($item, $key) === false) { break; } } return $this; }
    public function eachSpread(callable $callback) { return $this->each(fn ($item) => $callback(...$item)); }
    public function tap(callable $callback) { $callback($this); return $this; }
    public function pipe(callable $callback) { return $callback($this); }
    public function transform(callable $callback) { $this->items = $this->map($callback)->all(); return $this; }
    public function reduce(callable $callback, $initial = null) { foreach ($this->items as $key => $item) { $initial = $callback($initial, $item, $key); } return $initial; }
    public function pluck($value, $key = null) { $items = []; foreach ($this->items as $item) { if ($key === null) { $items[] = data_get($item, $value); } else { $items[(string) data_get($item, $key)] = data_get($item, $value); } } return $this->plain($items); }
    public function keyBy($keyBy) { $read = self::reader($keyBy); $items = []; foreach ($this->items as $key => $item) { $new = $read($item, $key); $items[$new instanceof \BackedEnum ? $new->value : $new] = $item; } return new static($items); }
    public function groupBy($groupBy, $preserveKeys = false)
    {
        $read = self::reader($groupBy);
        $groups = [];
        foreach ($this->items as $key => $item) {
            $group = $read($item, $key);
            $group = $group instanceof \BackedEnum ? $group->value : $group;
            if ($preserveKeys) {
                $groups[$group][$key] = $item;
            } else {
                $groups[$group][] = $item;
            }
        }
        return $this->plain(array_map(fn ($group) => new static($group), $groups));
    }
    public function countBy($by = null) { return $this->groupBy($by ?? fn ($item) => $item)->map(fn ($group) => $group->count()); }
    public function partition($key, $operator = null, $value = null) { $test = $this->tester(...func_get_args()); return $this->plain([$this->filter($test), $this->filter(fn ($item, $index) => !$test($item, $index))]); }

    public function sum($callback = null) { $read = $callback === null ? fn ($item) => $item : self::reader($callback); $sum = 0; foreach ($this->items as $item) { $sum += $read($item); } return $sum; }
    public function max($callback = null) { $values = array_filter($callback === null ? $this->items : $this->map(self::reader($callback))->all(), fn ($value) => $value !== null); return $values === [] ? null : max($values); }
    public function min($callback = null) { $values = array_filter($callback === null ? $this->items : $this->map(self::reader($callback))->all(), fn ($value) => $value !== null); return $values === [] ? null : min($values); }
    public function avg($callback = null) { return $this->items === [] ? null : $this->sum($callback) / $this->count(); }
    public function average($callback = null) { return $this->avg($callback); }

    public function keys() { return $this->plain(array_keys($this->items)); }
    public function values() { return new static(array_values($this->items)); }
    public function reverse() { return new static(array_reverse($this->items, true)); }
    public function sort($callback = null) { $items = $this->items; $callback === null ? asort($items) : uasort($items, $callback); return new static($items); }
    public function sortDesc() { $items = $this->items; arsort($items); return new static($items); }
    public function sortBy($callback, $options = SORT_REGULAR, $descending = false)
    {
        if (is_array($callback)) {
            \TlaPhp\unsupported('sortBy() with several keys is not modelled');
        }
        $read = self::reader($callback);
        $items = $this->items;
        uasort($items, fn ($a, $b) => $descending ? $read($b) <=> $read($a) : $read($a) <=> $read($b));
        return new static($items);
    }
    public function sortByDesc($callback) { return $this->sortBy($callback, SORT_REGULAR, true); }
    public function sortKeys() { $items = $this->items; ksort($items); return new static($items); }
    public function unique($key = null, $strict = false)
    {
        $read = $key === null ? fn ($item) => $item : self::reader($key);
        $seen = [];
        return $this->filter(function ($item) use ($read, $strict, &$seen) { $value = $read($item); if (in_array($value, $seen, $strict)) { return false; } $seen[] = $value; return true; });
    }
    public function take($limit) { return $limit < 0 ? $this->slice($limit) : $this->slice(0, $limit); }
    public function skip($count) { return $this->slice($count); }
    public function slice($offset, $length = null) { return new static(array_slice($this->items, $offset, $length, true)); }
    public function forPage($page, $perPage) { return $this->slice(($page - 1) * $perPage, $perPage); }
    public function chunk($size) { return $this->plain(array_map(fn ($chunk) => new static($chunk), array_chunk($this->items, $size, true))); }
    public function push(...$values) { foreach ($values as $value) { $this->items[] = $value; } return $this; }
    public function add($item) { $this->items[] = $item; return $this; }
    public function put($key, $value) { $this->items[$key] = $value; return $this; }
    public function prepend($value, $key = null) { $this->items = $key === null ? [$value, ...$this->items] : [$key => $value] + $this->items; return $this; }
    public function pop() { return array_pop($this->items); }
    public function shift() { return array_shift($this->items); }
    public function pull($key, $default = null) { $value = $this->get($key, $default); unset($this->items[$key]); return $value; }
    public function forget($keys) { foreach (is_array($keys) ? $keys : [$keys] as $key) { unset($this->items[$key]); } return $this; }
    public function merge($items) { return new static(array_merge($this->items, self::arrayOf($items))); }
    public function concat($source) { $items = $this->items; foreach (self::arrayOf($source) as $item) { $items[] = $item; } return new static($items); }
    public function union($items) { return new static($this->items + self::arrayOf($items)); }
    public function combine($values) { return $this->plain(array_combine($this->items, self::arrayOf($values))); }
    public function zip($items) { return $this->plain(array_map(fn ($a, $b) => new Collection([$a, $b]), $this->items, self::arrayOf($items))); }
    public function diff($items) { $others = array_map(strval(...), self::arrayOf($items)); return $this->filter(fn ($item) => !in_array((string) $item, $others, true)); }
    public function intersect($items) { $others = array_map(strval(...), self::arrayOf($items)); return $this->filter(fn ($item) => in_array((string) $item, $others, true)); }
    public function diffKeys($items) { return new static(array_diff_key($this->items, self::arrayOf($items))); }
    public function only($keys) { return new static(array_intersect_key($this->items, array_flip(is_array($keys) ? $keys : func_get_args()))); }
    public function except($keys) { return new static(array_diff_key($this->items, array_flip(is_array($keys) ? $keys : func_get_args()))); }
    public function flip() { return $this->plain(array_flip($this->items)); }
    public function implode($value, $glue = null) { return $value instanceof \Closure ? implode($glue ?? '', $this->map($value)->all()) : ($glue === null ? implode($value, $this->items) : implode($glue, $this->pluck($value)->all())); }
    public function join($glue, $finalGlue = '')
    {
        $items = array_values($this->items);
        if ($finalGlue === '' || count($items) < 2) {
            return implode($glue, $items);
        }
        $last = array_pop($items);
        return implode($glue, $items) . $finalGlue . $last;
    }
    public function when($value, ?callable $callback = null, ?callable $default = null) { $value = value($value, $this); return $value ? ($callback($this, $value) ?? $this) : ($default === null ? $this : ($default($this, $value) ?? $this)); }
    public function unless($value, ?callable $callback = null, ?callable $default = null) { return $this->when(!value($value, $this), $callback, $default); }
    public function whenNotEmpty(callable $callback) { return $this->when($this->isNotEmpty(), $callback); }
    public function whenEmpty(callable $callback) { return $this->when($this->isEmpty(), $callback); }
    public function random($number = null) { \TlaPhp\unsupported('random() is not modelled: use Model::choose() in the scenario'); }
    public function shuffle() { \TlaPhp\unsupported('shuffle() is not modelled'); }
    public function lazy() { return new LazyCollection($this->items); }

    /** `$items->map->name` and the like. */
    public function __get(string $name): mixed
    {
        if (!in_array($name, ['map', 'each', 'filter', 'reject', 'sum', 'every', 'contains', 'sortBy', 'sortByDesc', 'groupBy', 'keyBy', 'flatMap', 'first', 'max', 'min', 'avg', 'unique', 'partition'], true)) {
            throw new \Exception("Property [{$name}] does not exist on this collection instance.");
        }
        return new HigherOrderCollectionProxy($this, $name);
    }
}
/** Sleep that is done when the object ends, as Laravel does it; the clock of the model moves in whole seconds, and a part of a second is a whole one. */
class Sleep
{
    private float $seconds;
    private bool $isDone = false;
    public function __construct($duration = 0) { $this->seconds = $duration instanceof \DateInterval ? (float) now()->add($duration)->getTimestamp() - time() : (float) $duration; }
    public static function for($duration) { return new static($duration); }
    public static function until($time) { return new static(max(0, ($time instanceof \DateTimeInterface ? $time->getTimestamp() : (int) $time) - time())); }
    public static function sleep($seconds) { return (new static($seconds))->seconds(); }
    public static function usleep($microseconds) { return (new static($microseconds / 1_000_000))->seconds(); }
    public function seconds() { return $this; }
    public function second() { return $this; }
    public function milliseconds() { $this->seconds /= 1000; return $this; }
    public function millisecond() { return $this->milliseconds(); }
    public function microseconds() { $this->seconds /= 1_000_000; return $this; }
    public function microsecond() { return $this->microseconds(); }
    public function minutes() { $this->seconds *= 60; return $this; }
    public function minute() { return $this->minutes(); }
    public function and($duration) { $this->seconds += (float) $duration; return $this; }
    public function __destruct()
    {
        if (!$this->isDone) {
            $this->isDone = true;
            sleep((int) ceil($this->seconds));
        }
    }
}
class ItemNotFoundException extends \RuntimeException {}
class MultipleItemsFoundException extends \RuntimeException
{
    public $count;
    public function __construct($count, $code = 0, $previous = null) { $this->count = $count; parent::__construct("{$count} items were found.", $code, $previous); }
    public function getCount() { return $this->count; }
}
class HigherOrderCollectionProxy
{
    private $items_;
    private string $method_;
    public function __construct($collection, string $method) { [$this->items_, $this->method_] = [$collection, $method]; }
    public function __get($key) { return $this->items_->{$this->method_}(fn ($item) => is_array($item) ? $item[$key] : $item->{$key}); }
    public function __call($method, $arguments) { return $this->items_->{$this->method_}(fn ($item) => $item->{$method}(...$arguments)); }
}
class LazyCollection extends Collection {}

class Carbon extends \Carbon\Carbon
{
    /** Laravel sets the time of the tests for both of Carbon's classes. */
    public static function setTestNow($testNow = null): void { parent::setTestNow($testNow); \Carbon\CarbonImmutable::setTestNow($testNow); }
    public function __construct($time = null, $timezone = null)
    {
        if ($timezone === null && !in_array($zone = config('app.timezone', 'UTC'), [null, 'UTC'], true)) {
            \TlaPhp\note("The time zone {$zone} of config/app.php is not used: dates without a zone of their own are in UTC.");
        }
        parent::__construct($time, $timezone);
    }
}

class Str
{
    public static function of($string) { return new Stringable($string); }
    public static function uuid() { $text = \TlaPhp\token(); return new ModelledId(substr($text, 0, 8) . '-' . substr($text, 8, 4) . '-4' . substr($text, 13, 3) . '-a' . substr($text, 17, 3) . '-' . substr($text, 20, 12)); }
    public static function orderedUuid() { return self::uuid(); }
    public static function uuid7() { return self::uuid(); }
    public static function ulid() { return new ModelledId(strtoupper(substr(\TlaPhp\token(), 0, 26))); }
    public static function random($length = 16) { $text = ''; while (strlen($text) < $length) { $text .= \TlaPhp\token(); } return substr($text, 0, $length); }
    public static function lower($value) { return mb_strtolower($value); }
    public static function upper($value) { return mb_strtoupper($value); }
    public static function title($value) { return mb_convert_case($value, MB_CASE_TITLE); }
    public static function ucfirst($string) { return mb_strtoupper(mb_substr($string, 0, 1)) . mb_substr($string, 1); }
    public static function lcfirst($string) { return mb_strtolower(mb_substr($string, 0, 1)) . mb_substr($string, 1); }
    public static function ascii($value, $language = 'en') { return $language === 'en' ? \TlaPhp\ascii((string) $value) : \TlaPhp\unsupported('Str::ascii() is modelled for English only'); }
    public static function length($value) { return mb_strlen($value); }
    public static function substr($string, $start, $length = null) { return mb_substr($string, $start, $length); }
    public static function trim($value, $charlist = null) { return $charlist === null ? trim($value) : trim($value, $charlist); }
    public static function squish($value) { return trim(preg_replace('/\s+/', ' ', $value)); }
    public static function studly($value) { return implode('', array_map(self::ucfirst(...), preg_split('/\s+/u', str_replace(['-', '_'], ' ', $value), -1, PREG_SPLIT_NO_EMPTY))); }
    public static function pascal($value) { return self::studly($value); }
    public static function camel($value) { return self::lcfirst(self::studly($value)); }
    public static function snake($value, $delimiter = '_') { return ctype_lower($value) ? $value : mb_strtolower(preg_replace('/(.)(?=[A-Z])/u', '$1' . $delimiter, preg_replace('/\s+/u', '', ucwords($value)))); }
    public static function kebab($value) { return self::snake($value, '-'); }
    public static function slug($title, $separator = '-', $language = 'en', $dictionary = ['@' => 'at'])
    {
        $title = $language ? self::ascii($title, $language) : $title;
        $title = preg_replace('![' . preg_quote($separator === '-' ? '_' : '-') . ']+!u', $separator, $title);
        foreach ($dictionary as $key => $value) {
            $title = str_replace($key, $separator . $value . $separator, $title);
        }
        $title = preg_replace('![^' . preg_quote($separator) . '\pL\pN\s]+!u', '', self::lower($title));
        return trim(preg_replace('![' . preg_quote($separator) . '\s]+!u', $separator, $title), $separator);
    }
    public static function contains($haystack, $needles) { foreach ((array) $needles as $needle) { if ($needle !== '' && str_contains($haystack, $needle)) { return true; } } return false; }
    public static function startsWith($haystack, $needles) { foreach ((array) $needles as $needle) { if ($needle !== '' && str_starts_with($haystack, $needle)) { return true; } } return false; }
    public static function endsWith($haystack, $needles) { foreach ((array) $needles as $needle) { if ($needle !== '' && str_ends_with($haystack, $needle)) { return true; } } return false; }
    public static function is($pattern, $value, $ignoreCase = false) { $value = (string) $value; foreach (is_iterable($pattern) ? $pattern : [$pattern] as $one) { $one = (string) $one; if ($one === $value || preg_match('#^' . str_replace('\*', '.*', preg_quote($one, '#')) . '\z#su' . ($ignoreCase ? 'i' : ''), $value) === 1) { return true; } } return false; }
    public static function after($subject, $search) { $at = strpos($subject, $search); return $at === false ? $subject : substr($subject, $at + strlen($search)); }
    public static function before($subject, $search) { $at = strpos($subject, $search); return $at === false ? $subject : substr($subject, 0, $at); }
    public static function limit($value, $limit = 100, $end = '...') { return mb_strwidth($value) <= $limit ? $value : rtrim(mb_strimwidth($value, 0, $limit, '')) . $end; }
    public static function replace($search, $replace, $subject) { return str_replace($search, $replace, $subject); }
    public static function replaceFirst($search, $replace, $subject) { $search = (string) $search; if ($search === '') { return $subject; } $at = strpos($subject, $search); return $at === false ? $subject : substr_replace($subject, $replace, $at, strlen($search)); }
    public static function replaceLast($search, $replace, $subject) { $search = (string) $search; if ($search === '') { return $subject; } $at = strrpos($subject, $search); return $at === false ? $subject : substr_replace($subject, $replace, $at, strlen($search)); }
    public static function padLeft($value, $length, $pad = ' ') { return str_pad($value, $length, $pad, STR_PAD_LEFT); }
    public static function mask($string, $character, $index, $length = null)
    {
        $part = mb_substr($string, $index, $length);
        if ($character === '' || $part === '') {
            return $string;
        }
        $start = $index < 0 ? max(0, mb_strlen($string) + $index) : $index;
        return mb_substr($string, 0, $start) . str_repeat(mb_substr($character, 0, 1), mb_strlen($part)) . mb_substr($string, $start + mb_strlen($part));
    }
    public static function isUuid($value) { return is_string($value) && preg_match('/^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}\z/i', $value) === 1; }
    public static function pluralStudly($value, $count = 2)
    {
        $parts = preg_split('/(.)(?=[A-Z])/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        $last = array_pop($parts);
        return implode('', $parts) . self::plural($last, $count);
    }
    public static function plural($value, $count = 2)
    {
        $count = is_countable($count) ? count($count) : $count;
        if ((int) abs($count) === 1 || in_array(strtolower($value), ['recommended', 'related'], true) || preg_match('/^(.*)[A-Za-z0-9\x{0080}-\x{FFFF}]$/u', $value) !== 1) {
            return $value;
        }
        return self::matchCase_(\TlaPhp\plural($value), $value);
    }
    public static function singular($value) { return self::matchCase_(\TlaPhp\singular($value), $value); }
    private static function matchCase_($value, $like)
    {
        return match ($like) {
            mb_strtolower($like) => mb_strtolower($value),
            mb_strtoupper($like) => mb_strtoupper($value),
            ucfirst($like) => ucfirst($value),
            ucwords($like) => ucwords($value),
            default => $value,
        };
    }
}

class ModelledId implements \Stringable, \JsonSerializable
{
    private string $text;
    public function __construct(string $text) { $this->text = $text; }
    public function toString(): string { return $this->text; }
    public function toBase32(): string { return $this->text; }
    public function __toString(): string { return $this->text; }
    public function jsonSerialize(): string { return $this->text; }
}

class Arr
{
    public static function accessible($value) { return is_array($value) || $value instanceof \ArrayAccess; }
    public static function exists($array, $key) { return is_array($array) ? array_key_exists($key, $array) : isset($array[$key]); }
    public static function get($array, $key, $default = null)
    {
        if (!self::accessible($array)) {
            return value($default);
        }
        if ($key === null) {
            return $array;
        }
        if (self::exists($array, $key)) {
            return $array[$key];
        }
        foreach (explode('.', (string) $key) as $part) {
            if (!self::accessible($array) || !self::exists($array, $part)) {
                return value($default);
            }
            $array = $array[$part];
        }
        return $array;
    }
    public static function has($array, $keys)
    {
        $keys = (array) $keys;
        foreach ($keys as $key) {
            $at = $array;
            foreach (self::accessible($at) && self::exists($at, $key) ? [$key] : explode('.', (string) $key) as $part) {
                if (!self::accessible($at) || !self::exists($at, $part)) {
                    return false;
                }
                $at = $at[$part];
            }
        }
        return $array && $keys !== [];
    }
    public static function set(&$array, $key, $value)
    {
        if ($key === null) {
            return $array = $value;
        }
        $parts = explode('.', (string) $key);
        $last = array_pop($parts);
        $at = &$array;
        foreach ($parts as $part) {
            if (!isset($at[$part]) || !is_array($at[$part])) {
                $at[$part] = [];
            }
            $at = &$at[$part];
        }
        $at[$last] = $value;
        return $at; // the inner array, as in Laravel
    }
    public static function only($array, $keys) { return array_intersect_key($array, array_flip((array) $keys)); }
    public static function except($array, $keys) { self::forget($array, $keys); return $array; }
    public static function forget(&$array, $keys)
    {
        foreach ((array) $keys as $key) {
            if (self::exists($array, $key)) {
                unset($array[$key]);
                continue;
            }
            $parts = explode('.', (string) $key);
            $last = array_pop($parts);
            $at = &$array;
            foreach ($parts as $part) {
                if (!isset($at[$part]) || !self::accessible($at[$part])) {
                    unset($at);
                    continue 2;
                }
                $at = &$at[$part];
            }
            unset($at[$last]);
            unset($at);
        }
    }
    public static function pull(&$array, $key, $default = null) { $value = self::get($array, $key, $default); self::forget($array, $key); return $value; }
    public static function add($array, $key, $value) { if (self::get($array, $key) === null) { self::set($array, $key, $value); } return $array; }
    public static function push(&$array, $key, ...$values) { return self::set($array, $key, [...self::get($array, $key, []), ...$values]); }
    public static function hasAll($array, $keys) { return self::has($array, $keys); }
    public static function hasAny($array, $keys) { foreach ((array) $keys as $key) { if (self::has($array, $key)) { return true; } } return false; }
    public static function every($array, callable $callback) { foreach ($array as $key => $value) { if (!$callback($value, $key)) { return false; } } return true; }
    public static function some($array, callable $callback) { foreach ($array as $key => $value) { if ($callback($value, $key)) { return true; } } return false; }
    public static function dot($array, $prepend = '', $depth = INF) { $flat = []; foreach ($array as $key => $value) { if (is_array($value) && $value !== [] && $depth > 0) { foreach (self::dot($value, "{$prepend}{$key}.", $depth - 1) as $name => $one) { $flat[$name] = $one; } } else { $flat[$prepend . $key] = $value; } } return $flat; }
    public static function undot($array) { $results = []; foreach ($array as $key => $value) { self::set($results, $key, $value); } return $results; }
    public static function divide($array) { return [array_keys($array), array_values($array)]; }
    public static function isList($array) { return array_is_list($array); }
    public static function take($array, $limit) { return $limit < 0 ? array_slice($array, $limit, abs($limit)) : array_slice($array, 0, $limit); }
    public static function join($array, $glue, $finalGlue = '') { if ($finalGlue === '' || count($array) < 2) { return implode($glue, $array); } $last = array_pop($array); return implode($glue, $array) . $finalGlue . $last; }
    public static function keyBy($array, $keyBy) { return (new Collection($array))->keyBy($keyBy)->all(); }
    public static function map(array $array, callable $callback) { return (new Collection($array))->map($callback)->all(); }
    public static function mapWithKeys(array $array, callable $callback) { $result = []; foreach ($array as $key => $value) { foreach ($callback($value, $key) as $name => $one) { $result[$name] = $one; } } return $result; }
    public static function prependKeysWith($array, $prependWith) { return self::mapWithKeys($array, fn ($item, $key) => [$prependWith . $key => $item]); }
    public static function prepend($array, $value, $key = null) { if (func_num_args() === 2) { array_unshift($array, $value); return $array; } return [$key => $value] + $array; }
    public static function select($array, $keys) { return self::map($array, fn ($item) => self::only(is_array($item) ? $item : $item->toArray(), $keys)); }
    public static function query($array) { return http_build_query($array, '', '&', PHP_QUERY_RFC3986); }
    public static function reject($array, callable $callback) { return self::where($array, fn ($value, $key) => !$callback($value, $key)); }
    public static function partition($array, callable $callback) { $parts = [[], []]; foreach ($array as $key => $item) { $parts[$callback($item, $key) ? 0 : 1][$key] = $item; } return $parts; }
    public static function sort($array, $callback = null) { return (new Collection($array))->sortBy($callback)->all(); }
    public static function sortDesc($array, $callback = null) { return (new Collection($array))->sortByDesc($callback)->all(); }
    public static function sole($array, ?callable $callback = null) { return (new Collection($array))->sole($callback); }
    public static function pluck($array, $value, $key = null) { return (new Collection($array))->pluck($value, $key)->all(); }
    public static function wrap($value) { return $value === null ? [] : (is_array($value) ? $value : [$value]); }
    public static function first($array, ?callable $callback = null, $default = null) { return (new Collection($array))->first($callback, $default); }
    public static function last($array, ?callable $callback = null, $default = null) { return (new Collection($array))->last($callback, $default); }
    public static function where($array, callable $callback) { return array_filter($array, $callback, ARRAY_FILTER_USE_BOTH); }
    public static function whereNotNull($array) { return array_filter($array, fn ($item) => $item !== null); }
    public static function collapse($array) { return array_merge([], ...array_values($array)); }
    public static function flatten($array, $depth = INF) { $flat = []; foreach ($array as $item) { $item = $item instanceof Collection ? $item->all() : $item; if (!is_array($item)) { $flat[] = $item; } else { foreach ($depth === 1 ? array_values($item) : self::flatten($item, $depth - 1) as $value) { $flat[] = $value; } } } return $flat; }
    public static function isAssoc(array $array) { return !array_is_list($array); }
    public static function crossJoin(...$arrays)
    {
        $results = [[]];
        foreach ($arrays as $index => $array) {
            $append = [];
            foreach ($results as $product) {
                foreach ($array as $item) {
                    $product[$index] = $item;
                    $append[] = $product;
                }
            }
            $results = $append;
        }

        return $results;
    }
}

class Optional
{
    private $value_;
    public function __construct($value) { $this->value_ = $value; }
    public function __get($key) { return is_object($this->value_) ? $this->value_->{$key} : null; }
    public function __isset($key) { return is_object($this->value_) && isset($this->value_->{$key}); }
    public function __call($method, $arguments) { return is_object($this->value_) ? $this->value_->{$method}(...$arguments) : null; }
}

/** What Str::of() gives: the functions of Str, one after the other. */
class Stringable implements \Stringable, \JsonSerializable
{
    private const array SUBJECT_LAST = ['is', 'replace'];
    private string $value_;
    public function __construct($value = '') { $this->value_ = (string) $value; }
    public function __call($method, $arguments)
    {
        if (!method_exists(Str::class, $method) || in_array($method, ['uuid', 'uuid7', 'orderedUuid', 'ulid', 'random', 'of'], true)) {
            \TlaPhp\unsupported("Illuminate\\Support\\Stringable::{$method}() is not modelled");
        }
        $result = in_array($method, self::SUBJECT_LAST, true) ? Str::{$method}(...[...$arguments, $this->value_]) : Str::{$method}($this->value_, ...$arguments);
        return is_string($result) ? new static($result) : $result;
    }
    public function append(...$values) { return new static($this->value_ . implode('', $values)); }
    public function prepend(...$values) { return new static(implode('', $values) . $this->value_); }
    public function explode($delimiter, $limit = PHP_INT_MAX) { return new Collection(explode($delimiter, $this->value_, $limit)); }
    public function exactly($value) { return $this->value_ === (string) $value; }
    public function isEmpty() { return $this->value_ === ''; }
    public function isNotEmpty() { return $this->value_ !== ''; }
    public function when($value, $callback, $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $value ? ($callback($this, $value) ?? $this) : ($default === null ? $this : ($default($this, $value) ?? $this)); }
    public function toInteger() { return intval($this->value_); }
    public function toString() { return $this->value_; }
    public function value() { return $this->value_; }
    public function __toString(): string { return $this->value_; }
    public function jsonSerialize(): string { return $this->value_; }
}

abstract class ServiceProvider
{
    protected $app;
    public function __construct($app) { $this->app = $app; }
    public function register() {}
}

/** The errors of forms, by name. */
class ViewErrorBag implements \Countable
{
    private array $bags = [];
    public function hasBag($key = 'default') { return isset($this->bags[$key]); }
    public function getBag($key) { return $this->bags[$key] ?? new MessageBag(); }
    public function getBags() { return $this->bags; }
    public function put($key, $bag) { $this->bags[$key] = $bag; return $this; }
    public function any() { return $this->count() > 0; }
    public function count(): int { return $this->getBag('default')->count(); }
    public function __call($method, $parameters) { return $this->getBag('default')->{$method}(...$parameters); }
    public function __get($key) { return $this->getBag($key); }
}
class MessageBag implements \Illuminate\Contracts\Support\Jsonable, \JsonSerializable, \Illuminate\Contracts\Support\MessageBag, \Illuminate\Contracts\Support\MessageProvider, \Stringable
{
    private array $messages = [];
    private string $format = ':message';
    private function write_($messages, $format, $key)
    {
        if (($format ?: $this->format) === ':message') {
            return (array) $messages;
        }
        return array_map(fn ($message) => str_replace([':message', ':key'], [$message, $key], $format ?: $this->format), (array) $messages);
    }
    public function getFormat() { return $this->format; }
    public function setFormat($format = ':message') { $this->format = $format; return $this; }
    public function toJson($options = 0) { return json_encode($this->messages, $options); }
    public function __toString(): string { return $this->toJson(); }
    public function __construct(array $messages = []) { foreach ($messages as $key => $value) { $this->messages[$key] = array_values(array_unique((array) $value)); } }
    public function keys() { return array_keys($this->messages); }
    public function add($key, $message) { if (!in_array($message, $this->messages[$key] ?? [], true)) { $this->messages[$key][] = $message; } return $this; }
    public function addIf($boolean, $key, $message) { return $boolean ? $this->add($key, $message) : $this; }
    public function merge($messages) { foreach ($messages instanceof \Illuminate\Contracts\Support\MessageProvider ? $messages->getMessageBag()->getMessages() : $messages as $key => $value) { $this->messages[$key] = [...($this->messages[$key] ?? []), ...(array) $value]; } return $this; }
    public function has($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if ($this->first($one) === '') { return false; } } return $this->messages !== []; }
    public function hasAny($keys = []) { foreach (is_array($keys) ? $keys : func_get_args() as $key) { if ($this->has($key)) { return true; } } return false; }
    public function missing($key) { return !$this->hasAny(is_array($key) ? $key : func_get_args()); }
    public function first($key = null, $format = null) { $all = $key === null ? $this->all($format) : $this->get($key, $format); $first = Arr::first($all); return is_array($first) ? ($first[0] ?? '') : ($first ?? ''); }
    public function get($key, $format = null) { if (array_key_exists($key, $this->messages)) { return $this->write_($this->messages[$key], $format, $key); } $found = []; foreach (str_contains((string) $key, '*') ? $this->messages : [] as $one => $messages) { if (Str::is($key, $one)) { $found[$one] = $this->write_($messages, $format, $one); } } return $found; }
    public function all($format = null) { $all = []; foreach ($this->messages as $key => $messages) { $all = [...$all, ...$this->write_($messages, $format, $key)]; } return $all; }
    public function unique($format = null) { return array_unique($this->all($format)); }
    public function forget($key) { unset($this->messages[$key]); return $this; }
    public function messages() { return $this->messages; }
    public function getMessages() { return $this->messages; }
    public function getMessageBag() { return $this; }
    public function isEmpty() { return $this->messages === []; }
    public function isNotEmpty() { return $this->messages !== []; }
    public function any() { return $this->messages !== []; }
    public function count(): int { return count($this->all()); }
    public function toArray() { return $this->messages; }
    public function jsonSerialize(): array { return $this->messages; }
}

class Fluent implements \ArrayAccess, Arrayable
{
    protected $attributes = [];
    public function __construct($attributes = []) { $this->attributes = $attributes; }
    public function get($key, $default = null) { return $this->attributes[$key] ?? $default; }
    public function toArray() { return $this->attributes; }
    public function __get($key) { return $this->attributes[$key] ?? null; }
    public function __set($key, $value) { $this->attributes[$key] = $value; }
    public function __isset($key) { return isset($this->attributes[$key]); }
    public function offsetExists($offset): bool { return isset($this->attributes[$offset]); }
    public function offsetGet($offset): mixed { return $this->attributes[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->attributes[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->attributes[$offset]); }
}
}

namespace Illuminate\Support\Facades {

use Illuminate\Database\Connection;

/** Static calls that go to an object of the container. */
abstract class Facade
{
    protected static function getFacadeAccessor() { \TlaPhp\unsupported(static::class . ' is not modelled'); }
    public static function getFacadeRoot() { $accessor = static::getFacadeAccessor(); return is_object($accessor) ? $accessor : app($accessor); }
    public static function __callStatic($method, $arguments) { return static::getFacadeRoot()->{$method}(...$arguments); }
}
class DB extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Database\DatabaseManager::class; } }
class Cache extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Cache\CacheManager::class; } }
class RateLimiter extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Cache\RateLimiter::class; } }
class Bus extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Bus\Dispatcher::class; } }
class Queue extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Queue\QueueManager::class; } }
class Event extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Events\Dispatcher::class; } }
class Log extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Log\Logger::class; } }
class App extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Foundation\Application::class; } }
class Auth extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Auth\AuthManager::class; } }
class Http extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Http\Client\Factory::class; } }
class Mail extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Mail\Mailer::class; } }
class Notification extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Notifications\ChannelManager::class; } }
class Schema extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Database\Schema\Builder::class; } }
class Config extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Config\Repository::class; } }
class Validator extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Validation\Factory::class; } }
class Session extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Session\Store::class; } }
class URL extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Routing\UrlGenerator::class; } }
class Redirect extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Routing\Redirector::class; } }
class Response extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Routing\ResponseFactory::class; } }
class View extends Facade { protected static function getFacadeAccessor() { return \Illuminate\View\Factory::class; } }
class Cookie extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Cookie\CookieJar::class; } }
class Crypt extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Encryption\Encrypter::class; } }
class Artisan extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Foundation\Console\Kernel::class; } }
class Hash extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Hashing\HashManager::class; } }
class Redis extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Redis\RedisManager::class; } }
class Gate extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Auth\Access\Gate::class; } }
class Response extends Facade { protected static function getFacadeAccessor() { return \Illuminate\Routing\ResponseFactory::class; } }
class Storage extends Facade
{
    protected static function getFacadeAccessor() { return \Illuminate\Filesystem\FilesystemManager::class; }
    /** The folder of the disk is emptied, as Laravel does it. */
    public static function fake($disk = null, array $config = []) { $adapter = static::getFacadeRoot()->disk($disk); $adapter->clean_(); return $adapter; }
    public static function persistentFake($disk = null, array $config = []) { return static::getFacadeRoot()->disk($disk); }
}
class Date { public static function __callStatic($method, $arguments) { return \Illuminate\Support\Carbon::{$method}(...$arguments); } }
}

namespace Illuminate\Filesystem {
/** The disks: files that every process sees, each call one step. The disk `local` and the others answer alike; Storage::fake() empties the disk. */
class FilesystemManager
{
    const IS_SHARED = true;
    public function disk($name = null) { return new FilesystemAdapter($name instanceof \BackedEnum ? $name->value : ($name ?: config('filesystems.default', 'local'))); }
    public function drive($name = null) { return $this->disk($name); }
    public function cloud() { return $this->disk(config('filesystems.cloud', 's3')); }
    public function build($config) { \TlaPhp\unsupported('Storage::build() is not modelled'); }
    public function __call($method, $arguments) { return $this->disk()->{$method}(...$arguments); }
}
class FilesystemAdapter
{
    private string $name;
    public function __construct(string $name)
    {
        $this->name = $name;
        if (config("filesystems.disks.{$name}.throw", false) === true) {
            \TlaPhp\unsupported("The disk {$name} has 'throw' => true: the exceptions of Flysystem are not modelled");
        }
    }
    /** @internal */
    public function clean_(): void { \TlaPhp\op('file', 'clean', [$this->name]); }
    private static function normal(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '..') {
                throw new \RuntimeException("Path traversal detected: {$path}");
            }
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
    private function call(string $command, array $arguments, bool $isRead = false) { return \TlaPhp\op($isRead ? 'file_read' : 'file', $command, [$this->name, ...$arguments]); }
    private static function text($contents): string
    {
        if (is_object($contents) || is_resource($contents)) {
            \TlaPhp\unsupported('Storing a file or a stream is not modelled: give the contents as a text');
        }

        return (string) $contents;
    }
    public function putFile($path, $file = null, $options = [])
    {
        if ($file === null || is_array($file)) {
            [$path, $file] = ['', $path];
        }
        return $file instanceof \Illuminate\Http\UploadedFile ? $this->putFileAs($path, $file, $file->hashName()) : \TlaPhp\unsupported('Storage::putFile() with something else than an uploaded file is not modelled');
    }
    public function putFileAs($path, $file, $name = null, $options = [])
    {
        if ($name === null || is_array($name)) {
            [$path, $file, $name] = ['', $path, $file];
        }
        $target = trim($path . '/' . $name, '/');
        return $this->put($target, $file instanceof \Illuminate\Http\UploadedFile ? $file->getContent() : $file) ? $target : false;
    }
    public function put($path, $contents, $options = []) { return $contents instanceof \Illuminate\Http\UploadedFile ? $this->putFile($path, $contents) : $this->call('put', [self::normal($path), self::text($contents)]); }
    public function get($path) { return $this->call('get', [self::normal($path)], true); }
    public function exists($path) { $path = self::normal($path); return $this->call('exists', [$path], true) || $this->directoryExists($path); }
    public function missing($path) { return !$this->exists($path); }
    public function fileExists($path) { return $this->call('exists', [self::normal($path)], true); }
    public function fileMissing($path) { return !$this->fileExists($path); }
    public function directoryExists($path) { return $this->call('directoryExists', [self::normal($path)], true); }
    public function directoryMissing($path) { return !$this->directoryExists($path); }
    public function delete($paths) { $done = true; foreach (is_array($paths) ? $paths : func_get_args() as $path) { $done = $this->call('delete', [self::normal($path)]) && $done; } return $done; }
    public function move($from, $to) { return $this->call('move', [self::normal($from), self::normal($to)]); }
    public function copy($from, $to) { return $this->call('copy', [self::normal($from), self::normal($to)]); }
    /** Laravel looks, reads and then writes: three steps, and what another process wrote between them is lost. */
    public function append($path, $data, $separator = PHP_EOL)
    {
        if ($this->fileExists($path)) {
            return $this->put($path, $this->get($path) . $separator . $data);
        }

        return $this->put($path, $data);
    }
    public function prepend($path, $data, $separator = PHP_EOL)
    {
        if ($this->fileExists($path)) {
            return $this->put($path, $data . $separator . $this->get($path));
        }

        return $this->put($path, $data);
    }
    public function size($path) { return $this->call('size', [self::normal($path)], true) ?? \TlaPhp\unsupported("size() of a file that is not there: Flysystem throws an exception that is not modelled ({$path})"); }
    public function lastModified($path) { return $this->call('time', [self::normal($path)], true) ?? \TlaPhp\unsupported("lastModified() of a file that is not there: Flysystem throws an exception that is not modelled ({$path})"); }
    public function files($directory = null, $recursive = false) { return $this->call('files', [self::normal((string) $directory), (bool) $recursive], true); }
    public function allFiles($directory = null) { return $this->files($directory, true); }
    public function directories($directory = null, $recursive = false) { return $this->call('directories', [self::normal((string) $directory), (bool) $recursive], true); }
    public function allDirectories($directory = null) { return $this->directories($directory, true); }
    public function makeDirectory($path) { return true; }
    public function deleteDirectory($directory) { return $this->call('deleteDirectory', [self::normal($directory)]); }
    public function path($path) { \TlaPhp\unsupported('path() is a place on the disk of one server: the files here are shared by all processes and have no such place'); }
    public function url($path) { return rtrim((string) config("filesystems.disks.{$this->name}.url", '/storage'), '/') . '/' . ltrim($path, '/'); }
    public function readStream($path) { \TlaPhp\unsupported('readStream() is not modelled; use get()'); }
    public function writeStream($path, $resource, array $options = []) { \TlaPhp\unsupported('writeStream() is not modelled; use put()'); }
}
}

namespace Illuminate\Hashing {
class HashManager
{
    public function make($value, array $options = []) { return \password_hash($value, PASSWORD_BCRYPT); }
    public function check($value, $hashedValue, array $options = []) { return \password_verify($value, $hashedValue); }
}
}

namespace Illuminate\Contracts\Config { interface Repository { const MODELLED_BY = \Illuminate\Config\Repository::class; } }
namespace Illuminate\Config {
class Repository implements \Illuminate\Contracts\Config\Repository
{
    const IS_SHARED = true;
    private array $items = [];
    private array $read = [];
    public function get($key, $default = null)
    {
        if (is_array($key)) {
            \TlaPhp\unsupported('Reading several configuration values at once is not modelled');
        }
        $container = \TlaPhp\Php\Container::get();
        if ($container->has("config.{$key}")) {
            return $container->make("config.{$key}");
        }
        [$file] = explode('.', $key);
        if (!isset($this->read[$file])) {
            $this->read[$file] = true;
            $this->items[$file] ??= \TlaPhp\returned("config/{$file}.php") ?? [];
        }
        $missing = new \stdClass();
        $value = data_get($this->items, $key, $missing);
        if ($value === $missing) {
            if (func_num_args() < 2) {
                \TlaPhp\unsupported("Nothing says what config('{$key}') is: add #[Bind('config.{$key}', ...)] to the scenario");
            }
            return value($default);
        }
        return $value;
    }
    public function set($key, $value = null) { foreach (is_array($key) ? $key : [$key => $value] as $name => $item) { \Illuminate\Support\Arr::set($this->items, $name, $item); $this->read[explode('.', $name)[0]] = true; } }
    public function has($key) { return $this->get($key, null) !== null; }
    public function string($key, $default = null) { return (string) $this->get(...func_get_args()); }
    public function integer($key, $default = null) { return (int) $this->get(...func_get_args()); }
    public function boolean($key, $default = null) { return (bool) $this->get(...func_get_args()); }
}
}


namespace Illuminate\Log {
/** Logs change nothing another process can see. */
class Logger implements \Psr\Log\LoggerInterface
{
    public function emergency($message, array $context = []): void {}
    public function alert($message, array $context = []): void {}
    public function critical($message, array $context = []): void {}
    public function error($message, array $context = []): void {}
    public function warning($message, array $context = []): void {}
    public function notice($message, array $context = []): void {}
    public function info($message, array $context = []): void {}
    public function debug($message, array $context = []): void {}
    public function log($level, $message, array $context = []): void {}
    public function channel($channel = null) { return $this; }
    public function stack(array $channels, $channel = null) { return $this; }
    public function withContext(array $context = []) { return $this; }
}
class LogManager extends Logger {}
}

namespace Illuminate\Contracts\Cache {
interface Repository { const MODELLED_BY = \Illuminate\Cache\Repository::class; }
interface Factory { const MODELLED_BY = \Illuminate\Cache\Repository::class; }
interface Lock {}
interface LockProvider { const MODELLED_BY = \Illuminate\Cache\Repository::class; }
class LockTimeoutException extends \Exception {}
}

namespace Illuminate\Cache {

class Lock implements \Illuminate\Contracts\Cache\Lock
{
    private string $name;
    private int $seconds;
    private string $owner;
    public function __construct(string $name, $seconds = 0, $owner = null) { [$this->name, $this->seconds, $this->owner] = [$name, $seconds instanceof \DateTimeInterface ? max(0, $seconds->getTimestamp() - time()) : (int) $seconds, $owner ?? substr(\TlaPhp\token(), 0, 16)]; }
    public function get($callback = null)
    {
        if (!\TlaPhp\op('lock_get', $this->name, $this->owner, $this->seconds)) {
            return false;
        }
        return $callback === null ? true : $this->during($callback);
    }
    private function during(callable $callback)
    {
        try {
            return $callback();
        } finally {
            $this->release();
        }
    }
    public function block($seconds, $callback = null)
    {
        $until = null;
        do {
            $answer = \TlaPhp\op('lock_block', $this->name, $this->owner, $this->seconds, (int) $seconds, $until);
            $until = $answer;
        } while (is_int($answer));
        if (!$answer) {
            \TlaPhp\note('A wait for a lock (block()) may time out: whoever has the lock may be slow, unless the lock runs out before the wait does.');
            throw new \Illuminate\Contracts\Cache\LockTimeoutException();
        }
        return $callback === null ? true : $this->during($callback);
    }
    public function release() { return \TlaPhp\op('lock_release', $this->name, $this->owner); }
    public function forceRelease() { \TlaPhp\op('lock_release', $this->name, null); }
    public function owner() { return $this->owner; }
    public function isOwnedByCurrentProcess() { return $this->isOwnedBy($this->owner); }
    public function isOwnedBy($owner) { return \TlaPhp\op('cache_lock_owner', $this->name) === $owner; }
    public function isLocked(): bool { return \TlaPhp\op('cache_lock_owner', $this->name) !== null; }
    public function betweenBlockedAttemptsSleepFor($milliseconds) { return $this; }
}

class Repository implements \Illuminate\Contracts\Cache\Repository, \Illuminate\Contracts\Cache\Factory, \Illuminate\Contracts\Cache\LockProvider
{
    const IS_SHARED = true;

    private static function seconds($ttl): ?int { return $ttl === null ? null : ($ttl instanceof \DateTimeInterface ? $ttl->getTimestamp() - time() : ($ttl instanceof \DateInterval ? now()->add($ttl)->getTimestamp() - time() : (int) $ttl)); }
    /** The store of config/cache.php when it is not the usual one. */
    private ?string $store = null;
    private ?string $kind = null;
    /** What Cache::memo() has read in this process, by name; null when this is not a memoizing repository. */
    private ?array $memo = null;
    /** What the store is made of. It is '' when nothing says that. */
    protected function kind_(): string
    {
        if ($this->kind === null) {
            $store = $this->store ?? config('cache.default', '');
            $this->kind = (string) ($store === '' ? '' : config("cache.stores.{$store}.driver", $store));
            if (!in_array($this->kind, ['', 'redis', 'database', 'file', 'array', 'memcached', 'dynamodb', 'octane', 'apc'], true)) {
                \TlaPhp\unsupported("The cache driver {$this->kind} is not modelled");
            }
            match ($this->kind) {
                'array' => \TlaPhp\note("The cache store 'array' belongs to one process and ends with it; here all processes share it."),
                'memcached', 'dynamodb', 'octane', 'apc' => \TlaPhp\note("The cache driver '{$this->kind}' is taken to answer as Redis does, except that a number stays a number."),
                default => null,
            };
        }
        return $this->kind;
    }
    protected function name($key): string { return ($this->store === null ? '' : "{$this->store}/") . ($key instanceof \BackedEnum ? $key->value : $key); }
    /** The cache is a table of the database, and so part of a transaction. */
    private function change(): void
    {
        if ($this->kind_() === 'database' && (new \Illuminate\Database\Connection())->transactionLevel() > 0) {
            \TlaPhp\note("The cache is changed inside a transaction, and its store is 'database': a rollback takes that change back, and others see it only after the commit. Here it is seen at once, and stays.");
        }
    }

    public function supportsTags() { return !in_array($this->kind_(), ['database', 'file', 'dynamodb', 'octane'], true); }
    public function tags($names)
    {
        if ($this->memo !== null) {
            \TlaPhp\unsupported('Cache::memo()->tags() is not modelled');
        }
        if (!$this->supportsTags()) {
            throw new \BadMethodCallException('This cache store does not support tagging.');
        }
        if ($this->kind_() === '') {
            \TlaPhp\note("Cache::tags() works with the stores redis, memcached and array only: nothing in config/cache.php says which one is used.");
        }
        return new TaggedCache(is_array($names) ? $names : func_get_args());
    }
    public function store($name = null)
    {
        $name = $name instanceof \BackedEnum ? $name->value : $name;
        if ($name === null || $name === config('cache.default', '')) {
            return $this->store === null ? $this : app(self::class);
        }
        $repository = new self();
        $repository->store = $name;
        return $repository;
    }
    public function driver($name = null) { return $this->store($name); }
    public function getStore() { return $this; }
    public function getDefaultDriver() { return config('cache.default', ''); }
    private function find($key): mixed
    {
        if ($this->memo !== null && array_key_exists($this->name($key), $this->memo)) {
            return $this->memo[$this->name($key)];
        }
        $kind = $this->kind_();
        $value = \TlaPhp\thaw(\TlaPhp\op('cache_get', $this->name($key), in_array($kind, ['database', 'file'], true)));
        // Redis keeps numbers as they are written, and does not say that they were numbers.
        $value = $kind === 'redis' && (is_int($value) || is_float($value)) ? (string) $value : $value;
        if ($this->memo !== null) {
            $this->memo[$this->name($key)] = $value;
        }

        return $value;
    }
    /** What this process remembered of a key is gone when it writes the key; what others write it does not see. */
    private function unmemo($key): void { if ($this->memo !== null) { unset($this->memo[$this->name($key)]); } }
    /** Reads through a memory of this process: only the first read of a key, also of one that is not there, goes to the store. */
    public function memo($driver = null)
    {
        $driver = $driver instanceof \BackedEnum ? $driver->value : ($driver ?? $this->getDefaultDriver());
        $binding = "cache.__memoized:{$driver}";
        app()->singletonIf($binding, function () use ($driver) {
            $repository = clone $this->store($driver);
            $repository->memo = [];

            return $repository;
        });

        return app()->make($binding);
    }
    public function get($key, $default = null) { return is_array($key) ? $this->many($key) : $this->find($key) ?? value($default); }
    public function many(array $keys) { $values = []; foreach ($keys as $key => $default) { [$key, $default] = is_int($key) ? [$default, null] : [$key, $default]; $values[$key] = $this->get($key, $default); } return $values; }
    public function getMultiple($keys, $default = null): iterable { $values = []; foreach ($keys as $key) { $values[$key] = $this->get($key, $default); } return $values; }
    public function has($key): bool { return $this->get($key) !== null; }
    public function missing($key) { return !$this->has($key); }
    public function put($key, $value, $ttl = null)
    {
        if (is_array($key)) {
            return $this->putMany($key, $value);
        }
        $seconds = self::seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return $this->forget($key);
        }
        $this->change();
        $this->unmemo($key);
        return \TlaPhp\op('cache_put', $this->name($key), \TlaPhp\freeze($value), $seconds);
    }
    public function set($key, $value, $ttl = null): bool { return $this->put($key, $value, $ttl); }
    public function putMany(array $values, $ttl = null) { $isDone = true; foreach ($values as $key => $value) { $isDone = $this->put($key, $value, $ttl) && $isDone; } return $isDone; }
    public function setMultiple($values, $ttl = null): bool { return $this->putMany(is_array($values) ? $values : iterator_to_array($values), $ttl); }
    public function add($key, $value, $ttl = null)
    {
        $seconds = self::seconds($ttl);
        if ($seconds === null) {
            // Without a time Laravel looks first and writes then: two steps, and another process can come between them.
            return $this->get($key) === null && $this->put($key, $value);
        }
        if ($seconds <= 0) {
            return false;
        }
        if ($this->memo !== null) {
            // The memoizing store has no add(): Laravel reads, and then writes.
            return $this->get($key) === null && $this->put($key, $value, $seconds);
        }
        $this->change();
        return \TlaPhp\op('cache_add', $this->name($key), \TlaPhp\freeze($value), $seconds);
    }
    public function forever($key, $value) { return $this->put($key, $value); }
    public function forget($key) { $this->change(); $this->unmemo($key); return \TlaPhp\op('cache_forget', $this->name($key)) || $this->kind_() === 'database'; }
    public function delete($key): bool { return $this->forget($key); }
    public function deleteMultiple($keys): bool { $isDone = true; foreach ($keys as $key) { $isDone = $this->forget($key) && $isDone; } return $isDone; }
    public function flush() { $this->change(); $this->memo = $this->memo === null ? null : []; return \TlaPhp\op('cache_flush', $this->name('')); }
    public function clear(): bool { return $this->flush(); }
    public function pull($key, $default = null) { $value = $this->get($key, $default); $this->forget($key); return $value; }
    public function increment($key, $value = 1)
    {
        $kind = $this->kind_();
        if ($kind === 'file') {
            // Read and written in two steps: this store can lose what another process adds.
            $kept = \TlaPhp\op('cache_get', $this->name($key));
            $seconds = $kept === null ? null : \TlaPhp\op('cache_ttl', $this->name($key));
            \TlaPhp\op('cache_put', $this->name($key), (int) $kept + $value, $seconds);
            return (int) $kept + $value;
        }
        $this->change();
        $this->unmemo($key);
        return \TlaPhp\op('cache_increment', $this->name($key), $value, $kind === 'database', ['database' => 'false', 'array' => 'cast', 'redis' => 'refuse'][$kind] ?? null);
    }
    public function decrement($key, $value = 1) { return $this->increment($key, -$value); }
    public function touch($key, $ttl = null)
    {
        $this->unmemo($key);
        $seconds = self::seconds($ttl);
        return $seconds !== null && $seconds <= 0 ? $this->forget($key) : \TlaPhp\op('cache_expire', $this->name($key), $seconds);
    }
    public function remember($key, $ttl, \Closure $callback)
    {
        $value = $this->get($key);
        if ($value !== null) {
            return $value;
        }
        $value = $callback();
        $this->put($key, $value, value($ttl, $value));
        return $value;
    }
    public function rememberForever($key, \Closure $callback) { return $this->remember($key, null, $callback); }
    public function sear($key, \Closure $callback) { return $this->rememberForever($key, $callback); }
    /** Fresh for $ttl[0] seconds; until $ttl[1] what is there is given, and made anew after the answer. */
    public function flexible($key, $ttl, $callback, $lock = null, $alwaysDefer = false)
    {
        [$made, $since] = [$this->get($key), $this->get("illuminate:cache:flexible:created:{$key}")];
        $make = function () use ($key, $ttl, $callback) {
            $value = value($callback);
            $this->putMany([$key => $value, "illuminate:cache:flexible:created:{$key}" => time()], $ttl[1]);
            return $value;
        };
        if ($made === null || $since === null) {
            return $make();
        }
        if ($since + self::seconds($ttl[0]) <= time()) {
            \TlaPhp\Php\Runtime::afterwards_(function () use ($key, $since, $make, $lock): void {
                $this->lock("illuminate:cache:flexible:lock:{$key}", $lock['seconds'] ?? 0, $lock['owner'] ?? null)->get(function () use ($key, $since, $make): void {
                    if ($this->get("illuminate:cache:flexible:created:{$key}") === $since) {
                        $make();
                    }
                });
            });
        }
        return $made;
    }
    public function lock($name, $seconds = 0, $owner = null)
    {
        if ($this->kind_() === 'array') {
            \TlaPhp\note("A lock of the store 'array' keeps its owner after its time is over; here it has none then, as in the other stores.");
        }
        return new Lock($this->name($name), $seconds, $owner);
    }
    public function restoreLock($name, $owner) { return $this->lock($name, 0, $owner); }
}
class CacheManager extends Repository {}
/** Entries with tags: their names hold a number for each tag, and flush() adds one to it. */
class TaggedCache extends Repository
{
    const IS_SHARED = false;
    private array $tags;
    public function flexible($key, $ttl, $callback, $lock = null, $alwaysDefer = false) { \TlaPhp\unsupported('Cache::flexible() with tags is not modelled'); }
    public function __construct(array $tags) { $this->tags = $tags; }
    protected function name($key): string { $name = 'tags'; foreach ($this->tags as $tag) { $name .= ':' . $tag . '=' . (\TlaPhp\op('cache_get', "tag:{$tag}") ?? 0); } return $name . ':' . parent::name($key); }
    public function flush() { foreach ($this->tags as $tag) { \TlaPhp\op('cache_increment', "tag:{$tag}", 1); } return true; }
    public function tags($names) { \TlaPhp\unsupported('Tags of tags are not modelled'); }
    public function lock($name, $seconds = 0, $owner = null) { \TlaPhp\unsupported('A lock with tags is not modelled'); }
}

class RateLimiter
{
    private static function name($key): string { return preg_replace('/&([a-z])[a-z]+;/i', '$1', htmlentities((string) ($key instanceof \BackedEnum ? $key->value : $key))); }
    private static function cache(): Repository { return app(Repository::class); }
    public function attempt($key, $maxAttempts, \Closure $callback, $decaySeconds = 60)
    {
        if ($this->tooManyAttempts($key, $maxAttempts)) {
            return false;
        }
        $result = $callback() ?? true;
        $this->hit($key, $decaySeconds);
        return $result;
    }
    public function tooManyAttempts($key, $maxAttempts)
    {
        if ($this->attempts($key) >= $maxAttempts) {
            if (self::cache()->has(self::name($key) . ':timer')) {
                return true;
            }
            $this->resetAttempts($key);
        }
        return false;
    }
    public function hit($key, $decaySeconds = 60) { return $this->increment($key, $decaySeconds); }
    /** Not one step: the last put() can undo what another process counted. */
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $key = self::name($key);
        $until = $decaySeconds instanceof \DateTimeInterface ? $decaySeconds->getTimestamp() : ($decaySeconds instanceof \DateInterval ? now()->add($decaySeconds)->getTimestamp() : time() + $decaySeconds);
        self::cache()->add("{$key}:timer", $until, $decaySeconds);
        $isAdded = self::cache()->add($key, 0, $decaySeconds);
        $hits = (int) self::cache()->increment($key, $amount);
        if (!$isAdded && $hits == $amount) {
            self::cache()->put($key, $amount, $decaySeconds);
        }
        return $hits;
    }
    public function decrement($key, $decaySeconds = 60, $amount = 1) { return $this->increment($key, $decaySeconds, -$amount); }
    public function attempts($key) { return self::cache()->get(self::name($key), 0); }
    public function resetAttempts($key) { return self::cache()->forget(self::name($key)); }
    public function remaining($key, $maxAttempts) { return max(0, $maxAttempts - $this->attempts($key)); }
    public function retriesLeft($key, $maxAttempts) { return $this->remaining($key, $maxAttempts); }
    public function clear($key) { $this->resetAttempts($key); self::cache()->forget(self::name($key) . ':timer'); }
    public function availableIn($key) { return max(0, (int) self::cache()->get(self::name($key) . ':timer') - time()); }
}
}

namespace Illuminate\Contracts\Queue {
interface ShouldQueue {}
interface ShouldQueueAfterCommit extends ShouldQueue {}
interface ShouldBeUnique {}
interface ShouldBeUniqueUntilProcessing extends ShouldBeUnique {}
interface ShouldBeEncrypted {}
interface Factory { const MODELLED_BY = \Illuminate\Queue\QueueManager::class; }
interface Queue { const MODELLED_BY = \Illuminate\Queue\QueueManager::class; }
interface Job {}
}
namespace Illuminate\Contracts\Bus {
interface Dispatcher { const MODELLED_BY = \Illuminate\Bus\Dispatcher::class; }
interface QueueingDispatcher extends Dispatcher { const MODELLED_BY = \Illuminate\Bus\Dispatcher::class; }
}
namespace Illuminate\Contracts\Events {
interface Dispatcher { const MODELLED_BY = \Illuminate\Events\Dispatcher::class; }
interface ShouldDispatchAfterCommit {}
interface ShouldHandleEventsAfterCommit {}
}
namespace Illuminate\Contracts\Broadcasting { interface ShouldBroadcast {} interface ShouldBroadcastNow extends ShouldBroadcast {} }
namespace Illuminate\Contracts\Container { interface Container { const MODELLED_BY = \Illuminate\Foundation\Application::class; } }
namespace Illuminate\Contracts\Foundation { interface Application extends \Illuminate\Contracts\Container\Container { const MODELLED_BY = \Illuminate\Foundation\Application::class; } }
namespace Illuminate\Contracts\Auth {
interface Authenticatable {}
interface Factory { const MODELLED_BY = \Illuminate\Auth\AuthManager::class; }
interface Guard { const MODELLED_BY = \Illuminate\Auth\AuthManager::class; }
interface MustVerifyEmail {}
}
namespace Illuminate\Contracts\Validation { interface ValidationRule {} interface InvokableRule {} interface Rule {} interface ImplicitRule extends Rule {} interface DataAwareRule {} interface ValidatorAwareRule {} interface Validator {} interface Factory { const MODELLED_BY = \Illuminate\Validation\Factory::class; } }

namespace Illuminate\Bus {
trait Queueable
{
    public $connection;
    public $queue;
    public $delay;
    public $afterCommit;
    public $middleware = [];
    public $uniqueLockOwner = '';
    public function through($middleware) { $this->middleware = \Illuminate\Support\Arr::wrap($middleware); return $this; }
    public $chained = [];
    public $chainConnection;
    public $chainQueue;
    public $chainCatchCallbacks;
    public function onConnection($connection) { $this->connection = $connection instanceof \UnitEnum ? ($connection->value ?? $connection->name) : $connection; return $this; }
    public function onQueue($queue) { $this->queue = $queue instanceof \UnitEnum ? ($queue->value ?? $queue->name) : $queue; return $this; }
    public function allOnConnection($connection) { $connection = $connection instanceof \UnitEnum ? ($connection->value ?? $connection->name) : $connection; $this->chainConnection = $connection; $this->connection = $connection; return $this; }
    public function allOnQueue($queue) { $queue = $queue instanceof \UnitEnum ? ($queue->value ?? $queue->name) : $queue; $this->chainQueue = $queue; $this->queue = $queue; return $this; }
    public function delay($delay) { $this->delay = $delay; return $this; }
    public function withoutDelay() { $this->delay = 0; return $this; }
    public function afterCommit() { $this->afterCommit = true; return $this; }
    public function beforeCommit() { $this->afterCommit = false; return $this; }
    public function chain($chain) { $this->chained = array_map(fn ($job) => \Illuminate\Foundation\Bus\PendingChain::inChain_($job), array_values((array) $chain)); return $this; }
    public function prependToChain($job) { foreach (array_reverse(\Illuminate\Support\Arr::wrap($job)) as $one) { array_unshift($this->chained, \Illuminate\Foundation\Bus\PendingChain::inChain_($one)); } return $this; }
    public function appendToChain($job) { foreach (\Illuminate\Support\Arr::wrap($job) as $one) { $this->chained[] = \Illuminate\Foundation\Bus\PendingChain::inChain_($one); } return $this; }
    public function dispatchNextJobInChain()
    {
        if (is_array($this->chained) && !empty($this->chained)) {
            $next = array_shift($this->chained);
            $next->chained = $this->chained;
            $next->onConnection($next->connection ?: $this->chainConnection);
            $next->onQueue($next->queue ?: $this->chainQueue);
            $next->chainConnection = $this->chainConnection;
            $next->chainQueue = $this->chainQueue;
            $next->chainCatchCallbacks = $this->chainCatchCallbacks;
            dispatch($next);
        }
    }
    public function invokeChainCatchCallbacks($e)
    {
        foreach ((array) $this->chainCatchCallbacks as $callback) {
            $callback($e);
        }
    }
}
trait Batchable
{
    public $batchId;
    private $fakeBatch;

    public function batch()
    {
        if ($this->fakeBatch) {
            return $this->fakeBatch;
        }
        if ($this->batchId) {
            return app(BatchRepository::class)->find($this->batchId);
        }
    }

    public function batching()
    {
        $batch = $this->batch();

        return $batch && !$batch->finished() && !$batch->cancelled();
    }

    public function withBatchId(string $batchId)
    {
        $this->batchId = $batchId;

        return $this;
    }
}

class Dispatcher implements \Illuminate\Contracts\Bus\QueueingDispatcher
{
    public function dispatch($command)
    {
        return $command instanceof \Illuminate\Contracts\Queue\ShouldQueue ? $this->toQueue($command) : $this->dispatchNow($command);
    }
    /** In the process that asks for it, once it has done everything else. */
    public function dispatchAfterResponse($command, $handler = null) { \TlaPhp\Php\Runtime::afterwards_(fn () => $command instanceof \Closure ? app()->call($command) : $this->dispatchSync($command)); }
    public function dispatchSync($command, $handler = null)
    {
        if ($command instanceof \Illuminate\Contracts\Queue\ShouldQueue && method_exists($command, 'onConnection')) {
            return $this->toQueue($command->onConnection('sync'));
        }
        return $this->dispatchNow($command);
    }
    public function dispatchNow($command, $handler = null)
    {
        $traits = \TlaPhp\traits($command::class);
        if (in_array(\Illuminate\Queue\InteractsWithQueue::class, $traits, true) && in_array(Queueable::class, $traits, true) && !$command->job) {
            $command->job = new \Illuminate\Queue\ModelledJob([], ['attempts' => 1], true);
        }
        return app()->call([$command, method_exists($command, 'handle') ? 'handle' : '__invoke']);
    }
    /** Jobs of such a queue appear with the commit of the transaction they were pushed in. */
    private static function isInDatabase(): bool
    {
        $name = config('queue.default', '');
        $isInDatabase = $name !== '' && config("queue.connections.{$name}.driver", $name) === 'database';
        \TlaPhp\note($isInDatabase ? 'The queue is a table of the database (queue.default): a job pushed in a transaction appears with its commit.' : 'The queue is outside of the database, as Redis is: a job pushed in a transaction can run before its commit.');
        return $isInDatabase;
    }
    /** After how long the queue gives a job to another worker. SQS decides that by itself. */
    public static function lease($job): array
    {
        $name = config('queue.default', '') ?: 'redis';
        $connection = config("queue.connections.{$name}", []) ?: null;
        $driver = $connection['driver'] ?? $name;
        if (!in_array($driver, ['database', 'redis', 'beanstalkd'], true)) {
            \TlaPhp\note("After how long the queue {$name} gives a job that is still running to another worker is not modelled.");
            return [];
        }
        return ['seconds' => (int) ($connection === null ? 90 : $connection['retry_after'] ?? 60), 'name' => 'retry_after', 'isOwn' => $driver === 'redis', 'timeout' => (int) ($job->timeout ?? 60) ?: null];
    }
    private static function isSync($job): bool
    {
        $connection = ($job->connection ?? null) ?: config('queue.default', '');
        $connection = $connection instanceof \BackedEnum ? $connection->value : $connection;
        return $connection !== '' && config("queue.connections.{$connection}.driver", $connection) === 'sync';
    }
    /** For bulk() of the queue: the job goes in as the connection pushes it, without a lock of a unique job. */
    public function toQueue_($job): mixed { return $this->toQueue($job); }
    private function toQueue($job): mixed
    {
        $queue = $job instanceof \Illuminate\Queue\CallQueuedListener ? $job->queue : ($job->queue ?? null);
        if ($queue !== null && $queue !== '' && $queue !== config('queue.connections.' . config('queue.default', 'database') . '.queue', 'default')) {
            \TlaPhp\note("The queue '{$queue}' is not told apart from the others: the model has one queue, and its workers take every job. A worker of Laravel takes only the queues it is started with (queue:work --queue=...). When each queue has a worker of its own, their jobs run at the same time: #[Scenario(workers: 2)] tries that.");
        }
        $isSync = self::isSync($job);
        $push = function () use ($job, $isSync) {
            if ($isSync) {
                return \Illuminate\Queue\Worker::runNow($job);
            }
            $delay = $job->delay ?? null;
            $delay = $delay instanceof \DateTimeInterface ? max(0, $delay->getTimestamp() - time()) : ($delay instanceof \DateInterval ? now()->add($delay)->getTimestamp() - time() : (int) $delay);
            $name = class_basename(method_exists($job, 'displayName') ? $job->displayName() : $job::class);
            $give = fn () => \TlaPhp\op('push', $name, ['runner' => \Illuminate\Queue\Worker::class, 'class' => $job::class, 'body' => \Illuminate\Queue\Worker::pack($job)], $delay, self::isInDatabase(), self::lease($job));
            return self::isInDatabase() ? $give() : \TlaPhp\Php\Model::ask_("give the queue {$name}", $give, fn () => new \RedisException('Connection lost'), false);
        };
        $connection = $isSync ? 'sync' : config('queue.default', 'database');
        if (($job->afterCommit ?? null) === true || (($job->afterCommit ?? null) === null && ($job instanceof \Illuminate\Contracts\Queue\ShouldQueueAfterCommit || config("queue.connections.{$connection}.after_commit", false)))) {
            if ($job instanceof \Illuminate\Contracts\Queue\ShouldBeUnique) {
                (new \Illuminate\Database\Connection())->afterRollBack(fn () => \Illuminate\Queue\Worker::releaseUnique($job));
            }
            (new \Illuminate\Database\Connection())->afterCommit($push);
            return null;
        }
        return $push();
    }
    public function chain($jobs = null)
    {
        $jobs = array_values($jobs instanceof \Illuminate\Support\Collection ? $jobs->all() : \Illuminate\Support\Arr::wrap($jobs));

        return new \Illuminate\Foundation\Bus\PendingChain(array_shift($jobs), $jobs);
    }
    public function batch($jobs) { return new PendingBatch(app(), \Illuminate\Support\Collection::wrap($jobs)); }
    public function findBatch(string $batchId) { return app(BatchRepository::class)->find($batchId); }
}

interface BatchRepository { const MODELLED_BY = DatabaseBatchRepository::class; }

class UpdatedBatchJobCounts
{
    public $pendingJobs;
    public $failedJobs;
    public function __construct(int $pendingJobs = 0, int $failedJobs = 0) { $this->pendingJobs = $pendingJobs; $this->failedJobs = $failedJobs; }
    public function allJobsHaveRanExactlyOnce() { return ($this->pendingJobs - $this->failedJobs) === 0; }
}

class BatchFactory
{
    public function make($repository, string $id, string $name, int $totalJobs, int $pendingJobs, int $failedJobs, array $failedJobIds, array $options, $createdAt, $cancelledAt, $finishedAt)
    {
        return new Batch(app(\Illuminate\Queue\QueueManager::class), $repository, $id, $name, $totalJobs, $pendingJobs, $failedJobs, $failedJobIds, $options, $createdAt, $cancelledAt, $finishedAt);
    }
}

/** Follows DatabaseBatchRepository of Laravel 13.48, step by step: the rows of job_batches are all that a batch is. */
class DatabaseBatchRepository implements BatchRepository
{
    protected $factory;
    protected $connection;
    protected $table;

    public function __construct()
    {
        $this->factory = new BatchFactory();
        $this->connection = new \Illuminate\Database\Connection();
        $this->table = config('queue.batching.table', 'job_batches');
    }

    public function get($limit = 50, $before = null)
    {
        $query = $this->connection->table($this->table)->orderByDesc('id')->limit($limit);
        if ($before) {
            $query->where('id', '<', $before);
        }

        return $query->get()->map(fn ($batch) => $this->toBatch($batch))->all();
    }

    public function find(string $batchId)
    {
        $batch = $this->connection->table($this->table)->where('id', $batchId)->first();
        if ($batch) {
            return $this->toBatch($batch);
        }
    }

    public function store(PendingBatch $batch)
    {
        $id = (string) \Illuminate\Support\Str::orderedUuid();
        $this->connection->table($this->table)->insert([
            'id' => $id,
            'name' => $batch->name,
            'total_jobs' => 0,
            'pending_jobs' => 0,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'options' => $this->serialize($batch->options),
            'created_at' => time(),
            'cancelled_at' => null,
            'finished_at' => null,
        ]);

        return $this->find($id);
    }

    public function incrementTotalJobs(string $batchId, int $amount)
    {
        $this->connection->table($this->table)->where('id', $batchId)->update([
            'total_jobs' => new \Illuminate\Database\Query\Expression('total_jobs + ' . $amount),
            'pending_jobs' => new \Illuminate\Database\Query\Expression('pending_jobs + ' . $amount),
            'finished_at' => null,
        ]);
    }

    public function decrementPendingJobs(string $batchId, string $jobId)
    {
        $values = $this->updateAtomicValues($batchId, function ($batch) use ($jobId): array {
            return [
                'pending_jobs' => $batch->pending_jobs - 1,
                'failed_jobs' => $batch->failed_jobs,
                'failed_job_ids' => json_encode(array_values(array_diff((array) json_decode($batch->failed_job_ids, true), [$jobId]))),
            ];
        });

        return new UpdatedBatchJobCounts($values['pending_jobs'], $values['failed_jobs']);
    }

    public function incrementFailedJobs(string $batchId, string $jobId)
    {
        $values = $this->updateAtomicValues($batchId, function ($batch) use ($jobId): array {
            return [
                'pending_jobs' => $batch->pending_jobs,
                'failed_jobs' => $batch->failed_jobs + 1,
                'failed_job_ids' => json_encode(array_values(array_unique(array_merge((array) json_decode($batch->failed_job_ids, true), [$jobId])))),
            ];
        });

        return new UpdatedBatchJobCounts($values['pending_jobs'], $values['failed_jobs']);
    }

    protected function updateAtomicValues(string $batchId, \Closure $callback)
    {
        return $this->connection->transaction(function () use ($batchId, $callback) {
            $batch = $this->connection->table($this->table)->where('id', $batchId)->lockForUpdate()->first();
            if ($batch === null) {
                return [];
            }
            $values = $callback($batch);
            $this->connection->table($this->table)->where('id', $batchId)->update($values);

            return $values;
        });
    }

    public function markAsFinished(string $batchId) { $this->connection->table($this->table)->where('id', $batchId)->update(['finished_at' => time()]); }
    public function cancel(string $batchId) { $this->connection->table($this->table)->where('id', $batchId)->update(['cancelled_at' => time(), 'finished_at' => time()]); }
    public function delete(string $batchId) { $this->connection->table($this->table)->where('id', $batchId)->delete(); }
    public function transaction(\Closure $callback) { return $this->connection->transaction(fn () => $callback()); }
    public function rollBack() { $this->connection->rollBack(0); }

    /** The callbacks are closures: they are kept as data, and found in their files again. */
    protected function serialize($value) { return json_encode(\TlaPhp\freeze($value)); }
    protected function unserialize($serialized) { return \TlaPhp\thaw(json_decode($serialized, true)); }

    protected function toBatch($batch)
    {
        return $this->factory->make(
            $this,
            $batch->id,
            $batch->name,
            (int) $batch->total_jobs,
            (int) $batch->pending_jobs,
            (int) $batch->failed_jobs,
            (array) json_decode($batch->failed_job_ids, true),
            $this->unserialize($batch->options),
            \Carbon\CarbonImmutable::createFromTimestamp($batch->created_at, date_default_timezone_get()),
            $batch->cancelled_at ? \Carbon\CarbonImmutable::createFromTimestamp($batch->cancelled_at, date_default_timezone_get()) : $batch->cancelled_at,
            $batch->finished_at ? \Carbon\CarbonImmutable::createFromTimestamp($batch->finished_at, date_default_timezone_get()) : $batch->finished_at
        );
    }

    public function getConnection() { return $this->connection; }
}

/** Follows Batch of Laravel 13.48. */
class Batch implements \Illuminate\Contracts\Support\Arrayable, \JsonSerializable
{
    protected $queue;
    protected $repository;
    public $id;
    public $name;
    public $totalJobs;
    public $pendingJobs;
    public $failedJobs;
    public $failedJobIds;
    public $options;
    public $createdAt;
    public $cancelledAt;
    public $finishedAt;

    public function __construct($queue, $repository, string $id, string $name, int $totalJobs, int $pendingJobs, int $failedJobs, array $failedJobIds, array $options, $createdAt, $cancelledAt = null, $finishedAt = null)
    {
        $this->queue = $queue;
        $this->repository = $repository;
        $this->id = $id;
        $this->name = $name;
        $this->totalJobs = $totalJobs;
        $this->pendingJobs = $pendingJobs;
        $this->failedJobs = $failedJobs;
        $this->failedJobIds = $failedJobIds;
        $this->options = $options;
        $this->createdAt = $createdAt;
        $this->cancelledAt = $cancelledAt;
        $this->finishedAt = $finishedAt;
    }

    public function fresh() { return $this->repository->find($this->id); }

    public function add($jobs)
    {
        $count = 0;
        $jobs = \Illuminate\Support\Collection::wrap($jobs)->map(function ($job) use (&$count) {
            $job = $job instanceof \Closure ? \Illuminate\Queue\CallQueuedClosure::create($job) : $job;
            if (is_array($job)) {
                $count += count($job);
                $chain = $this->prepareBatchedChain($job);
                $first = $chain->first();
                if (isset($this->options['queue'])) {
                    $first->allOnQueue($this->options['queue']);
                }
                if (isset($this->options['connection'])) {
                    $first->allOnConnection($this->options['connection']);
                }

                return $first->chain($chain->slice(1)->values()->all());
            }
            $job->withBatchId($this->id);
            $count++;

            return $job;
        });
        $this->repository->transaction(function () use ($jobs, $count): void {
            $this->repository->incrementTotalJobs($this->id, $count);
            $this->queue->connection($this->options['connection'] ?? null)->bulk($jobs->all(), '', $this->options['queue'] ?? null);
        });

        return $this->fresh();
    }

    protected function prepareBatchedChain(array $chain)
    {
        return (new \Illuminate\Support\Collection($chain))->map(function ($job) {
            $job = $job instanceof \Closure ? \Illuminate\Queue\CallQueuedClosure::create($job) : $job;

            return $job->withBatchId($this->id);
        });
    }

    public function processedJobs() { return $this->totalJobs - $this->pendingJobs; }
    public function progress() { return $this->totalJobs > 0 ? (int) round(($this->processedJobs() / $this->totalJobs) * 100) : 0; }

    public function recordSuccessfulJob(string $jobId)
    {
        $counts = $this->decrementPendingJobs($jobId);
        if ($this->isFirstJobProcessed($counts)) {
            event(new \Illuminate\Bus\Events\BatchStarted($this));
        }
        if ($this->hasProgressCallbacks()) {
            $this->invokeCallbacks('progress');
        }
        if ($counts->pendingJobs === 0) {
            $this->repository->markAsFinished($this->id);
            event(new \Illuminate\Bus\Events\BatchFinished($this->fresh() ?? $this));
        }
        if ($counts->pendingJobs === 0 && $this->hasThenCallbacks()) {
            $this->invokeCallbacks('then');
        }
        if ($counts->allJobsHaveRanExactlyOnce() && $this->hasFinallyCallbacks()) {
            $this->invokeCallbacks('finally');
        }
    }

    public function decrementPendingJobs(string $jobId) { return $this->repository->decrementPendingJobs($this->id, $jobId); }

    protected function invokeCallbacks(string $type, ?\Throwable $e = null): void
    {
        $batch = $this->fresh();
        foreach ($this->options[$type] ?? [] as $handler) {
            $this->invokeHandlerCallback($handler, $batch, $e);
        }
    }

    public function finished() { return $this->finishedAt !== null; }
    public function hasProgressCallbacks() { return isset($this->options['progress']) && !empty($this->options['progress']); }
    public function hasThenCallbacks() { return isset($this->options['then']) && !empty($this->options['then']); }
    public function allowsFailures() { return \Illuminate\Support\Arr::get($this->options, 'allowFailures', false) === true; }
    public function hasFailures() { return $this->failedJobs > 0; }

    public function recordFailedJob(string $jobId, $e)
    {
        $counts = $this->incrementFailedJobs($jobId);
        if ($this->isFirstJobProcessed($counts)) {
            event(new \Illuminate\Bus\Events\BatchStarted($this));
        }
        if ($counts->failedJobs === 1 && !$this->allowsFailures()) {
            $this->cancel($e);
        }
        if ($this->allowsFailures()) {
            if ($this->hasProgressCallbacks()) {
                $this->invokeCallbacks('progress', $e);
            }
            if ($this->hasFailureCallbacks()) {
                $this->invokeCallbacks('failure', $e);
            }
        }
        if ($counts->failedJobs === 1 && $this->hasCatchCallbacks()) {
            $this->invokeCallbacks('catch', $e);
        }
        if ($counts->allJobsHaveRanExactlyOnce() && $this->hasFinallyCallbacks()) {
            $this->invokeCallbacks('finally');
        }
    }

    public function incrementFailedJobs(string $jobId) { return $this->repository->incrementFailedJobs($this->id, $jobId); }
    protected function isFirstJobProcessed(UpdatedBatchJobCounts $counts): bool { return $this->totalJobs - $counts->pendingJobs + $counts->failedJobs === 1; }
    public function hasCatchCallbacks() { return isset($this->options['catch']) && !empty($this->options['catch']); }
    public function hasFailureCallbacks(): bool { return isset($this->options['failure']) && !empty($this->options['failure']); }
    public function hasFinallyCallbacks() { return isset($this->options['finally']) && !empty($this->options['finally']); }

    public function cancel(?\Throwable $exception = null)
    {
        $this->repository->cancel($this->id);
        event(new \Illuminate\Bus\Events\BatchCanceled($this->fresh() ?? $this, $exception));
    }

    public function canceled() { return $this->cancelled(); }
    public function cancelled() { return $this->cancelledAt !== null; }
    public function delete() { $this->repository->delete($this->id); }

    protected function invokeHandlerCallback($handler, Batch $batch, ?\Throwable $e = null)
    {
        try {
            $handler($batch, $e);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function toArray()
    {
        return ['id' => $this->id, 'name' => $this->name, 'totalJobs' => $this->totalJobs, 'pendingJobs' => $this->pendingJobs, 'processedJobs' => $this->processedJobs(), 'progress' => $this->progress(), 'failedJobs' => $this->failedJobs, 'options' => $this->options, 'createdAt' => $this->createdAt, 'cancelledAt' => $this->cancelledAt, 'finishedAt' => $this->finishedAt];
    }
    public function jsonSerialize(): array { return $this->toArray(); }
    public function __get($key) { return $this->options[$key] ?? null; }
}

/** Follows PendingBatch of Laravel 13.48. */
class PendingBatch
{
    protected $container;
    public $name = '';
    public $jobs;
    public $options = [];
    protected static $batchableClasses = [];

    public function __construct($container, \Illuminate\Support\Collection $jobs)
    {
        $this->container = $container;
        $this->jobs = $jobs->filter()->values()->each(function ($job): void {
            $this->ensureJobIsBatchable($job);
        });
    }

    public function add($jobs)
    {
        $jobs = is_iterable($jobs) ? $jobs : \Illuminate\Support\Arr::wrap($jobs);
        foreach ($jobs as $job) {
            $this->ensureJobIsBatchable($job);
            $this->jobs->push($job);
        }

        return $this;
    }

    protected function ensureJobIsBatchable($job): void
    {
        foreach (\Illuminate\Support\Arr::wrap($job) as $job) {
            if ($job instanceof PendingBatch || $job instanceof \Closure) {
                return;
            }
            if (!(static::$batchableClasses[$job::class] ?? false) && !in_array(Batchable::class, \TlaPhp\traits($job::class), true)) {
                static::$batchableClasses[$job::class] = false;

                throw new \RuntimeException(sprintf('Attempted to batch job [%s], but it does not use the Batchable trait.', $job::class));
            }
            static::$batchableClasses[$job::class] = true;
        }
    }

    public function before($callback) { $this->options['before'][] = $callback; return $this; }
    public function beforeCallbacks() { return $this->options['before'] ?? []; }
    public function progress($callback) { $this->options['progress'][] = $callback; return $this; }
    public function progressCallbacks() { return $this->options['progress'] ?? []; }
    public function then($callback) { $this->options['then'][] = $callback; return $this; }
    public function thenCallbacks() { return $this->options['then'] ?? []; }
    public function catch($callback) { $this->options['catch'][] = $callback; return $this; }
    public function catchCallbacks() { return $this->options['catch'] ?? []; }
    public function finally($callback) { $this->options['finally'][] = $callback; return $this; }
    public function finallyCallbacks() { return $this->options['finally'] ?? []; }

    public function allowFailures($param = true)
    {
        if (!is_bool($param)) {
            $param = \Illuminate\Support\Arr::wrap($param);
            foreach ($param as $callback) {
                if (is_callable($callback)) {
                    $this->options['failure'][] = $callback;
                }
            }
        }
        $this->options['allowFailures'] = !($param === false);

        return $this;
    }

    public function allowsFailures() { return \Illuminate\Support\Arr::get($this->options, 'allowFailures', false) === true; }
    public function failureCallbacks(): array { return $this->options['failure'] ?? []; }
    public function name(string $name) { $this->name = $name; return $this; }
    public function onConnection($connection) { $this->options['connection'] = $connection instanceof \UnitEnum ? ($connection->value ?? $connection->name) : $connection; return $this; }
    public function connection() { return $this->options['connection'] ?? null; }
    public function onQueue($queue) { $this->options['queue'] = $queue instanceof \UnitEnum ? ($queue->value ?? $queue->name) : $queue; return $this; }
    public function queue() { return $this->options['queue'] ?? null; }
    public function withOption(string $key, $value) { $this->options[$key] = $value; return $this; }
    public function when($value = null, ?callable $callback = null, ?callable $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $value ? ($callback($this, $value) ?? $this) : ($default === null ? $this : ($default($this, $value) ?? $this)); }
    public function unless($value = null, ?callable $callback = null, ?callable $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $this->when(!$value, $callback, $default); }

    public function dispatch()
    {
        $repository = app(BatchRepository::class);
        try {
            $batch = $this->store($repository);
            $batch = $batch->add($this->jobs);
        } catch (\Throwable $e) {
            if (isset($batch)) {
                $repository->delete($batch->id);
            }

            throw $e;
        }
        event(new \Illuminate\Bus\Events\BatchDispatched($batch));

        return $batch;
    }

    public function dispatchAfterResponse()
    {
        $repository = app(BatchRepository::class);
        $batch = $this->store($repository);
        if ($batch) {
            \TlaPhp\Php\Runtime::afterwards_(function () use ($batch): void {
                $this->dispatchExistingBatch($batch);
            });
        }

        return $batch;
    }

    protected function dispatchExistingBatch($batch)
    {
        try {
            $batch = $batch->add($this->jobs);
        } catch (\Throwable $e) {
            $batch->delete();

            throw $e;
        }
        event(new \Illuminate\Bus\Events\BatchDispatched($batch));
    }

    public function dispatchIf($boolean) { return value($boolean) ? $this->dispatch() : null; }
    public function dispatchUnless($boolean) { return !value($boolean) ? $this->dispatch() : null; }

    protected function store($repository)
    {
        $batch = $repository->store($this);
        foreach ($this->beforeCallbacks() as $handler) {
            try {
                $handler($batch);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $batch;
    }
}
}

namespace Illuminate\Bus\Events {
class BatchDispatched { public $batch; public function __construct($batch) { $this->batch = $batch; } }
class BatchStarted { public $batch; public function __construct($batch) { $this->batch = $batch; } }
class BatchFinished { public $batch; public function __construct($batch) { $this->batch = $batch; } }
class BatchCanceled { public $batch; public $exception; public function __construct($batch, $exception = null) { $this->batch = $batch; $this->exception = $exception; } }
}

namespace Illuminate\Foundation\Bus {
/** Follows PendingChain of Laravel 13.48. */
class PendingChain
{
    public $connection;
    public $queue;
    public $delay;
    public $catchCallbacks = [];
    public $job;
    public $chain;

    public function __construct($job, $chain)
    {
        $this->job = $job;
        $this->chain = $chain;
    }

    /** A job of a chain: a closure is a job made of it, and a batch is not modelled. */
    public static function inChain_($job)
    {
        if ($job instanceof \Illuminate\Bus\PendingBatch) {
            \TlaPhp\unsupported('A batch inside a chain is not modelled');
        }

        return $job instanceof \Closure ? \Illuminate\Queue\CallQueuedClosure::create($job) : $job;
    }

    public function onConnection($connection) { $this->connection = $connection instanceof \UnitEnum ? ($connection->value ?? $connection->name) : $connection; return $this; }
    public function onQueue($queue) { $this->queue = $queue instanceof \UnitEnum ? ($queue->value ?? $queue->name) : $queue; return $this; }
    public function delay($delay) { $this->delay = $delay; return $this; }
    public function prepend($job)
    {
        $jobs = array_map(fn ($one) => self::inChain_($one), \Illuminate\Support\Arr::wrap($job));
        if ($this->job) {
            array_unshift($this->chain, $this->job);
        }
        $this->job = array_shift($jobs);
        array_unshift($this->chain, ...$jobs);

        return $this;
    }
    public function append($job)
    {
        $jobs = array_map(fn ($one) => self::inChain_($one), \Illuminate\Support\Arr::wrap($job));
        if (!$this->job) {
            $this->job = array_shift($jobs);
        }
        array_push($this->chain, ...$jobs);

        return $this;
    }
    public function catch($callback) { $this->catchCallbacks[] = $callback; return $this; }
    public function catchCallbacks() { return $this->catchCallbacks ?? []; }
    public function when($value = null, ?callable $callback = null, ?callable $default = null) { $value = $value instanceof \Closure ? $value($this) : $value; return $value ? ($callback($this, $value) ?? $this) : ($default === null ? $this : ($default($this, $value) ?? $this)); }

    public function dispatch()
    {
        if (is_string($this->job)) {
            $firstJob = new $this->job(...func_get_args());
        } elseif ($this->job instanceof \Closure) {
            $firstJob = \Illuminate\Queue\CallQueuedClosure::create($this->job);
        } else {
            $firstJob = $this->job;
        }
        if ($this->connection) {
            $firstJob->chainConnection = $this->connection;
            $firstJob->connection = $firstJob->connection ?: $this->connection;
        }
        if ($this->queue) {
            $firstJob->chainQueue = $this->queue;
            $firstJob->queue = $firstJob->queue ?: $this->queue;
        }
        if ($this->delay) {
            $firstJob->delay ??= $this->delay;
        }
        $firstJob->chain($this->chain);
        $firstJob->chainCatchCallbacks = $this->catchCallbacks();

        return app(\Illuminate\Bus\Dispatcher::class)->dispatch($firstJob);
    }

    public function dispatchIf($boolean) { return value($boolean) ? $this->dispatch() : null; }
    public function dispatchUnless($boolean) { return !value($boolean) ? $this->dispatch() : null; }
}
}

namespace Illuminate\Bus {
}

namespace Illuminate\Foundation\Bus {
/** Laravel dispatches when this object is destroyed: here, when the statement that made it ends. */
class PendingDispatch
{
    private $job;
    private bool $isDone = false;
    private bool $isLast = false;
    public function __construct($job) { $this->job = $job; }
    private function change(string $method, array $arguments): static
    {
        if ($this->isDone) {
            \TlaPhp\unsupported('The job was dispatched when the statement with dispatch() ended; keeping the result in a variable and changing it later is not modelled');
        }
        $this->job->{$method}(...$arguments);
        return $this;
    }
    public function onConnection($connection) { return $this->change('onConnection', [$connection]); }
    public function onQueue($queue) { return $this->change('onQueue', [$queue]); }
    public function delay($delay) { return $this->change('delay', [$delay]); }
    public function afterCommit() { return $this->change('afterCommit', []); }
    public function beforeCommit() { return $this->change('beforeCommit', []); }
    public function chain($chain) { return $this->change('chain', [$chain]); }
    public function afterResponse($afterResponse = true) { $this->isLast = $afterResponse; return $this; }
    public function __destruct()
    {
        if (!$this->isDone) {
            $this->isDone = true;
            if ($this->job instanceof \Closure && !$this->isLast) {
                \TlaPhp\unsupported('Closures in a queue are not modelled');
            }
            self::send_($this->job, $this->isLast);
        }
    }
    /** Only here, and not in the bus, a job that is unique takes its lock. */
    public static function send_($job, bool $isLast = false): void
    {
        $isUnique = $job instanceof \Illuminate\Contracts\Queue\ShouldBeUnique;
        if ($isUnique) {
            $seconds = (int) (method_exists($job, 'uniqueFor') ? $job->uniqueFor() : ($job->uniqueFor ?? 0));
            $owner = \TlaPhp\token();
            if (!\TlaPhp\op('lock_get', \Illuminate\Queue\Worker::uniqueName($job), $owner, $seconds)) {
                return;
            }
            if (in_array(\Illuminate\Bus\Queueable::class, \TlaPhp\traits($job::class), true)) {
                $job->uniqueLockOwner = $owner;
            }
        }
        try {
            $bus = app(\Illuminate\Bus\Dispatcher::class);
            $isLast ? $bus->dispatchAfterResponse($job) : $bus->dispatch($job);
        } catch (\Throwable $error) {
            if ($isUnique) {
                \Illuminate\Queue\Worker::releaseUnique($job);
            }
            throw $error;
        }
    }
}
trait Dispatchable
{
    public static function dispatch(...$arguments) { return new PendingDispatch(new static(...$arguments)); }
    public static function dispatchIf($boolean, ...$arguments) { return value($boolean) ? new PendingDispatch(new static(...$arguments)) : new \Illuminate\Support\Fluent(); }
    public static function dispatchUnless($boolean, ...$arguments) { return static::dispatchIf(!value($boolean), ...$arguments); }
    public static function dispatchSync(...$arguments) { return app(\Illuminate\Bus\Dispatcher::class)->dispatchSync(new static(...$arguments)); }
    public static function withChain($chain) { return new PendingChain(static::class, $chain); }
    public static function dispatchAfterResponse(...$arguments) { app(\Illuminate\Bus\Dispatcher::class)->dispatchAfterResponse(new static(...$arguments)); }
}
trait DispatchesJobs { protected function dispatch($job) { return app(\Illuminate\Bus\Dispatcher::class)->dispatch($job); } }
}

namespace Illuminate\Foundation\Queue {
trait Queueable
{
    use \Illuminate\Foundation\Bus\Dispatchable, \Illuminate\Queue\InteractsWithQueue, \Illuminate\Bus\Queueable, \Illuminate\Queue\SerializesModels;
}
}

namespace Illuminate\Queue {

class MaxAttemptsExceededException extends \RuntimeException {}
class ManuallyFailedException extends \RuntimeException {}

trait SerializesModels {}
trait InteractsWithQueue
{
    public $job;
    public function attempts() { return $this->job === null ? 1 : $this->job->attempts(); }
    public function delete() { $this->job?->delete(); }
    public function fail($exception = null)
    {
        if (is_string($exception)) {
            $exception = new ManuallyFailedException($exception);
        }
        if ($exception !== null && !$exception instanceof \Throwable) {
            throw new \InvalidArgumentException('The fail method requires a string or an instance of Throwable.');
        }
        return $this->job?->fail($exception);
    }
    public function release($delay = 0) { return $this->job?->release($delay instanceof \DateTimeInterface ? max(0, $delay->getTimestamp() - time()) : $delay); }
}
/** The job as the worker sees it. */
class ModelledJob implements \Illuminate\Contracts\Queue\Job
{
    private array $body;
    private array $entry;
    /** Run by the process that dispatched it: there is no queue to put it back in. */
    private bool $isSync;
    private bool $isDeleted = false;
    private bool $isReleased = false;
    private bool $isFailed = false;
    public function __construct(array $body, array $entry, bool $isSync = false) { [$this->body, $this->entry, $this->isSync] = [$body, $entry, $isSync]; }
    public function attempts() { return $this->entry['attempts']; }
    private ?string $uuid = null;
    /** What the payload of a job of Laravel has as its uuid; made up from the number of the entry here. */
    public function uuid() { return $this->uuid ??= isset($this->entry['id']) ? sprintf('00000000-0000-4000-8000-%012d', $this->entry['id']) : (string) \Illuminate\Support\Str::uuid(); }
    public function isDeleted() { return $this->isDeleted; }
    public function isReleased() { return $this->isReleased; }
    public function isDeletedOrReleased() { return $this->isDeleted || $this->isReleased; }
    public function hasFailed() { return $this->isFailed; }
    public function delete() { $this->isDeleted = true; }
    public function release($delay = 0)
    {
        $this->isReleased = true;
        if (!$this->isSync) {
            \TlaPhp\op('job_release', $this->entry, (int) $delay);
        }
    }
    /** A model of the job is not there: it cannot be read, so failed() does not run either. */
    public function failUnread_(): void
    {
        $this->isFailed = $this->isDeleted = true;
        if (!$this->isSync) {
            \TlaPhp\op('job_fail', $this->entry);
        }
    }
    /** Laravel makes the job once more for failed(): it does not see what handle() changed. */
    public function fail($exception = null)
    {
        $this->isFailed = true;
        if ($this->isDeleted) {
            return;
        }
        if ($this->body === []) {
            \TlaPhp\unsupported('fail() in a job that dispatchNow() runs is not modelled');
        }
        $this->isDeleted = true;
        if (!$this->isSync) {
            \TlaPhp\op('job_fail', $this->entry);
        }
        $job = Worker::unpack($this->body);
        Worker::join($job, $this);
        if (!$job instanceof \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing) {
            Worker::unlock($job);
        }
        Worker::recordFailure($job, $this->uuid(), $exception);
        if (method_exists($job, 'failed')) {
            $job->failed($exception);
        }
    }
}

class QueueManager implements \Illuminate\Contracts\Queue\Factory, \Illuminate\Contracts\Queue\Queue
{
    public function connection($name = null) { return $this; }
    public function push($job, $data = '', $queue = null) { app(\Illuminate\Bus\Dispatcher::class)->dispatch($job); }
    public function bulk($jobs, $data = '', $queue = null) { foreach ((array) $jobs as $job) { app(\Illuminate\Bus\Dispatcher::class)->toQueue_($job); } }
    public function later($delay, $job, $data = '', $queue = null) { app(\Illuminate\Bus\Dispatcher::class)->dispatch($job->delay($delay)); }
}

/** Runs jobs as queue:work does. */
class Worker
{
    /** Methods of this stand-in that the real class does not have. */
    const INTERNAL = ['uniqueName', 'releaseUnique', 'pack', 'unpack', 'join', 'unlock', 'runNow', 'work', 'recordFailure'];
    public static function uniqueName($job): string { return 'unique_job:' . (method_exists($job, 'displayName') ? $job->displayName() : $job::class) . ':' . (method_exists($job, 'uniqueId') ? $job->uniqueId() : ($job->uniqueId ?? '')); }
    /** Only the lock that this job took, unless it cannot know which one that was. */
    public static function releaseUnique($job): void
    {
        $knows = in_array(\Illuminate\Bus\Queueable::class, \TlaPhp\traits($job::class), true);
        \TlaPhp\op('lock_release', self::uniqueName($job), $knows ? $job->uniqueLockOwner : null);
    }

    /** A job as the queue keeps it: models by their class and key when it uses SerializesModels. */
    public static function pack(object $job): array
    {
        // Of a listener, it is the event that says how its models are kept.
        $owner = $job instanceof CallQueuedListener ? (is_object($job->data[0] ?? null) ? $job->data[0] : null) : $job;
        $byKey = $owner !== null && in_array(SerializesModels::class, \TlaPhp\traits($owner::class), true);
        return \TlaPhp\freeze($job, function ($object) use ($byKey) {
            if ($byKey && $object instanceof \Illuminate\Database\Eloquent\Model) {
                return ['model', $object::class, $object->getKey()];
            }
            if ($byKey && $object instanceof \Illuminate\Database\Eloquent\Collection) {
                return ['models', $object->isEmpty() ? null : $object->first()::class, $object->modelKeys()];
            }
            return null;
        });
    }
    public static function unpack(array $body): object
    {
        return \TlaPhp\thaw($body, fn ($kept) => match ($kept[0]) {
            'model' => (new $kept[1]())->newQueryWithoutScopes()->findOrFail($kept[2]),
            'models' => $kept[1] === null ? new \Illuminate\Database\Eloquent\Collection() : (new $kept[1]())->newQueryWithoutScopes()->whereKey($kept[2])->get(),
        });
    }

    public static function join($job, ModelledJob $handle): void
    {
        if (property_exists($job, 'job')) {
            $job->job = $handle;
        }
    }
    /** The queue `sync`: the job runs here, and an error comes out of dispatch(). */
    public static function runNow($job): int
    {
        $body = self::pack($job);
        $handle = new ModelledJob($body, ['attempts' => 1], true);
        try {
            self::handle($body, $handle);
        } catch (\Throwable $error) {
            $handle->fail($error);
            throw $error;
        }
        return 0;
    }
    /** What CallQueuedHandler does with a job. */
    private static function handle(array $body, ModelledJob $handle): void
    {
        try {
            $job = self::unpack($body);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $error) {
            if ($body['#props']['uniqueLockOwner'] ?? '') {
                \TlaPhp\note('A unique job whose model is gone keeps its lock here until that runs out; Laravel gives it back.');
            }
            if ($body['#props']['deleteWhenMissingModels'] ?? false) {
                $handle->delete();
                return;
            }
            $handle->failUnread_();
            throw $error;
        }
        self::join($job, $handle);
        self::through($job, $handle);
        if (!$handle->isReleased() && !$job instanceof \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing) {
            self::unlock($job);
        }
        if (!$handle->hasFailed() && !$handle->isReleased()) {
            if (method_exists($job, 'dispatchNextJobInChain')) {
                $job->dispatchNextJobInChain();
            }
            if (method_exists($job, 'batch') && property_exists($job, 'batchId') && ($batch = $job->batch()) !== null) {
                $batch->recordSuccessfulJob($handle->uuid());
            }
        }
    }
    /** What CallQueuedHandler::failed() does before the failed() of the job: the batch and the callbacks of the chain. */
    public static function recordFailure($job, string $uuid, $exception): void
    {
        if (method_exists($job, 'batch') && property_exists($job, 'batchId') && ($batch = $job->batch()) !== null) {
            $batch->recordFailedJob($uuid, $exception);
        }
        if (method_exists($job, 'invokeChainCatchCallbacks')) {
            $job->invokeChainCatchCallbacks($exception);
        }
    }
    public static function work(array $body, int $attempts, array $entry): void
    {
        $handle = new ModelledJob($body, $entry);
        // What the job says in the queue, before its models are read.
        $kept = \TlaPhp\thaw($body, fn ($one) => null);
        $tries = self::tries($kept);
        if ($tries > 0 && $attempts > $tries) {
            $name = $kept instanceof CallQueuedListener ? $kept->class : $kept::class;
            if (!isset($kept->tries) && !method_exists($kept, 'tries')) {
                \TlaPhp\note("WARNING: a second delivery of {$name} did not run: it does not say how often it may be tried, and a worker of Laravel then takes it as failed (queue:work without --tries). With --tries=2 it runs again: give the job \$tries to see that");
            }
            $handle->fail(new MaxAttemptsExceededException("{$name} has been attempted too many times."));
            return;
        }
        try {
            self::handle($body, $handle);
        } catch (\Throwable $error) {
            if (!$handle->hasFailed() && $tries > 0 && $attempts >= $tries) {
                $handle->fail($error);
            }
            if (!$handle->isDeletedOrReleased() && !$handle->hasFailed()) {
                $handle->release(self::backoff($kept, $attempts));
            }
            throw $error;
        }
    }
    public static function unlock($job): void
    {
        if ($job instanceof \Illuminate\Contracts\Queue\ShouldBeUnique) {
            self::releaseUnique($job);
        }
    }
    private static function tries($job): int
    {
        if (isset($job->maxExceptions) || method_exists($job, 'retryUntil')) {
            \TlaPhp\unsupported('$maxExceptions and retryUntil() of a job are not modelled');
        }
        return (int) (method_exists($job, 'tries') ? $job->tries() : ($job->tries ?? 1));
    }
    private static function backoff($job, int $attempts): int
    {
        $backoff = $job === null ? 0 : (method_exists($job, 'backoff') ? $job->backoff() : ($job->backoff ?? 0));
        $steps = is_array($backoff) ? $backoff : explode(',', (string) $backoff);
        return (int) ($steps[$attempts - 1] ?? $steps[count($steps) - 1]);
    }
    private static function through($job, ModelledJob $handle): void
    {
        $attempts = $handle->attempts();
        $middleware = [...(method_exists($job, 'middleware') ? $job->middleware() : []), ...($job->middleware ?? [])];
        $holdsLock = $job instanceof \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing && ($attempts === 1 || ($job->uniqueLockOwner ?? '') !== '');
        $next = function ($job) use (&$holdsLock) {
            if ($holdsLock) {
                self::releaseUnique($job);
                $holdsLock = false;
            }
            return app()->call([$job, method_exists($job, 'handle') ? 'handle' : '__invoke']);
        };
        foreach (array_reverse($middleware) as $one) {
            $inner = $next;
            $next = fn ($job) => $one->handle($job, $inner);
        }
        try {
            $next($job);
        } finally {
            if ($holdsLock && !$handle->isReleased()) {
                self::releaseUnique($job);
            }
        }
    }
}
/** A closure as a job: it is kept as data, and found in its file again by the worker. */
class CallQueuedClosure implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Batchable, \Illuminate\Foundation\Bus\Dispatchable, InteractsWithQueue, \Illuminate\Bus\Queueable, SerializesModels;
    public $name = null;
    public $failureCallbacks = [];
    public $deleteWhenMissingModels = true;
    public $closure;
    public function __construct($closure) { $this->closure = $closure; }
    public static function create(\Closure $job) { return new self($job); }
    public function handle($container = null) { app()->call($this->closure, ['job' => $this]); }
    public function onFailure($callback) { $this->failureCallbacks[] = $callback; return $this; }
    public function failed($e) { foreach ($this->failureCallbacks as $callback) { $callback($e); } }
    public function displayName() { return ($this->name === null ? '' : "{$this->name} - ") . 'Closure'; }
    public function name($name) { $this->name = $name; return $this; }
}
class CallQueuedListener implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use InteractsWithQueue, \Illuminate\Bus\Queueable;
    public $class;
    public $method;
    public $data;
    public $tries;
    public $backoff;
    public $timeout;
    public $deleteWhenMissingModels;
    public function __construct($class, $method, $data)
    {
        [$this->class, $this->method, $this->data] = [$class, $method, $data];
        $listener = app($class);
        foreach (['ShouldBeUnique', 'ShouldBeEncrypted'] as $contract) {
            if (is_a($listener, "Illuminate\\Contracts\\Queue\\{$contract}")) {
                \TlaPhp\unsupported("A listener that implements {$contract} is not modelled");
            }
        }
        if (isset($listener->maxExceptions) || method_exists($listener, 'retryUntil')) {
            \TlaPhp\unsupported('$maxExceptions and retryUntil() of a listener are not modelled');
        }
        $this->tries = method_exists($listener, 'tries') ? $listener->tries(...$data) : ($listener->tries ?? null);
        $this->backoff = method_exists($listener, 'backoff') ? $listener->backoff(...$data) : ($listener->backoff ?? null);
        $this->timeout = $listener->timeout ?? null;
        $this->deleteWhenMissingModels = $listener->deleteWhenMissingModels ?? false;
        $this->delay = method_exists($listener, 'withDelay') ? $listener->withDelay(...array_slice($data, 0, 1)) : ($listener->delay ?? null);
        $this->connection = method_exists($listener, 'viaConnection') ? $listener->viaConnection(...array_slice($data, 0, 1)) : ($listener->connection ?? null);
        $this->queue = method_exists($listener, 'viaQueue') ? $listener->viaQueue(...array_slice($data, 0, 1)) : ($listener->queue ?? null);
        $this->middleware = [...(method_exists($listener, 'middleware') ? $listener->middleware(...$data) : []), ...($listener->middleware ?? [])];
        $this->afterCommit = $listener instanceof \Illuminate\Contracts\Queue\ShouldQueueAfterCommit ? true : ($listener->afterCommit ?? null);
    }
    public function displayName() { return $this->class; }
    public function handle()
    {
        $listener = app($this->class);
        if (property_exists($listener, 'job')) {
            $listener->job = $this->job;
        }
        $listener->{$this->method}(...array_values($this->data));
    }
    public function failed($error) { $listener = app($this->class); if (method_exists($listener, 'failed')) { $listener->failed(...[...array_values($this->data), $error]); } }
}
}


namespace Illuminate\Queue\Middleware {
class SkipIfBatchCancelled
{
    public function handle($job, $next)
    {
        if (method_exists($job, 'batch') && $job->batch()?->cancelled()) {
            return;
        }
        $next($job);
    }
}
class WithoutOverlapping
{
    private string $key;
    private $releaseAfter;
    private $expiresAfter;
    public function __construct($key = '', $releaseAfter = 0, $expiresAfter = 0) { [$this->key, $this->releaseAfter, $this->expiresAfter] = [(string) $key, $releaseAfter, $expiresAfter]; }
    public function releaseAfter($releaseAfter) { $this->releaseAfter = $releaseAfter; return $this; }
    public function expireAfter($expiresAfter) { $this->expiresAfter = $expiresAfter; return $this; }
    public function dontRelease() { $this->releaseAfter = null; return $this; }
    private bool $isShared = false;
    private string $prefix = 'overlap:';
    public function shared() { $this->isShared = true; return $this; }
    public function withPrefix(string $prefix) { $this->prefix = $prefix; return $this; }
    public function handle($job, $next)
    {
        $lock = new \Illuminate\Cache\Lock($this->prefix . ($this->isShared ? '' : (method_exists($job, 'displayName') ? $job->displayName() : $job::class) . ':') . $this->key, $this->expiresAfter instanceof \DateTimeInterface ? max(0, $this->expiresAfter->getTimestamp() - time()) : $this->expiresAfter);
        if ($lock->get()) {
            try {
                $next($job);
            } finally {
                $lock->release();
            }
        } elseif ($this->releaseAfter !== null) {
            $job->release($this->releaseAfter);
        }
    }
}
}

namespace Illuminate\Foundation\Events {
trait Dispatchable
{
    public static function dispatch(...$arguments) { return event(new static(...$arguments)); }
    public static function dispatchIf($boolean, ...$arguments) { return $boolean ? event(new static(...$arguments)) : null; }
}
}
namespace Illuminate\Broadcasting {
trait InteractsWithSockets { public function dontBroadcastToCurrentUser() { return $this; } public function toOthers() { return $this; } }
class Channel { public $name; public function __construct($name) { $this->name = (string) $name; } }
class PrivateChannel extends Channel {}
class PresenceChannel extends Channel {}
}

namespace Illuminate\Events {
class Dispatcher implements \Illuminate\Contracts\Events\Dispatcher
{
    const IS_SHARED = true;
    private array $listeners = [];
    private ?array $discovered = null;

    public function listen($events, $listener = null)
    {
        if ($events instanceof \Closure) {
            [$events, $listener] = [\TlaPhp\param_types($events, null)[0]['class'], $events];
        }
        foreach ((array) $events as $event) {
            $this->listeners[$event][] = $listener;
        }
    }
    public function until($event, $payload = []) { return $this->dispatch($event, $payload, true); }
    public function hasListeners($eventName) { return isset($this->listeners[$eventName]) || $this->find($eventName, false) !== []; }
    public function hasWildcardListeners($eventName) { return array_filter($this->find($eventName, false), fn ($one) => $one[1]) !== []; }
    public function subscribe($subscriber)
    {
        $subscriber = is_string($subscriber) ? app($subscriber) : $subscriber;
        $events = $subscriber->subscribe($this);
        if (is_array($events)) {
            foreach ($events as $event => $listeners) {
                foreach (\Illuminate\Support\Arr::wrap($listeners) as $listener) {
                    if (is_string($listener) && method_exists($subscriber, $listener)) {
                        $this->listen($event, [get_class($subscriber), $listener]);
                        continue;
                    }
                    $this->listen($event, $listener);
                }
            }
        }
    }
    public function forget($event) { unset($this->listeners[$event]); }

    /** What app/Listeners and EventServiceProvider say, as Laravel finds it. */
    private function discover(): array
    {
        $found = [];
        $provider = 'App\\Providers\\EventServiceProvider';
        if (class_exists($provider)) {
            $found = \TlaPhp\read_property(\TlaPhp\construct($provider, [app()]), 'listen') ?? [];
        }
        foreach (\TlaPhp\classes_in('app/Listeners') as $class) {
            foreach (get_class_methods($class) as $method) {
                if (!str_starts_with($method, 'handle') && $method !== '__invoke') {
                    continue;
                }
                foreach (\TlaPhp\param_types($class, $method)[0]['classes'] ?? [] as $event) {
                    $isKnown = in_array($class, $found[$event] ?? [], true) || in_array([$class, $method], $found[$event] ?? [], true);
                    if (!$isKnown) {
                        $found[$event][] = [$class, $method];
                    }
                }
            }
        }
        return $found;
    }

    public function dispatch($event, $payload = [], $halt = false)
    {
        if (is_object($event) && $event instanceof \Illuminate\Contracts\Events\ShouldDispatchAfterCommit) {
            (new \Illuminate\Database\Connection())->afterCommit(fn () => $this->send($event, [], $halt));
            return null;
        }
        return $this->send($event, $payload, $halt);
    }
    /** @return list<array{mixed, bool}> who listens to it, and whether by a name with `*` */
    private function find(string $name, bool $isClass): array
    {
        $this->discovered ??= $this->discover();
        $of = fn (string $one) => array_map(fn ($listener) => [$listener, false], [...($this->listeners[$one] ?? []), ...($this->discovered[$one] ?? [])]);
        $found = str_contains($name, '*') ? [] : $of($name);
        foreach (array_unique([...array_keys($this->listeners), ...array_keys($this->discovered)]) as $pattern) {
            if (str_contains($pattern, '*') && \Illuminate\Support\Str::is($pattern, $name)) {
                foreach ($of($pattern) as [$listener]) {
                    $found[] = [$listener, true];
                }
            }
        }
        foreach ($isClass ? class_implements($name) : [] as $interface) {
            array_push($found, ...$of($interface));
        }
        return $found;
    }
    private function send($event, $payload = [], bool $halt = false)
    {
        $name = is_object($event) ? $event::class : $event;
        $arguments = is_object($event) ? [$event] : (is_array($payload) ? $payload : ($payload === null ? [] : [$payload]));
        if ($event instanceof \Illuminate\Contracts\Broadcasting\ShouldBroadcast && (!method_exists($event, 'broadcastWhen') || $event->broadcastWhen())) {
            \TlaPhp\op('step', 'broadcast ' . class_basename($event));
        }
        $answers = [];
        foreach ($this->find($name, is_object($event)) as [$listener, $isWild]) {
            $answer = $this->tell_($listener, $isWild ? [$name, $arguments] : array_values($arguments));
            if ($halt && $answer !== null) {
                return $answer;
            }
            if ($answer === false) {
                break;
            }
            $answers[] = $answer;
        }
        return $halt ? null : $answers;
    }
    /** Runs a listener now, after the commit, or in the queue: as its class says. */
    public function tell_($listener, array $arguments)
    {
        if ($listener instanceof \Closure || (is_array($listener) && is_object($listener[0]))) {
            return $listener(...$arguments);
        }
        [$class, $method] = is_array($listener) ? $listener : (str_contains($listener, '@') ? explode('@', $listener) : [$listener, 'handle']);
        $method = method_exists($class, $method) ? $method : '__invoke';
        if (is_subclass_of($class, \Illuminate\Contracts\Queue\ShouldQueue::class)) {
            if (!method_exists($class, 'shouldQueue') || app($class)->shouldQueue($arguments[0])) {
                app(\Illuminate\Bus\Dispatcher::class)->dispatch(new \Illuminate\Queue\CallQueuedListener($class, $method, array_map(fn ($one) => is_object($one) ? clone $one : $one, $arguments)));
            }
            return null;
        }
        $object = app($class);
        if ((($object->afterCommit ?? null) || $object instanceof \Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit) && !in_array($method, ['creating', 'updating', 'saving', 'deleting', 'restoring', 'forceDeleting'], true)) {
            (new \Illuminate\Database\Connection())->afterCommit(function () use ($object, $method, $arguments): void { $object->{$method}(...$arguments); });
            return null;
        }
        return $object->{$method}(...$arguments);
    }
}
}

namespace Illuminate\Contracts\Mail { interface Mailable {} interface Factory {} }
namespace Illuminate\Mail\Mailables {
class Address { public $address; public $name; public function __construct(string $address, ?string $name = null) { $this->address = $address; $this->name = $name; } }
class Envelope
{
    public $subject;
    public function __construct($from = null, $to = [], $cc = [], $bcc = [], $replyTo = [], $subject = null, $tags = [], $metadata = [], $using = []) { $this->subject = $subject; }
    public function __call($method, $arguments) { return $this; }
}
class Content
{
    public function __construct($view = null, $html = null, $text = null, $markdown = null, $with = [], $htmlString = null) {}
    public function __call($method, $arguments) { return $this; }
}
class Headers { public function __construct($messageId = null, array $references = [], array $text = []) {} public function __call($method, $arguments) { return $this; } }
class Attachment
{
    public static function fromPath($path) { return new static(); }
    public static function fromStorage($path) { return new static(); }
    public static function fromStorageDisk($disk, $path) { return new static(); }
    public static function fromData($data, $name = null) { return new static(); }
    public function __call($method, $arguments) { return $this; }
}
}
namespace Illuminate\Mail {
/** Sending is what the model does: build the message, which may ask the database, then one step outside. */
class Mailable implements \Illuminate\Contracts\Mail\Mailable
{
    use \Illuminate\Bus\Queueable;
    /** The builder methods (subject(), view(), with(), attach()...) say what the message looks like, which changes nothing here. */
    public function __call($method, $arguments) { return $this; }
    public function send($mailer)
    {
        if (method_exists($this, 'build')) {
            app()->call([$this, 'build']);
        }
        foreach (['envelope', 'content', 'headers', 'attachments'] as $method) {
            if (method_exists($this, $method)) {
                $this->{$method}();
            }
        }
        \TlaPhp\Php\Model::ask_('send mail ' . class_basename($this), fn () => \TlaPhp\op('record', 'mail', static::class), fn () => new \Symfony\Component\Mailer\Exception\TransportException('The mail server did not answer'));
    }
    public function queue($queue = null)
    {
        $job = new SendQueuedMailable($this);
        if (isset($this->delay)) {
            $job->delay = $this->delay;
        }

        return app(\Illuminate\Bus\Dispatcher::class)->toQueue_($job);
    }
    public function later($delay, $queue = null)
    {
        $job = new SendQueuedMailable($this);
        $job->delay = $delay;

        return app(\Illuminate\Bus\Dispatcher::class)->toQueue_($job);
    }
}
/** The job of a mailable that is queued. */
class SendQueuedMailable implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable, \Illuminate\Queue\InteractsWithQueue, \Illuminate\Queue\SerializesModels;
    public $mailable;
    public $tries;
    public $timeout;
    public $backoff;
    public $maxExceptions;
    public $failOnTimeout = false;
    public function __construct($mailable)
    {
        $this->mailable = $mailable;
        $this->tries = property_exists($mailable, 'tries') ? $mailable->tries : null;
        $this->timeout = property_exists($mailable, 'timeout') ? $mailable->timeout : null;
        $this->backoff = property_exists($mailable, 'backoff') ? $mailable->backoff : null;
        $this->maxExceptions = property_exists($mailable, 'maxExceptions') ? $mailable->maxExceptions : null;
        $this->afterCommit = property_exists($mailable, 'afterCommit') ? $mailable->afterCommit : null;
        $this->connection = property_exists($mailable, 'connection') ? $mailable->connection : null;
        $this->queue = property_exists($mailable, 'queue') ? $mailable->queue : null;
        $this->delay = property_exists($mailable, 'delay') ? $mailable->delay : null;
        $this->middleware = property_exists($mailable, 'middleware') ? $mailable->middleware : [];
    }
    public function handle() { $this->mailable->send(app(Mailer::class)); }
    public function failed($e) { if (method_exists($this->mailable, 'failed')) { $this->mailable->failed($e); } }
    public function displayName() { return get_class($this->mailable); }
}
class Mailer
{
    const IS_SHARED = true;
    public function mailer($name = null) { return $this; }
    public function to($users) { return (new PendingMail($this))->to($users); }
    public function cc($users) { return (new PendingMail($this))->cc($users); }
    public function bcc($users) { return (new PendingMail($this))->bcc($users); }
    public function send($view, array $data = [], $callback = null)
    {
        if ($view instanceof \Illuminate\Contracts\Mail\Mailable) {
            return $view instanceof \Illuminate\Contracts\Queue\ShouldQueue ? $view->queue() : $view->send($this);
        }
        \TlaPhp\unsupported('Mail::send() with a view and a closure is not modelled: send a Mailable');
    }
    public function sendNow($mailable, array $data = [], $callback = null) { return $mailable->send($this); }
    public function queue($view, $queue = null)
    {
        if (!$view instanceof \Illuminate\Contracts\Mail\Mailable) {
            throw new \InvalidArgumentException('Only mailables may be queued.');
        }

        return $view->queue($queue);
    }
    public function later($delay, $view, $queue = null)
    {
        if (!$view instanceof \Illuminate\Contracts\Mail\Mailable) {
            throw new \InvalidArgumentException('Only mailables may be queued.');
        }

        return $view->later($delay, $queue);
    }
    public function raw($text, $callback) { \TlaPhp\unsupported('Mail::raw() is not modelled: send a Mailable'); }
}
class PendingMail
{
    private $mailer;
    public function __construct($mailer = null) { $this->mailer = $mailer ?? new Mailer(); }
    public function to($users) { return $this; }
    public function cc($users) { return $this; }
    public function bcc($users) { return $this; }
    public function locale($locale) { return $this; }
    public function send($mailable) { return $this->mailer->send($mailable); }
    public function sendNow($mailable) { return $this->mailer->sendNow($mailable); }
    public function queue($mailable) { return $this->mailer->queue($mailable); }
    public function later($delay, $mailable) { return $this->mailer->later($delay, $mailable); }
}
}

namespace Illuminate\Notifications\Events {
class NotificationSending { public $notifiable; public $notification; public $channel; public function __construct($notifiable, $notification, $channel) { [$this->notifiable, $this->notification, $this->channel] = [$notifiable, $notification, $channel]; } }
class NotificationSent { public $notifiable; public $notification; public $channel; public $response; public function __construct($notifiable, $notification, $channel, $response = null) { [$this->notifiable, $this->notification, $this->channel, $this->response] = [$notifiable, $notification, $channel, $response]; } }
class NotificationFailed { public $notifiable; public $notification; public $channel; public $data; public function __construct($notifiable, $notification, $channel, $data = []) { [$this->notifiable, $this->notification, $this->channel, $this->data] = [$notifiable, $notification, $channel, $data]; } }
class NotificationSkipped { public $notifiable; public $notification; public $channel; public function __construct($notifiable, $notification, $channel) { [$this->notifiable, $this->notification, $this->channel] = [$notifiable, $notification, $channel]; } }
}
namespace Illuminate\Notifications\Messages {
class MailMessage { public function __call($method, $arguments) { return $this; } }
class DatabaseMessage { public $data; public function __construct(array $data = []) { $this->data = $data; } }
}
namespace Illuminate\Notifications {
class Notification
{
    use \Illuminate\Bus\Queueable;
    public $id;
    public $locale;
    public function locale($locale) { $this->locale = $locale; return $this; }
}
class DatabaseNotification extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'notifications';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['data' => 'array', 'read_at' => 'datetime'];
    public function notifiable() { return $this->morphTo(); }
    public function markAsRead() { if ($this->read_at === null) { $this->forceFill(['read_at' => $this->freshTimestamp()])->save(); } }
    public function markAsUnread() { if ($this->read_at !== null) { $this->forceFill(['read_at' => null])->save(); } }
    public function read() { return $this->read_at !== null; }
    public function unread() { return $this->read_at === null; }
}
trait HasDatabaseNotifications
{
    public function notifications() { return $this->morphMany(DatabaseNotification::class, 'notifiable')->latest(); }
    public function readNotifications() { return $this->notifications()->whereNotNull('read_at'); }
    public function unreadNotifications() { return $this->notifications()->whereNull('read_at'); }
}
trait RoutesNotifications
{
    public function notify($instance) { app(ChannelManager::class)->send($this, $instance); }
    public function notifyNow($instance, ?array $channels = null) { app(ChannelManager::class)->sendNow($this, $instance, $channels); }
    public function routeNotificationFor($driver, $notification = null)
    {
        if (method_exists($this, $method = 'routeNotificationFor' . \Illuminate\Support\Str::studly($driver))) {
            return $this->{$method}($notification);
        }

        return match ($driver) {
            'database' => $this->notifications(),
            'mail' => $this->email,
            default => null,
        };
    }
}
trait Notifiable { use HasDatabaseNotifications, RoutesNotifications; }
class AnonymousNotifiable
{
    public $routes = [];
    public function route($channel, $route) { $this->routes[$channel] = $route; return $this; }
    public function notify($notification) { app(ChannelManager::class)->send($this, $notification); }
    public function notifyNow($notification, ?array $channels = null) { app(ChannelManager::class)->sendNow($this, $notification, $channels); }
    public function routeNotificationFor($driver) { return $this->routes[$driver] ?? null; }
}
/** The job of a notification that is queued: one for each person and channel. */
class SendQueuedNotifications implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable, \Illuminate\Queue\SerializesModels;
    public $notifiables;
    public $notification;
    public $channels;
    public $tries;
    public $timeout;
    public $backoff;
    public $maxExceptions;
    public function __construct($notifiables, $notification, ?array $channels = null)
    {
        $this->notifiables = $notifiables;
        $this->notification = $notification;
        $this->channels = $channels;
        $this->tries = property_exists($notification, 'tries') ? $notification->tries : null;
        $this->timeout = property_exists($notification, 'timeout') ? $notification->timeout : null;
        $this->backoff = property_exists($notification, 'backoff') ? $notification->backoff : null;
        $this->maxExceptions = property_exists($notification, 'maxExceptions') ? $notification->maxExceptions : null;
        $this->afterCommit = property_exists($notification, 'afterCommit') ? $notification->afterCommit : null;
    }
    public function handle() { app(ChannelManager::class)->sendNow($this->notifiables, $this->notification, $this->channels); }
    public function displayName() { return get_class($this->notification); }
    public function failed($e) { if (method_exists($this->notification, 'failed')) { $this->notification->failed($e); } }
}
class ChannelManager
{
    const IS_SHARED = true;
    public function route($channel, $route) { return (new AnonymousNotifiable())->route($channel, $route); }
    public function driver($name = null) { return $this; }
    private static function format_($notifiables)
    {
        if ($notifiables instanceof \Illuminate\Support\Collection) {
            return $notifiables->all();
        }

        return is_array($notifiables) ? $notifiables : [$notifiables];
    }
    public function send($notifiables, $notification)
    {
        if ($notification instanceof \Illuminate\Contracts\Queue\ShouldQueue) {
            return $this->queueNotification($notifiables, $notification);
        }
        $this->sendNow($notifiables, $notification);
    }
    protected function queueNotification($notifiables, $notification)
    {
        $original = clone $notification;
        foreach (self::format_($notifiables) as $notifiable) {
            $id = (string) \Illuminate\Support\Str::uuid();
            foreach ((array) $original->via($notifiable) as $channel) {
                $notification = clone $original;
                if (!$notification->id) {
                    $notification->id = $id;
                }
                $connection = $notification->connection;
                if (method_exists($notification, 'viaConnections')) {
                    $connection = $notification->viaConnections()[$channel] ?? $connection;
                }
                $queue = $notification->queue;
                if (method_exists($notification, 'viaQueues')) {
                    $queue = $notification->viaQueues()[$channel] ?? $queue;
                }
                $delay = method_exists($notification, 'withDelay') ? ($notification->withDelay($notifiable, $channel) ?? null) : ($notification->delay ?? null);
                $middleware = $notification->middleware ?? [];
                if (method_exists($notification, 'middleware')) {
                    $middleware = array_merge($notification->middleware($notifiable, $channel), $middleware);
                }
                $job = (new SendQueuedNotifications($notifiable, $notification, [$channel]))
                    ->onConnection($connection)
                    ->onQueue($queue)
                    ->delay(is_array($delay) ? ($delay[$channel] ?? null) : $delay)
                    ->through($middleware);
                app(\Illuminate\Bus\Dispatcher::class)->dispatch($job);
            }
        }
    }
    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $original = clone $notification;
        foreach (self::format_($notifiables) as $notifiable) {
            if (empty($viaChannels = $channels ?: $original->via($notifiable))) {
                continue;
            }
            $id = (string) \Illuminate\Support\Str::uuid();
            foreach ((array) $viaChannels as $channel) {
                if (!($notifiable instanceof AnonymousNotifiable && $channel === 'database')) {
                    $this->sendToNotifiable($notifiable, $id, clone $original, $channel);
                }
            }
        }
    }
    protected function sendToNotifiable($notifiable, $id, $notification, $channel)
    {
        if (!$notification->id) {
            $notification->id = $id;
        }
        $events = app(\Illuminate\Events\Dispatcher::class);
        if ((method_exists($notification, 'shouldSend') && $notification->shouldSend($notifiable, $channel) === false) || $events->until(new Events\NotificationSending($notifiable, $notification, $channel)) === false) {
            $events->dispatch(new Events\NotificationSkipped($notifiable, $notification, $channel));

            return;
        }
        try {
            $response = $this->deliver_($notifiable, $notification, $channel);
        } catch (\Throwable $exception) {
            $events->dispatch(new Events\NotificationFailed($notifiable, $notification, $channel, ['exception' => $exception]));

            throw $exception;
        }
        if (method_exists($notification, 'afterSending')) {
            $notification->afterSending($notifiable, $channel, $response);
        }
        $events->dispatch(new Events\NotificationSent($notifiable, $notification, $channel, $response));
    }
    /** What a channel does: its own class runs its own code, the database gets a row, and the others make one call outside. */
    private function deliver_($notifiable, $notification, $channel)
    {
        if (class_exists($channel)) {
            return app($channel)->send($notifiable, $notification);
        }
        \TlaPhp\op('record', 'notifications', $notification::class);
        if ($channel === 'database') {
            $data = method_exists($notification, 'toDatabase') ? $notification->toDatabase($notifiable) : (method_exists($notification, 'toArray') ? $notification->toArray($notifiable) : throw new \RuntimeException('Notification is missing toDatabase / toArray method.'));

            return $notifiable->routeNotificationFor('database', $notification)->create([
                'id' => $notification->id,
                'type' => method_exists($notification, 'databaseType') ? $notification->databaseType($notifiable) : get_class($notification),
                'data' => is_array($data) ? $data : $data->data,
                'read_at' => null,
            ]);
        }
        if ($channel === 'mail') {
            $message = $notification->toMail($notifiable);
            if (!$notifiable->routeNotificationFor('mail', $notification) && !$message instanceof \Illuminate\Mail\Mailable) {
                return;
            }
            if ($message instanceof \Illuminate\Mail\Mailable) {
                return $message->send(app(\Illuminate\Mail\Mailer::class));
            }
            \TlaPhp\Php\Model::ask_('send mail ' . class_basename($notification), fn () => \TlaPhp\op('record', 'mail', $notification::class), fn () => new \Symfony\Component\Mailer\Exception\TransportException('The mail server did not answer'));

            return;
        }
        if (!in_array($channel, ['broadcast', 'slack', 'vonage', 'nexmo'], true)) {
            \TlaPhp\unsupported("The notification channel {$channel} is not modelled: a class of your own can be a channel");
        }
        \TlaPhp\op('step', "send notification {$channel} " . class_basename($notification));
    }
}
}

namespace Illuminate\Auth {
class AuthenticationException extends \Exception { public function __construct($message = 'Unauthenticated.') { parent::__construct($message); } }
class AuthManager implements \Illuminate\Contracts\Auth\Factory, \Illuminate\Contracts\Auth\Guard
{
    const IS_SHARED = true;
    private $user = null;
    public function guard($name = null) { return $this; }
    public function user() { return $this->user; }
    public function id() { return $this->user?->getKey(); }
    public function check() { return $this->user !== null; }
    public function guest() { return $this->user === null; }
    public function setUser($user) { $this->user = $user; return $this; }
    public function login($user, $remember = false) { $this->user = $user; }
    public function logout() { $this->user = null; }
    public function hasUser() { return $this->user !== null; }
    public function viaRemember() { return false; }
    public function loginUsingId($id, $remember = false) { $user = $this->model_()::query()->whereKey($id)->first(); if ($user === null) { return false; } $this->login($user, $remember); return $user; }
    public function onceUsingId($id) { return $this->loginUsingId($id); }
    /** The model of the provider `users`, found by everything but the password. */
    private function model_(): string
    {
        $model = config('auth.providers.users.model', 'App\\Models\\User');
        return class_exists($model) ? $model : \TlaPhp\unsupported("There is no {$model}, which config('auth.providers.users.model') names: Auth::login() takes a user");
    }
    private function find_(array $credentials)
    {
        $given = array_filter($credentials, fn ($key) => !str_contains($key, 'password'), ARRAY_FILTER_USE_KEY);
        if ($given === []) {
            return null;
        }
        $query = $this->model_()::query();
        foreach ($given as $key => $value) {
            is_array($value) ? $query->whereIn($key, $value) : ($value instanceof \Closure ? $value($query) : $query->where($key, $value));
        }
        $user = $query->first();
        return $user !== null && isset($credentials['password']) && app(\Illuminate\Hashing\HashManager::class)->check($credentials['password'], $user->getAttribute('password') ?? '') ? $user : null;
    }
    public function validate(array $credentials = []) { return $this->find_($credentials) !== null; }
    public function attempt(array $credentials = [], $remember = false) { $user = $this->find_($credentials); if ($user === null) { return false; } $this->login($user, $remember); return true; }
    public function once(array $credentials = []) { return $this->attempt($credentials); }
}
}
namespace Illuminate\Auth\Events {
class Registered { public $user; public function __construct($user) { $this->user = $user; } }
class Verified { public $user; public function __construct($user) { $this->user = $user; } }
class PasswordReset { public $user; public function __construct($user) { $this->user = $user; } }
}
namespace Illuminate\Contracts\Redis { interface Factory { const MODELLED_BY = \Illuminate\Redis\RedisManager::class; } }
namespace Illuminate\Redis {
/**
 * The connections of Laravel: phpredis, its default, or Predis, as `database.redis.client` says. All of them are one server here.
 * The commands on texts, hashes, lists, sets and sorted sets are one step each; transaction() runs its commands in one.
 */
class RedisManager implements \Illuminate\Contracts\Redis\Factory
{
    use \TlaPhp\Php\RedisCommands, \TlaPhp\Php\RedisStructures;
    const FLAVOR = 'phpredis';
    const LARAVEL = true;
    const MISSING = null;
    const NUMBERS = true;
    const IS_SHARED = true;
    protected function flavor(): string { return config('database.redis.client', 'phpredis') === 'predis' ? 'predis' : 'phpredis'; }
    public function connection($name = null) { return $name === null || $name === 'default' ? $this : \TlaPhp\unsupported('Only the default connection of Redis is modelled'); }
    public function set($key, $value, $expireResolution = null, $expireTTL = null, $flag = null)
    {
        $done = $this->set_($key, $value, ...self::options_(array_values(array_filter([$expireResolution, $expireTTL, $flag], fn ($word) => $word !== null))));

        return $this->flavor() === 'predis' ? ($done ? \Predis\Response\Status::get('OK') : null) : $done;
    }
    public function eval($script, $numberOfKeys, ...$arguments)
    {
        $ran = \Illuminate\Redis\Scripts::run($this, $script, $numberOfKeys, $arguments);
        if ($ran !== null) {
            return $ran[0];
        }

        return count($arguments) === 2 && $numberOfKeys === 1 ? $this->release_($script, ...$arguments) : \TlaPhp\unsupported('This script in Redis is not modelled, except the one that deletes a key if it has a value, and those of Redis::throttle() and Redis::funnel()');
    }
    public function command($method, array $parameters = []) { return $this->{$method}(...$parameters); }
    public function setnx($key, $value) { return (int) $this->set_($key, $value, null, 'NX'); }
    public function pipeline(?callable $callback = null) { return $this->batch_(false, $callback); }
    public function transaction(?callable $callback = null) { return $this->batch_(true, $callback); }
    public function multi() { return $this->flavor() === 'predis' ? \TlaPhp\unsupported('Redis::multi() is that of phpredis; with Predis use Redis::transaction()') : $this->batch_(true, null); }
    private function batch_(bool $isAtomic, ?callable $callback)
    {
        $batch = new ModelledBatch($this, $isAtomic);
        if ($callback === null) {
            return $batch;
        }
        $callback($batch);

        return $batch->exec();
    }
    public function throttle($name = '') { return new Limiters\DurationLimiterBuilder($this, $name); }
    public function funnel($name = '') { return new Limiters\ConcurrencyLimiterBuilder($this, $name); }
    public function watch($keys) { \TlaPhp\unsupported('WATCH is not modelled: use a transaction, or a script that does it in one step'); }
}
/** What `pipeline()` and `transaction()` give to the callback: pipelined commands run in order, each in a step of its own; those of a transaction all in one. */
class ModelledBatch
{
    private $connection;
    private bool $isAtomic;
    private array $results = [];
    public function __construct($connection, bool $isAtomic)
    {
        $this->connection = $connection;
        $this->isAtomic = $isAtomic;
        if ($isAtomic) {
            $connection->holdStart();
        }
    }
    public function __call($method, $arguments)
    {
        if (!$this->isAtomic) {
            $this->results[] = $this->connection->{$method}(...$arguments);

            return $this;
        }
        $before = $this->connection->heldCount();
        if (!$this->connection->holdText($method, $arguments)) {
            $this->connection->{$method}(...$arguments);
        }
        if ($this->connection->heldCount() === $before) {
            \TlaPhp\unsupported("{$method}() inside a transaction of Redis is not modelled");
        }

        return $this;
    }
    public function exec() { return $this->isAtomic ? $this->connection->holdEnd() : $this->results; }
    public function discard() { if ($this->isAtomic) { $this->connection->holdEnd(); } return true; }
}
/** The scripts that Laravel itself sends: those of its limiters. They run here as the server runs them, in one step. */
class Scripts
{
    public static function run($connection, string $script, int $keys, array $arguments): mixed
    {
        $plain = preg_replace('/\s+/', '', $script);
        $names = array_slice($arguments, 0, $keys);
        $rest = array_slice($arguments, $keys);
        if ($plain === preg_replace('/\s+/', '', self::DURATION)) {
            return [\TlaPhp\op('redis', 'durationAcquire', ['redis:' . $names[0], (string) $rest[0], (string) $rest[1], (string) $rest[2], (string) $rest[3]])];
        }
        if ($plain === preg_replace('/\s+/', '', self::DURATION_LEFT)) {
            return [\TlaPhp\op('redis', 'durationLeft', ['redis:' . $names[0], (string) $rest[0], (string) $rest[1], (string) $rest[2], (string) $rest[3]])];
        }
        if ($plain === preg_replace('/\s+/', '', self::SLOTS)) {
            return [\TlaPhp\op('redis', 'slotTake', [array_map(fn ($name) => 'redis:' . $name, $names), (string) $rest[0], (string) $rest[1], (string) $rest[2]])];
        }

        return null;
    }
    const DURATION = <<<'LUA'
local function reset()
    redis.call('HMSET', KEYS[1], 'start', ARGV[2], 'end', ARGV[2] + ARGV[3], 'count', 1)
    return redis.call('EXPIRE', KEYS[1], ARGV[3] * 2)
end

if redis.call('EXISTS', KEYS[1]) == 0 then
    return {reset(), ARGV[2] + ARGV[3], ARGV[4] - 1}
end

if ARGV[1] >= redis.call('HGET', KEYS[1], 'start') and ARGV[1] <= redis.call('HGET', KEYS[1], 'end') then
    return {
        tonumber(redis.call('HINCRBY', KEYS[1], 'count', 1)) <= tonumber(ARGV[4]),
        redis.call('HGET', KEYS[1], 'end'),
        ARGV[4] - redis.call('HGET', KEYS[1], 'count')
    }
end

return {reset(), ARGV[2] + ARGV[3], ARGV[4] - 1}
LUA;
    const DURATION_LEFT = <<<'LUA'

if redis.call('EXISTS', KEYS[1]) == 0 then
    return {ARGV[2] + ARGV[3], tonumber(ARGV[4])}
end

if ARGV[1] >= redis.call('HGET', KEYS[1], 'start') and ARGV[1] <= redis.call('HGET', KEYS[1], 'end') then
    return {
        redis.call('HGET', KEYS[1], 'end'),
        ARGV[4] - redis.call('HGET', KEYS[1], 'count')
    }
end

return {ARGV[2] + ARGV[3], tonumber(ARGV[4])}
LUA;
    const SLOTS = <<<'LUA'
for index, value in pairs(redis.call('mget', unpack(KEYS))) do
    if not value then
        redis.call('set', KEYS[index], ARGV[3], "EX", ARGV[2])
        return ARGV[1]..index
    end
end
LUA;
}
}
namespace Illuminate\Contracts\Redis { class LimiterTimeoutException extends \Exception {} }
namespace Illuminate\Redis\Limiters {
use Illuminate\Contracts\Redis\LimiterTimeoutException;
class DurationLimiterBuilder
{
    public $maxLocks;
    public $decay;
    public $timeout = 3;
    public $sleep = 750;
    public $connection;
    public $name;
    public function __construct($connection, $name) { $this->connection = $connection; $this->name = $name; }
    public function allow($maxLocks) { $this->maxLocks = $maxLocks; return $this; }
    public function every($decay) { $this->decay = $decay instanceof \DateTimeInterface ? max(0, $decay->getTimestamp() - time()) : ($decay instanceof \DateInterval ? now()->add($decay)->getTimestamp() - time() : $decay); return $this; }
    public function block($timeout) { $this->timeout = $timeout; return $this; }
    public function sleep($sleep) { $this->sleep = $sleep; return $this; }
    public function then(callable $callback, ?callable $failure = null)
    {
        try {
            return (new DurationLimiter($this->connection, $this->name, $this->maxLocks, $this->decay))->block($this->timeout, $callback, $this->sleep);
        } catch (LimiterTimeoutException $e) {
            if ($failure) {
                return $failure($e);
            }

            throw $e;
        }
    }
}
class DurationLimiter
{
    public $decaysAt;
    public $remaining;
    private $redis;
    private $name;
    private $maxLocks;
    private $decay;
    public function __construct($redis, $name, $maxLocks, $decay) { [$this->redis, $this->name, $this->maxLocks, $this->decay] = [$redis, $name, $maxLocks, $decay]; }
    public function block($timeout, $callback = null, $sleep = 750)
    {
        $starting = now()->getTimestamp();
        while (!$this->acquire()) {
            if (now()->getTimestamp() - $timeout >= $starting) {
                throw new LimiterTimeoutException();
            }
            \Illuminate\Support\Sleep::usleep($sleep * 1000);
        }
        if (is_callable($callback)) {
            return $callback();
        }

        return true;
    }
    public function acquire()
    {
        $results = $this->redis->eval(\Illuminate\Redis\Scripts::DURATION, 1, $this->name, microtime(true), time(), $this->decay, $this->maxLocks);
        $this->decaysAt = $results[1];
        $this->remaining = max(0, $results[2]);

        return (bool) $results[0];
    }
    public function tooManyAttempts()
    {
        [$this->decaysAt, $this->remaining] = $this->redis->eval(\Illuminate\Redis\Scripts::DURATION_LEFT, 1, $this->name, microtime(true), time(), $this->decay, $this->maxLocks);

        return $this->remaining <= 0;
    }
    public function clear() { $this->redis->del($this->name); }
}
class ConcurrencyLimiterBuilder
{
    public $limit;
    public $releaseAfter = 60;
    public $timeout = 3;
    public $sleep = 250;
    public $connection;
    public $name;
    public function __construct($connection, $name) { $this->connection = $connection; $this->name = $name; }
    public function limit($limit) { $this->limit = $limit; return $this; }
    public function releaseAfter($releaseAfter) { $this->releaseAfter = $releaseAfter instanceof \DateTimeInterface ? max(0, $releaseAfter->getTimestamp() - time()) : $releaseAfter; return $this; }
    public function block($timeout) { $this->timeout = $timeout; return $this; }
    public function sleep($sleep) { $this->sleep = $sleep; return $this; }
    public function then(callable $callback, ?callable $failure = null)
    {
        try {
            return (new ConcurrencyLimiter($this->connection, $this->name, $this->limit, $this->releaseAfter))->block($this->timeout, $callback, $this->sleep);
        } catch (LimiterTimeoutException $e) {
            if ($failure) {
                return $failure($e);
            }

            throw $e;
        }
    }
}
class ConcurrencyLimiter
{
    private $redis;
    private $name;
    private $maxLocks;
    private $releaseAfter;
    public function __construct($redis, $name, $maxLocks, $releaseAfter) { [$this->redis, $this->name, $this->maxLocks, $this->releaseAfter] = [$redis, $name, $maxLocks, $releaseAfter]; }
    public function block($timeout, $callback = null, $sleep = 250)
    {
        $starting = now()->getTimestamp();
        $id = \Illuminate\Support\Str::random(20);
        while (!$slot = $this->acquire($id)) {
            if (now()->getTimestamp() - $timeout >= $starting) {
                throw new LimiterTimeoutException();
            }
            \Illuminate\Support\Sleep::usleep($sleep * 1000);
        }
        if (is_callable($callback)) {
            try {
                $result = $callback();
                $this->release($slot, $id);

                return $result;
            } catch (\Throwable $exception) {
                $this->release($slot, $id);

                throw $exception;
            }
        }

        return true;
    }
    protected function acquire($id)
    {
        $slots = array_map(fn ($i) => $this->name . $i, range(1, $this->maxLocks));

        return $this->redis->eval(\Illuminate\Redis\Scripts::SLOTS, count($slots), ...[...$slots, $this->name, $this->releaseAfter, $id]);
    }
    protected function release($key, $id)
    {
        $this->redis->eval('if redis.call("get",KEYS[1])==ARGV[1] then return redis.call("del",KEYS[1]) else return 0 end', 1, $key, $id);
    }
}
}
namespace Illuminate\Contracts\Auth\Access { interface Gate { const MODELLED_BY = \Illuminate\Auth\Access\Gate::class; } }
namespace Illuminate\Auth\Access {
class Response
{
    private bool $allowed;
    private $message;
    public function __construct($allowed, $message = '', $code = null) { $this->allowed = $allowed; $this->message = $message; }
    public static function allow($message = null, $code = null) { return new static(true, $message, $code); }
    public static function deny($message = null, $code = null) { return new static(false, $message, $code); }
    public function allowed() { return $this->allowed; }
    public function denied() { return !$this->allowed; }
    public function message() { return $this->message; }
    public function authorize() { return $this->allowed ? $this : throw new AuthorizationException($this->message ?? 'This action is unauthorized.'); }
}
trait HandlesAuthorization
{
    protected function allow($message = null, $code = null) { return Response::allow($message, $code); }
    protected function deny($message = null, $code = null) { return Response::deny($message, $code); }
}
/** Abilities written with define(), and policies: those of policy() and App\Policies\ModelPolicy. */
class Gate implements \Illuminate\Contracts\Auth\Access\Gate
{
    const IS_SHARED = true;
    private array $abilities = [];
    private array $policies = [];
    private array $before = [];
    private array $after = [];
    private $user = null;
    public function define($ability, $callback) { $this->abilities[$ability instanceof \UnitEnum ? ($ability->value ?? $ability->name) : $ability] = $callback; return $this; }
    public function policy($class, $policy) { $this->policies[$class] = $policy; return $this; }
    public function before(callable $callback) { $this->before[] = $callback; return $this; }
    public function after(callable $callback) { $this->after[] = $callback; return $this; }
    public function has($ability) { return isset($this->abilities[$ability]); }
    public function forUser($user) { $gate = clone $this; $gate->user = $user; return $gate; }
    public function getPolicyFor($class)
    {
        $class = is_object($class) ? $class::class : (string) $class;
        $policy = $this->policies[$class] ?? null;
        if ($policy === null && class_exists($class)) {
            $short = str_contains($class, '\\Models\\') ? substr($class, strpos($class, '\\Models\\') + 8) : class_basename($class);
            foreach (['App\\Policies\\' . $short . 'Policy', 'App\\Policies\\' . class_basename($class) . 'Policy', 'App\\Models\\Policies\\' . $short . 'Policy'] as $name) {
                if (class_exists($name)) {
                    $policy = $name;
                    break;
                }
            }
        }
        return $policy === null ? null : app($policy);
    }
    public function inspect($ability, $arguments = [])
    {
        $ability = $ability instanceof \UnitEnum ? ($ability->value ?? $ability->name) : $ability;
        $arguments = is_array($arguments) ? array_values($arguments) : [$arguments];
        $user = $this->user ?? app(\Illuminate\Auth\AuthManager::class)->user();
        $result = $this->ask($user, $ability, $arguments);
        // The callbacks after it always run; what they answer counts only when nothing else did.
        foreach ($this->after as $callback) {
            if ($user === null && !self::takesGuests($callback, null)) {
                continue;
            }
            $afterResult = $callback($user, $ability, $result, $arguments);
            $result ??= $afterResult;
        }
        return $result instanceof Response ? $result : ($result ? Response::allow() : Response::deny());
    }
    private static function takesGuests($target, $method): bool { return \TlaPhp\param_types($target, $method)[0]['isNullable'] ?? false; }
    private function ask($user, string $ability, array $arguments)
    {
        foreach ($this->before as $callback) {
            if ($user === null && !self::takesGuests($callback, null)) {
                continue;
            }
            $result = $callback($user, $ability, $arguments);
            if ($result !== null) {
                return $result;
            }
        }
        $policy = isset($arguments[0]) && (is_object($arguments[0]) || is_string($arguments[0])) ? $this->getPolicyFor($arguments[0]) : null;
        if ($policy === null) {
            $callback = $this->abilities[$ability] ?? null;
            if (is_string($callback) || is_array($callback)) {
                \TlaPhp\unsupported('Only closures are modelled in Gate::define()');
            }
            // An ability that nobody can decide gives null, not false: the callbacks after it see that.
            return $callback === null || ($user === null && !self::takesGuests($callback, null)) ? null : $callback($user, ...$arguments);
        }
        $method = \Illuminate\Support\Str::camel($ability);
        if (method_exists($policy, 'before') && ($user !== null || self::takesGuests($policy, 'before'))) {
            $result = $policy->before($user, $ability, ...$arguments);
            if ($result !== null) {
                return $result;
            }
        }
        if (!method_exists($policy, $method) || ($user === null && !self::takesGuests($policy, $method))) {
            return null;
        }
        return $policy->{$method}($user, ...(is_string($arguments[0]) ? array_slice($arguments, 1) : $arguments));
    }
    public function check($abilities, $arguments = []) { foreach (is_array($abilities) ? $abilities : [$abilities] as $ability) { if (!$this->inspect($ability, $arguments)->allowed()) { return false; } } return true; }
    public function any($abilities, $arguments = []) { foreach (is_array($abilities) ? $abilities : [$abilities] as $ability) { if ($this->check($ability, $arguments)) { return true; } } return false; }
    public function none($abilities, $arguments = []) { return !$this->any($abilities, $arguments); }
    public function allows($ability, $arguments = []) { return $this->check($ability, $arguments); }
    public function denies($ability, $arguments = []) { return !$this->check($ability, $arguments); }
    public function authorize($ability, $arguments = []) { return $this->inspect($ability, $arguments)->authorize(); }
    public function allowIf($condition, $message = null, $code = null) { return (new Response((bool) value($condition), $message))->authorize(); }
    public function denyIf($condition, $message = null, $code = null) { return (new Response(!value($condition), $message))->authorize(); }
}
}
namespace Illuminate\Foundation\Support\Providers {
class EventServiceProvider extends \Illuminate\Support\ServiceProvider { protected $listen = []; public function boot() {} }
class AuthServiceProvider extends \Illuminate\Support\ServiceProvider
{
    protected $policies = [];
    public function register() { $this->registerPolicies(); }
    public function registerPolicies() { foreach ($this->policies as $class => $policy) { app(\Illuminate\Auth\Access\Gate::class)->policy($class, $policy); } }
}
}
namespace Illuminate\Foundation\Auth {
class User extends \Illuminate\Database\Eloquent\Model implements \Illuminate\Contracts\Auth\Authenticatable
{
    public function can($abilities, $arguments = []) { return app(\Illuminate\Auth\Access\Gate::class)->forUser($this)->check($abilities, $arguments); }
    public function canAny($abilities, $arguments = []) { return app(\Illuminate\Auth\Access\Gate::class)->forUser($this)->any($abilities, $arguments); }
    public function cant($abilities, $arguments = []) { return !$this->can($abilities, $arguments); }
    public function cannot($abilities, $arguments = []) { return !$this->can($abilities, $arguments); }
    public function getAuthIdentifier() { return $this->getKey(); }
}
}
namespace Illuminate\Auth\Access { class AuthorizationException extends \Exception { public function __construct($message = 'This action is unauthorized.') { parent::__construct($message); } } }

namespace Illuminate\Container {
class ContextualBindingBuilder
{
    private array $concrete;
    private $needs;
    public function __construct(array $concrete) { $this->concrete = $concrete; }
    public function needs($abstract) { $this->needs = $abstract; return $this; }
    public function give($implementation)
    {
        foreach ($this->concrete as $concrete) {
            \Illuminate\Foundation\ModelledApplication::$contextual[ltrim($concrete, '\\')][\Illuminate\Foundation\ModelledApplication::unalias(ltrim((string) $this->needs, '\\'))] = $implementation;
        }
    }
    public function giveTagged($tag)
    {
        $this->give(function ($container) use ($tag) {
            $tagged = $container->tagged($tag);

            return is_array($tagged) ? $tagged : iterator_to_array($tagged);
        });
    }
    public function giveConfig($key, $default = null) { $this->give(fn ($container) => config($key, $default)); }
}
class RewindableGenerator implements \Countable, \IteratorAggregate
{
    protected $generator;
    protected $count;
    public function __construct(callable $generator, $count)
    {
        $this->generator = $generator;
        $this->count = $count;
    }
    public function getIterator(): \Traversable { return ($this->generator)(); }
    public function count(): int { return is_callable($count = $this->count) ? $count() : $count; }
}
}

namespace Illuminate\Foundation {

/** The container, as `app()` gives it. */
class Application implements \Illuminate\Contracts\Foundation\Application, \ArrayAccess
{
    const IS_SHARED = true;
    private const array NAMES = ['session' => \Illuminate\Session\Store::class, 'session.store' => \Illuminate\Session\Store::class, 'url' => \Illuminate\Routing\UrlGenerator::class, 'redirect' => \Illuminate\Routing\Redirector::class, 'view' => \Illuminate\View\Factory::class, 'cookie' => \Illuminate\Cookie\CookieJar::class, 'encrypter' => \Illuminate\Encryption\Encrypter::class, 'cache' => \Illuminate\Cache\Repository::class, 'db' => \Illuminate\Database\DatabaseManager::class, 'events' => \Illuminate\Events\Dispatcher::class, 'config' => \Illuminate\Config\Repository::class, 'log' => \Illuminate\Log\Logger::class, 'auth' => \Illuminate\Auth\AuthManager::class, 'queue' => \Illuminate\Queue\QueueManager::class, 'request' => \Illuminate\Http\Request::class, 'redis' => \Illuminate\Redis\RedisManager::class];

    private function container(): \TlaPhp\Php\Container { return \TlaPhp\Php\Container::get(); }
    public function make($abstract, array $parameters = []) { return $this->container()->make(self::NAMES[$abstract] ?? $abstract, $parameters); }
    public function makeWith($abstract, array $parameters = []) { return $this->make($abstract, $parameters); }
    public function get(string $id) { return $this->make($id); }
    /** Bound is what was bound, or is a service of the framework: not every class that could be made. */
    public function bound($abstract)
    {
        $abstract = ltrim((string) $abstract, '\\');
        $name = self::NAMES[$abstract] ?? $abstract;

        return $this->container()->isGiven(ModelledApplication::unalias($name)) || ModelledApplication::isAlias($abstract) || isset(self::NAMES[$abstract])
            || (interface_exists($name) && \TlaPhp\is_stub($name) && \TlaPhp\constant($name, 'MODELLED_BY') !== null);
    }
    public function alias($abstract, $alias)
    {
        if ($alias === $abstract) {
            throw new \LogicException("[{$abstract}] is aliased to itself.");
        }
        ModelledApplication::$aliases[ltrim((string) $alias, '\\')] = ltrim((string) $abstract, '\\');
    }
    public function isAlias($name) { return ModelledApplication::isAlias($name); }
    public function getAlias($abstract) { return ModelledApplication::unalias(ltrim((string) $abstract, '\\')); }
    public function extend($abstract, \Closure $closure)
    {
        $abstract = ModelledApplication::unalias(self::NAMES[$abstract] ?? ltrim((string) $abstract, '\\'));
        $shared = $this->container()->sharedInstance($abstract);
        if (is_object($shared)) {
            $this->container()->instance($abstract, $closure($shared, $this));
        } else {
            ModelledApplication::$extenders[$abstract][] = $closure;
        }
    }
    public function when($concrete) { return new \Illuminate\Container\ContextualBindingBuilder((array) $concrete); }
    public function tag($abstracts, $tags)
    {
        $tags = is_array($tags) ? $tags : array_slice(func_get_args(), 1);
        foreach ($tags as $tag) {
            foreach ((array) $abstracts as $abstract) {
                ModelledApplication::$tags[$tag][] = $abstract;
            }
        }
    }
    public function tagged($tag)
    {
        if (!isset(ModelledApplication::$tags[$tag])) {
            return [];
        }
        $abstracts = ModelledApplication::$tags[$tag];

        return new \Illuminate\Container\RewindableGenerator(function () use ($abstracts) { foreach ($abstracts as $abstract) { yield $this->make($abstract); } }, count($abstracts));
    }
    public function resolved($abstract)
    {
        $abstract = ModelledApplication::unalias(self::NAMES[$abstract] ?? ltrim((string) $abstract, '\\'));

        return isset(ModelledApplication::$resolved[$abstract]) || is_object($this->container()->sharedInstance($abstract));
    }
    public function resolving($abstract, ?\Closure $callback = null) { ModelledApplication::listen_('resolving', $abstract, $callback); }
    public function afterResolving($abstract, ?\Closure $callback = null) { ModelledApplication::listen_('after', $abstract, $callback); }
    public function beforeResolving($abstract, ?\Closure $callback = null) { \TlaPhp\unsupported('beforeResolving() is not modelled'); }
    public function rebinding($abstract, \Closure $callback) { \TlaPhp\unsupported('rebinding() is not modelled'); }
    public function refresh($abstract, $target, $method) { \TlaPhp\unsupported('refresh() is not modelled'); }
    public function isShared($abstract) { $abstract = ModelledApplication::unalias(self::NAMES[$abstract] ?? ltrim((string) $abstract, '\\')); return $this->container()->isSharedBinding($abstract); }
    public function bindIf($abstract, $concrete = null, $shared = false) { if (!$this->bound($abstract)) { $this->bind($abstract, $concrete, $shared); } }
    public function singletonIf($abstract, $concrete = null) { if (!$this->bound($abstract)) { $this->singleton($abstract, $concrete); } }
    public function scopedIf($abstract, $concrete = null) { if (!$this->bound($abstract)) { $this->scoped($abstract, $concrete); } }
    public function forgetInstance($abstract) { $this->container()->forget(ModelledApplication::unalias(self::NAMES[$abstract] ?? ltrim((string) $abstract, '\\'))); }
    public function terminating($callback) { \TlaPhp\Php\Runtime::afterwards_($callback instanceof \Closure ? $callback : fn () => $this->call($callback)); return $this; }
    public function has(string $id): bool { return $this->bound($id); }
    private function giver($abstract, $concrete) { return $concrete === null ? $abstract : ($concrete instanceof \Closure ? fn ($container, $parameters) => $concrete($this, $parameters) : $concrete); }
    public function bind($abstract, $concrete = null, $shared = false) { $this->container()->bind($abstract, $this->giver($abstract, $concrete), $shared); }
    public function singleton($abstract, $concrete = null) { $this->bind($abstract, $concrete, true); }
    public function scoped($abstract, $concrete = null) { $this->bind($abstract, $concrete, true); }
    public function instance($abstract, $instance) { $this->container()->instance(self::NAMES[$abstract] ?? $abstract, $instance); return $instance; }
    public function call($callback, array $parameters = [])
    {
        if (is_string($callback)) {
            $callback = str_contains($callback, '@') ? explode('@', $callback) : [$callback, '__invoke'];
        }
        if (is_array($callback)) {
            [$object, $method] = $callback;
            $object = is_string($object) ? $this->make($object) : $object;
            return $object->{$method}(...$this->container()->arguments($object, $method, $parameters));
        }
        return $callback(...$this->container()->arguments($callback, null, $parameters));
    }
    public function environment(...$environments) { return $environments === [] ? 'production' : in_array('production', is_array($environments[0]) ? $environments[0] : $environments, true); }
    public function isProduction() { return true; }
    public function isLocal() { return false; }
    public function runningInConsole() { return false; }
    public function runningUnitTests() { return false; }
    public function getLocale() { return 'en'; }
    public function offsetExists($key): bool { return $this->bound($key); }
    public function offsetGet($key): mixed { return $this->make($key); }
    public function offsetSet($key, $value): void { $this->bind($key, $value); }
    public function offsetUnset($key): void { \TlaPhp\unsupported('unset() of a binding is not modelled'); }
}

/** What `tla php` does before a scenario of a Laravel application. */
class ModelledApplication
{
    /** What the container of Laravel keeps besides the bindings: aliases, extenders, tags, contextual bindings and callbacks. */
    public static array $aliases = [];
    public static array $extenders = [];
    public static array $tags = [];
    public static array $contextual = [];
    public static array $resolved = [];
    private static array $callbacks = ['resolving' => [], 'after' => []];

    public static function isAlias($name): bool { return isset(self::$aliases[ltrim((string) $name, '\\')]); }
    public static function unalias(string $name): string
    {
        for ($seen = 0; isset(self::$aliases[$name]) && $seen < 50; $seen++) {
            $name = self::$aliases[$name];
        }

        return $name;
    }
    public static function listen_(string $when, $abstract, ?\Closure $callback): void
    {
        if ($callback === null && $abstract instanceof \Closure) {
            self::$callbacks[$when]['*'][] = $abstract;
        } else {
            self::$callbacks[$when][self::unalias(ltrim((string) $abstract, '\\'))][] = $callback;
        }
    }
    /** What the extenders make of an object that was just built. */
    public static function extended(string $class, object $object): object
    {
        foreach (self::$extenders[$class] ?? [] as $extender) {
            $object = $extender($object, app());
        }

        return $object;
    }
    /** Marks it as resolved, and tells those that wait for it. */
    public static function resolved(string $class, object $object): void
    {
        // Only of what the application bound, aliased or extended: that is what it can ask about, and a note of every class would make states differ for nothing.
        if (\TlaPhp\Php\Container::get()->isGiven($class) || in_array($class, self::$aliases, true) || isset(self::$extenders[$class])) {
            self::$resolved[$class] = true;
        }
        if ($object instanceof \Illuminate\Foundation\Http\FormRequest) {
            $object->resolve_();
        }
        foreach (['resolving', 'after'] as $when) {
            foreach (self::$callbacks[$when] as $type => $callbacks) {
                if ($type === '*' || $type === $class || $object instanceof $type) {
                    foreach ($callbacks as $callback) {
                        $callback($object, app());
                    }
                }
            }
        }
    }
    /** What `when($class)->needs($what)->give(...)` says for a parameter of a constructor, as [value], or null. */
    public static function contextual(string $class, ?string $type, string $name): ?array
    {
        $bindings = self::$contextual[ltrim($class, '\\')] ?? null;
        if ($bindings === null) {
            return null;
        }
        $key = $type !== null ? self::unalias($type) : '$' . $name;
        if (!array_key_exists($key, $bindings)) {
            return null;
        }
        $concrete = $bindings[$key];
        if ($concrete instanceof \Closure) {
            return [$concrete(app())];
        }

        return [$type !== null && is_string($concrete) ? app()->make($concrete) : $concrete];
    }
    public static function start(\TlaPhp\Php\Container $container): void
    {
        $container->instance('Illuminate\\Contracts\\Foundation\\Application', new Application());
        $container->instance(Application::class, $container->make('Illuminate\\Contracts\\Foundation\\Application'));
        // Laravel 11 and later name the providers in a file; before that, all of app/Providers is the custom.
        $providers = [];
        foreach (\TlaPhp\returned('bootstrap/providers.php') ?? \TlaPhp\classes_in('app/Providers') as $provider) {
            if (class_exists($provider) && !\TlaPhp\is_stub($provider) && !str_ends_with($provider, '\\RouteServiceProvider') && !str_ends_with($provider, '\\BroadcastServiceProvider')) {
                $providers[$provider] = \TlaPhp\construct($provider, [app()]);
            }
        }
        foreach (['register', 'boot'] as $method) {
            foreach ($providers as $class => $provider) {
                if ($provider instanceof \Illuminate\Foundation\Support\Providers\AuthServiceProvider && $method === 'register') {
                    $provider->registerPolicies();
                }
                foreach (\TlaPhp\run_each($provider, $method, method_exists($provider, $method) ? $container->arguments($provider, $method, []) : []) as $problem) {
                    \TlaPhp\note("A statement of {$method}() in {$class} was left out: {$problem}");
                }
            }
        }
    }
    public static function migrate(): void
    {
        foreach (\TlaPhp\migrations('database/migrations') as $migration) {
            $problem = \TlaPhp\attempt(fn () => $migration->up(), true);
            if ($problem !== null) {
                \TlaPhp\note("WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: {$problem}");
            }
        }
    }
}
}

namespace Illuminate\Database\Migrations { abstract class Migration { protected $connection; public $withinTransaction = true; } }

namespace Illuminate\Database\Schema {

class ColumnDefinition
{
    public string $name;
    public array $definition;
    private Blueprint $table;
    public function __construct(Blueprint $table, string $name, array $definition) { [$this->table, $this->name, $this->definition] = [$table, $name, $definition + ['nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0]]; }
    public function nullable($value = true) { $this->definition['nullable'] = $value; return $this; }
    public function default($value) { $this->definition['default'] = $value instanceof \Illuminate\Database\Query\Expression ? \TlaPhp\unsupported('A default that is an expression is not modelled') : ($value instanceof \BackedEnum ? $value->value : $value); return $this; }
    public function unsigned() { $this->definition['unsigned'] = true; return $this; }
    public function useCurrent() { $this->definition['default'] = ['now']; return $this; }
    public function useCurrentOnUpdate() { return $this; }
    public function unique($name = null) { $this->table->unique($this->name); return $this; }
    public function primary($value = true) { $this->table->primary($this->name); return $this; }
    public function autoIncrement() { $this->table->key = $this->name; return $this; }
    public function index($name = null) { return $this; }
    public function fulltext($name = null) { return $this; }
    public function comment($comment) { return $this; }
    public function after($column) { return $this; }
    public function first() { return $this; }
    public function charset($charset) { return $this->collation($charset); }
    public function collation($collation) { unset($this->definition['isExact']); $this->definition += \TlaPhp\column_size('longtext', null, $collation); $this->hasCollation_ = true; return $this; }
    public bool $hasCollation_ = false;
    public function change() { return $this; }
    public function constrained($table = null, $column = null, $indexName = null)
    {
        $column ??= substr($this->name, strrpos($this->name, '_') + 1);
        $this->table->foreign[] = ['column' => $this->name, 'table' => $table ?? \Illuminate\Support\Str::plural(substr($this->name, 0, -strlen("_{$column}"))), 'on' => $column, 'delete' => 'restrict'];
        return $this;
    }
    private function onDelete_(string $action) { $last = count($this->table->foreign) - 1; $this->table->foreign[$last]['delete'] = $action; return $this; }
    public function references($column) { $this->table->foreign[] = ['column' => $this->name, 'table' => '', 'on' => $column, 'delete' => 'restrict']; return $this; }
    public function on($table) { $this->table->foreign[count($this->table->foreign) - 1]['table'] = $table; return $this; }
    public function onDelete($action) { return $this->onDelete_($action); }
    public function cascadeOnDelete() { return $this->onDelete_('cascade'); }
    public function nullOnDelete() { return $this->onDelete_('set null'); }
    public function restrictOnDelete() { return $this->onDelete_('restrict'); }
    public function noActionOnDelete() { return $this->onDelete_('restrict'); }
    public function onUpdate($action) { return $this; }
    public function cascadeOnUpdate() { return $this; }
}

class Blueprint
{
    /** @var list<ColumnDefinition> */
    public array $columns = [];
    public array $unique = [];
    public array $foreign = [];
    public ?string $key = null;
    public $collation = null;
    public $charset = null;
    public function collation($collation) { $this->collation = $collation; }
    public function charset($charset) { $this->charset = $charset; }

    private function add(string $name, string $type, array $more = []): ColumnDefinition { return $this->columns[] = new ColumnDefinition($this, $name, ['type' => $type] + $more); }
    /** With the size of its type in MySQL. */
    private function sized(string $name, string $type, string $sql, int|string|null $length = null, array $more = []): ColumnDefinition { return $this->add($name, $type, $more + \TlaPhp\column_size($sql, $length)); }

    public function id($column = 'id') { $this->key = $column; return $this->add($column, 'int', ['unsigned' => true]); }
    public function increments($column) { $this->key = $column; return $this->sized($column, 'int', 'int', null, ['unsigned' => true]); }
    public function bigIncrements($column) { return $this->id($column); }
    public function integer($column, $autoIncrement = false, $unsigned = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'int', null, ['unsigned' => $unsigned]); }
    public function bigInteger($column, $autoIncrement = false, $unsigned = false) { if ($autoIncrement) { $this->key = $column; } return $this->add($column, 'int', ['unsigned' => $unsigned]); }
    public function smallInteger($column, $autoIncrement = false, $unsigned = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'smallint', null, ['unsigned' => $unsigned]); }
    public function mediumInteger($column, $autoIncrement = false, $unsigned = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'mediumint', null, ['unsigned' => $unsigned]); }
    public function tinyInteger($column, $autoIncrement = false, $unsigned = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'tinyint', null, ['unsigned' => $unsigned]); }
    public function unsignedInteger($column, $autoIncrement = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'int', null, ['unsigned' => true]); }
    public function unsignedBigInteger($column) { return $this->add($column, 'int', ['unsigned' => true]); }
    public function unsignedSmallInteger($column, $autoIncrement = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'smallint', null, ['unsigned' => true]); }
    public function unsignedTinyInteger($column, $autoIncrement = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'tinyint', null, ['unsigned' => true]); }
    public function unsignedMediumInteger($column, $autoIncrement = false) { if ($autoIncrement) { $this->key = $column; } return $this->sized($column, 'int', 'mediumint', null, ['unsigned' => true]); }
    public function foreignId($column) { return $this->add($column, 'int', ['unsigned' => true]); }
    public function foreignIdFor($model, $column = null) { $model = is_string($model) ? new $model() : $model; return $this->add($column ?? $model->getForeignKey(), $model->getKeyType() === 'int' ? 'int' : 'string'); }
    public function foreignUuid($column) { return $this->sized($column, 'string', 'char', 36); }
    public function foreignUlid($column, $length = 26) { return $this->sized($column, 'string', 'char', $length); }
    public function boolean($column) { return $this->sized($column, 'int', 'tinyint'); }
    public function string($column, $length = null) { return $this->sized($column, 'string', 'varchar', $length); }
    public function char($column, $length = null) { return $this->sized($column, 'string', 'varchar', $length); }
    public function text($column) { return $this->sized($column, 'string', 'text'); }
    public function mediumText($column) { return $this->sized($column, 'string', 'mediumtext'); }
    public function longText($column) { return $this->add($column, 'string'); }
    public function tinyText($column) { return $this->sized($column, 'string', 'tinytext'); }
    public function uuid($column = 'uuid') { return $this->sized($column, 'string', 'char', 36); }
    public function ulid($column = 'ulid', $length = 26) { return $this->sized($column, 'string', 'char', $length); }
    public function json($column) { return $this->sized($column, 'string', 'json'); }
    public function jsonb($column) { return $this->sized($column, 'string', 'json'); }
    public function enum($column, array $allowed) { return $this->add($column, 'string', ['allowed' => array_map(fn ($one) => (string) ($one instanceof \BackedEnum ? $one->value : $one), array_values($allowed))]); }
    public function ipAddress($column = 'ip_address') { return $this->sized($column, 'string', 'varchar', 45); }
    public function decimal($column, $total = 8, $places = 2) { return $this->sized($column, 'decimal', 'decimal', $total, ['scale' => $places]); }
    public function unsignedDecimal($column, $total = 8, $places = 2) { return $this->add($column, 'decimal', ['scale' => $places, 'unsigned' => true]); }
    public function float($column, $precision = 53) { return $this->add($column, 'float'); }
    public function double($column) { return $this->add($column, 'float'); }
    public function date($column) { return $this->add($column, 'date'); }
    public function dateTime($column, $precision = null) { return $this->add($column, 'datetime'); }
    public function dateTimeTz($column, $precision = null) { return $this->add($column, 'datetime'); }
    public function timestamp($column, $precision = null) { return $this->add($column, 'datetime'); }
    public function timestampTz($column, $precision = null) { return $this->add($column, 'datetime'); }
    public function time($column) { return $this->add($column, 'string'); }
    public function year($column) { return $this->add($column, 'int'); }
    public function timestamps($precision = null) { $this->timestamp('created_at')->nullable(); $this->timestamp('updated_at')->nullable(); }
    public function timestampsTz($precision = null) { $this->timestamps(); }
    public function softDeletes($column = 'deleted_at') { return $this->timestamp($column)->nullable(); }
    public function rememberToken() { return $this->string('remember_token')->nullable(); }
    public function morphs($name) { $this->string("{$name}_type"); $this->unsignedBigInteger("{$name}_id"); }
    public function nullableMorphs($name) { $this->string("{$name}_type")->nullable(); $this->unsignedBigInteger("{$name}_id")->nullable(); }
    public function uuidMorphs($name) { $this->string("{$name}_type"); $this->uuid("{$name}_id"); }

    public function unique($columns, $name = null) { $this->unique[] = (array) $columns; return new ColumnDefinition($this, '', []); }
    public function primary($columns, $name = null)
    {
        if (is_array($columns) && count($columns) > 1) {
            $this->unique[] = $columns;
        } else {
            $this->key = is_array($columns) ? $columns[0] : $columns;
        }
    }
    public function index($columns, $name = null) { return new ColumnDefinition($this, '', []); }
    public function fullText($columns, $name = null) { return new ColumnDefinition($this, '', []); }
    public function foreign($columns, $name = null) { return new ColumnDefinition($this, is_array($columns) ? $columns[0] : $columns, []); }
    public function engine($engine) {}
    public function comment($comment) {}
    public function dropColumn($columns) { \TlaPhp\note('Columns that a migration drops are still in the model.'); }
    public function dropIndex($index) {}
    public function dropForeign($index) { \TlaPhp\note('Foreign keys that a migration drops are still in the model.'); }
    public function dropUnique($index) { \TlaPhp\unsupported('dropUnique() is not modelled'); }
}

class Builder
{
    private static array $tables = [];
    private function declare(string $table, \Closure $callback): void
    {
        $blueprint = new Blueprint();
        $callback($blueprint);
        $columns = [];
        $collation = $blueprint->collation ?? $blueprint->charset ?? config('database.connections.' . config('database.default', 'mysql') . '.collation', '');
        foreach ($blueprint->columns as $column) {
            $columns[$column->name] = $column->definition + ($column->hasCollation_ || $column->definition['type'] !== 'string' ? [] : \TlaPhp\column_size('longtext', null, $collation));
        }
        self::$tables[$table] = $blueprint->key ?? self::$tables[$table] ?? null;
        \TlaPhp\op('declare', $table, $columns, self::$tables[$table], $blueprint->unique, $blueprint->foreign);
    }
    public function create($table, \Closure $callback) { $this->declare($table, $callback); }
    public function table($table, \Closure $callback) { $this->declare($table, $callback); }
    public function connection($name) { return $this; }
    public function hasTable($table) { return array_key_exists($table, self::$tables) || \TlaPhp\op('columns', $table) !== null; }
    public function hasColumn($table, $column) { return in_array($column, \TlaPhp\op('columns', $table)['names'] ?? [], true); }
    public function hasColumns($table, array $columns) { return array_diff($columns, \TlaPhp\op('columns', $table)['names'] ?? []) === []; }
    public function dropIfExists($table) {}
    public function drop($table) {}
    public function enableForeignKeyConstraints() {}
    public function disableForeignKeyConstraints() {}
    public function defaultStringLength($length) {}
}
}

namespace Illuminate\Routing {
abstract class Controller { public function middleware($middleware, array $options = []) { return $this; } public function callAction($method, $parameters) { return $this->{$method}(...array_values($parameters)); } }
class ResponseFactory implements \Illuminate\Contracts\Routing\ResponseFactory
{
    public function make($content = '', $status = 200, array $headers = []) { return new \Illuminate\Http\Response($content, $status, $headers); }
    public function json($data = [], $status = 200, array $headers = [], $options = 0) { return new \Illuminate\Http\JsonResponse($data, $status, $headers); }
    public function noContent($status = 204, array $headers = []) { return new \Illuminate\Http\Response('', $status, $headers); }
    public function view($view, $data = [], $status = 200, array $headers = []) { return $this->make(view($view, $data), $status, $headers); }
    public function redirectTo($path, $status = 302, $headers = [], $secure = null) { return redirect()->to($path, $status, $headers); }
    public function redirectToRoute($route, $parameters = [], $status = 302, $headers = []) { return redirect()->route($route, $parameters, $status, $headers); }
}
}
namespace Illuminate\Foundation\Validation { trait ValidatesRequests { public function validate($request, array $rules, array $messages = [], array $attributes = []) { return $request->validate($rules, $messages, $attributes); } } }
namespace Illuminate\Foundation\Auth\Access { trait AuthorizesRequests { public function authorize($ability, $arguments = []) { return app(\Illuminate\Auth\Access\Gate::class)->authorize($ability, $arguments); } } }

namespace Illuminate\Console\Attributes {
class Signature { public function __construct(public string $signature, public ?array $aliases = null) {} }
class Description { public function __construct(public string $description) {} }
class Help { public function __construct(public string $help) {} }
class Aliases { public function __construct(public array $aliases) {} }
class Usage { public function __construct(public string $usage) {} }
class Hidden {}
}
namespace Illuminate\Contracts\Console {
interface Isolatable {}
interface PromptsForMissingInput {}
interface Kernel { const MODELLED_BY = \Illuminate\Foundation\Console\Kernel::class; }
}
namespace Illuminate\Console {
class ManuallyFailedException extends \RuntimeException {}
trait ConfirmableTrait { public function confirmToProceed($warning = 'Application In Production', $callback = null) { return true; } }
trait Prohibitable { protected static $prohibitedFromRunning = false; public static function prohibit($prohibit = true) { static::$prohibitedFromRunning = $prohibit; } protected function isProhibited($quiet = false) { return static::$prohibitedFromRunning; } }
/** What a command prints goes to whom called it. A question gets its default answer, as with `--no-interaction`. */
class OutputStyle extends \Symfony\Component\Console\Style\SymfonyStyle
{
    public function __construct($input, private $output) {}
    public function write(string|iterable $messages, bool $newline = false, int $options = 0): void { foreach (is_iterable($messages) ? $messages : [$messages] as $one) { $this->output->write(preg_replace('~</?[a-z][a-z0-9,_=;-]*>|</>~i', '', (string) $one), $newline); } }
    public function writeln(string|iterable $messages, int $options = 0): void { $this->write($messages, true); }
    public function newLine(int $count = 1): void { $this->output->write(str_repeat("\n", $count)); }
}
/** `$this->components`: a task is done, a question gets its default, and nothing is printed. */
class ModelledComponents
{
    public function task($description, $task = null) { if ($task !== null) { $task(); } }
    public function confirm($question, $default = false) { return $default; }
    public function ask($question, $default = null) { return $default; }
    public function choice($question, $choices, $default = null) { return $default; }
    public function __call($method, $arguments) {}
}
class Command extends \Symfony\Component\Console\Command\Command
{
    protected $laravel;
    protected $signature;
    protected $name;
    protected $description = '';
    protected $help = '';
    protected $hidden = false;
    protected $isolated = false;
    protected $isolatedExitCode = self::SUCCESS;
    protected $aliases;
    protected $input;
    protected $output;
    protected $components;
    public function __construct()
    {
        foreach (\TlaPhp\attributes(static::class) as [$attribute, $arguments]) {
            if ($attribute === Attributes\Signature::class) {
                [$this->signature, $this->aliases] = [$arguments['signature'] ?? $arguments[0], $arguments['aliases'] ?? $arguments[1] ?? $this->aliases];
            } elseif ($attribute === Attributes\Aliases::class) {
                $this->aliases = $arguments['aliases'] ?? $arguments[0];
            }
        }
        if (isset($this->signature)) {
            if (preg_match('/[^\s]+/', $this->signature, $match) !== 1) {
                throw new \InvalidArgumentException('Unable to determine command name from signature.');
            }
            parent::__construct($this->name = $match[0]);
            preg_match_all('/\{\s*(.*?)\s*\}/', $this->signature, $matches);
            foreach ($matches[1] as $token) {
                $token = preg_split('/\s+:\s+/', trim($token), 2)[0];
                str_starts_with($token, '--') ? $this->getDefinition()->addOption(self::option_(ltrim($token, '-'))) : $this->getDefinition()->addArgument(self::argument_($token));
            }
        } else {
            parent::__construct($this->name);
            foreach ($this->getArguments() as $one) {
                $one instanceof \Symfony\Component\Console\Input\InputArgument ? $this->getDefinition()->addArgument($one) : $this->addArgument(...$one);
            }
            foreach ($this->getOptions() as $one) {
                $one instanceof \Symfony\Component\Console\Input\InputOption ? $this->getDefinition()->addOption($one) : $this->addOption(...$one);
            }
        }
        if ($this instanceof \Illuminate\Contracts\Console\Isolatable) {
            $this->getDefinition()->addOption(new \Symfony\Component\Console\Input\InputOption('isolated', null, 4, '', $this->isolated));
        }
    }
    protected function getArguments() { return []; }
    protected function getOptions() { return []; }
    private static function argument_(string $token)
    {
        return match (true) {
            str_ends_with($token, '?*') => new \Symfony\Component\Console\Input\InputArgument(trim($token, '?*'), 4),
            str_ends_with($token, '*') => new \Symfony\Component\Console\Input\InputArgument(trim($token, '*'), 5),
            str_ends_with($token, '?') => new \Symfony\Component\Console\Input\InputArgument(trim($token, '?'), 2),
            preg_match('/(.+)\=\*(.+)/', $token, $match) === 1 => new \Symfony\Component\Console\Input\InputArgument($match[1], 4, '', preg_split('/,\s?/', $match[2])),
            preg_match('/(.+)\=(.+)/', $token, $match) === 1 => new \Symfony\Component\Console\Input\InputArgument($match[1], 2, '', $match[2]),
            default => new \Symfony\Component\Console\Input\InputArgument($token, 1),
        };
    }
    private static function option_(string $token)
    {
        $parts = preg_split('/\s*\|\s*/', $token, 2);
        [$shortcut, $token] = isset($parts[1]) ? $parts : [null, $token];
        return match (true) {
            str_ends_with($token, '=') => new \Symfony\Component\Console\Input\InputOption(trim($token, '='), $shortcut, 4),
            str_ends_with($token, '=*') => new \Symfony\Component\Console\Input\InputOption(trim($token, '=*'), $shortcut, 12),
            preg_match('/(.+)\=\*(.+)/', $token, $match) === 1 => new \Symfony\Component\Console\Input\InputOption($match[1], $shortcut, 12, '', preg_split('/,\s?/', $match[2])),
            preg_match('/(.+)\=(.+)/', $token, $match) === 1 => new \Symfony\Component\Console\Input\InputOption($match[1], $shortcut, 4, '', $match[2]),
            default => new \Symfony\Component\Console\Input\InputOption($token, $shortcut, 1),
        };
    }
    public function run(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
    {
        $this->laravel ??= app();
        [$this->input, $this->output, $this->components] = [$input, $output instanceof OutputStyle ? $output : new OutputStyle($input, $output), new ModelledComponents()];
        $input->bind($this->getDefinition());
        $input->validate();
        return $this->execute($input, $this->output);
    }
    protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
    {
        $lock = $this instanceof \Illuminate\Contracts\Console\Isolatable && $this->option('isolated') !== false ? \Illuminate\Support\Facades\Cache::lock($this->lockName_(), $this->lockSeconds_()) : null;
        if ($lock !== null && !$lock->get()) {
            $this->comment(sprintf('The [%s] command is already running.', $this->getName()));
            return (int) (is_numeric($this->option('isolated')) ? $this->option('isolated') : $this->isolatedExitCode);
        }
        try {
            return (int) app()->call([$this, method_exists($this, 'handle') ? 'handle' : '__invoke']);
        } catch (ManuallyFailedException $e) {
            $this->line("\n   ERROR  " . $e->getMessage() . (preg_match('/[.?!:]$/', $e->getMessage()) === 1 ? '' : '.') . "  \n");
            return self::FAILURE;
        } finally {
            $lock?->forceRelease();
        }
    }
    private function lockName_(): string { return 'framework/command-' . $this->getName() . (method_exists($this, 'isolatableId') ? '-' . $this->isolatableId() : ''); }
    private function lockSeconds_(): int
    {
        if (!method_exists($this, 'isolationLockExpiresAt')) {
            return 3600;
        }
        $end = $this->isolationLockExpiresAt();
        return is_int($end) ? $end : (int) ($end instanceof \DateInterval ? \Illuminate\Support\Carbon::now()->diffInSeconds(\Illuminate\Support\Carbon::now()->add($end)) : \Illuminate\Support\Carbon::now()->diffInSeconds($end));
    }
    public function setLaravel($laravel) { $this->laravel = $laravel; }
    public function getLaravel() { return $this->laravel; }
    public function call($command, array $arguments = []) { return app(\Illuminate\Foundation\Console\Kernel::class)->call($command, $arguments, $this->output); }
    public function callSilent($command, array $arguments = []) { return app(\Illuminate\Foundation\Console\Kernel::class)->call($command, $arguments, new \Symfony\Component\Console\Output\NullOutput()); }
    public function callSilently($command, array $arguments = []) { return $this->callSilent($command, $arguments); }
    public function fail($exception = null) { $exception ??= 'Command failed manually.'; throw is_string($exception) ? new ManuallyFailedException($exception) : $exception; }
    public function argument($key = null) { return $key === null ? ['command' => $this->getName()] + $this->input->getArguments() : ($key === 'command' ? $this->getName() : $this->input->getArgument($key)); }
    public function arguments() { return $this->argument(); }
    public function hasArgument($name) { return $this->input->hasArgument($name); }
    public function option($key = null) { return $key === null ? $this->input->getOptions() : $this->input->getOption($key); }
    public function options() { return $this->option(); }
    public function hasOption($name) { return $this->input->hasOption($name); }
    public function line($string, $style = null, $verbosity = null) { $this->output->writeln($string); }
    public function info($string, $verbosity = null) { $this->line($string); }
    public function comment($string, $verbosity = null) { $this->line($string); }
    public function question($string, $verbosity = null) { $this->line($string); }
    public function error($string, $verbosity = null) { $this->line($string); }
    public function warn($string, $verbosity = null) { $this->line($string); }
    public function alert($string, $verbosity = null) { $stars = str_repeat('*', mb_strwidth(strip_tags($string)) + 12); foreach ([$stars, "*     {$string}     *", $stars, ''] as $line) { $this->line($line); } }
    public function newLine($count = 1) { $this->output->newLine($count); return $this; }
    public function table($headers, $rows, $tableStyle = 'default', array $columnStyles = []) {}
    public function confirm($question, $default = false) { return $default; }
    public function ask($question, $default = null) { return $default; }
    public function anticipate($question, $choices, $default = null) { return $default; }
    public function askWithCompletion($question, $choices, $default = null) { return $default; }
    public function secret($question, $fallback = true) { return null; }
    public function choice($question, array $choices, $default = null, $attempts = null, $multiple = false) { return is_int($default) ? $choices[$default] : $default; }
    public function withProgressBar($totalSteps, \Closure $callback)
    {
        $bar = $this->output->createProgressBar(is_iterable($totalSteps) ? count($totalSteps) : $totalSteps);
        if (!is_iterable($totalSteps)) {
            $callback($bar);
            return null;
        }
        foreach ($totalSteps as $key => $value) {
            $callback($value, $bar, $key);
            $bar->advance();
        }
        return $totalSteps;
    }
    public function getOutput() { return $this->output; }
    public function outputComponents() { return $this->components; }
    public function trap($signals, $callback) {}
}
}
namespace Illuminate\Foundation\Console {
class QueuedCommand implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable, \Illuminate\Foundation\Bus\Dispatchable;
    public function __construct(protected $data) {}
    public function handle(Kernel $kernel) { $kernel->call(...array_values($this->data)); }
    public function displayName() { return (string) $this->data[0]; }
}
/** The commands in app/Console/Commands, by class or by name. */
class Kernel implements \Illuminate\Contracts\Console\Kernel
{
    const IS_SHARED = true;
    private $last = null;
    public function call($command, array $parameters = [], $outputBuffer = null)
    {
        $words = [];
        if (is_string($command) && !class_exists($command)) {
            preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $command, $matches);
            $words = array_map(fn ($word) => str_replace(['"', "'"], '', $word), $matches[0]);
            $command = array_shift($words) ?? '';
        }
        if ($command === 'cache:clear') {
            \Illuminate\Support\Facades\Cache::flush();
            return 0;
        }
        $found = is_object($command) ? $command : $this->find_($command);
        $this->last = $outputBuffer ?? new \Symfony\Component\Console\Output\BufferedOutput();
        return $found->run(new \Symfony\Component\Console\Input\ArrayInput($words === [] ? $this->withNames($found, $parameters) : $this->read($found, $words)), $this->last);
    }
    private function find_(string $command)
    {
        if (class_exists($command)) {
            return app($command);
        }
        foreach (\TlaPhp\classes_in('app/Console/Commands') as $class) {
            if (is_subclass_of($class, \Illuminate\Console\Command::class) && in_array($command, $this->namesOf($class), true)) {
                return app($class);
            }
        }
        \TlaPhp\unsupported("The command {$command} is not in app/Console/Commands. Those of routes/console.php, of Laravel and of packages are not modelled: call the class of one with Artisan::call(TheCommand::class)");
    }
    /** The name and the aliases, without making the command: its services may not be there. */
    private function namesOf(string $class): array
    {
        $blank = \TlaPhp\construct($class, null);
        [$signature, $aliases] = [\TlaPhp\read_property($blank, 'signature'), \TlaPhp\read_property($blank, 'aliases')];
        foreach (\TlaPhp\attributes($class) as [$attribute, $arguments]) {
            if ($attribute === \Illuminate\Console\Attributes\Signature::class) {
                [$signature, $aliases] = [$arguments['signature'] ?? $arguments[0], $arguments['aliases'] ?? $arguments[1] ?? $aliases];
            } elseif ($attribute === \Illuminate\Console\Attributes\Aliases::class) {
                $aliases = $arguments['aliases'] ?? $arguments[0];
            }
        }
        return [$signature === null ? \TlaPhp\read_property($blank, 'name') : explode(' ', trim(preg_replace('/\s+/', ' ', $signature)))[0], ...(array) $aliases];
    }
    /** Parameters without a name are the arguments in their order. */
    private function withNames($command, array $parameters): array
    {
        $given = [];
        $names = array_keys($command->getDefinition()->getArguments());
        foreach ($parameters as $key => $value) {
            if (!is_int($key)) {
                $given[$key] = $value;
            } elseif (is_string($value) && str_starts_with($value, '-')) {
                $given[$value] = null;
            } else {
                $given[$names[$key] ?? $key] = $value;
            }
        }
        return $given;
    }
    private function read($command, array $words): array
    {
        $given = [];
        $arguments = array_values($command->getDefinition()->getArguments());
        $options = $command->getDefinition()->getOptions();
        while (($word = array_shift($words)) !== null) {
            if (str_starts_with($word, '--')) {
                [$name, $value] = [...explode('=', substr($word, 2), 2), null];
                $option = $options[$name] ?? null;
                if ($value === null && $option?->acceptValue() && isset($words[0]) && !str_starts_with($words[0], '-')) {
                    $value = array_shift($words);
                }
                $option?->isArray() ? $given["--{$name}"][] = $value : $given["--{$name}"] = $value;
            } elseif (str_starts_with($word, '-')) {
                \TlaPhp\unsupported("The shortcut {$word} in the text of a command is not modelled: give an array");
            } elseif ($arguments === []) {
                throw new \Symfony\Component\Console\Exception\RuntimeException("Too many arguments, got \"{$word}\".");
            } elseif ($arguments[0]->isArray()) {
                $given[$arguments[0]->getName()][] = $word;
            } else {
                $given[array_shift($arguments)->getName()] = $word;
            }
        }
        return $given;
    }
    public function queue($command, array $parameters = []) { return QueuedCommand::dispatch([$command, $parameters]); }
    public function output() { return $this->last instanceof \Symfony\Component\Console\Output\BufferedOutput ? $this->last->fetch() : ''; }
    public function all() { \TlaPhp\unsupported('Artisan::all() is not modelled'); }
}
}

namespace Illuminate\Http\Testing {
class FileFactory
{
    public function create($name, $kilobytes = 0, $mimeType = null)
    {
        if (is_string($kilobytes)) {
            \TlaPhp\unsupported('UploadedFile::fake()->create() with a content is not modelled');
        }
        return (new \Illuminate\Http\UploadedFile("/tmp/{$name}", $name, $mimeType ?? self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream', null, true))->size($kilobytes);
    }
    public function image($name, $width = 10, $height = 10) { return $this->create($name, 1); }
    private const TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'csv' => 'text/csv', 'txt' => 'text/plain', 'zip' => 'application/zip', 'mp4' => 'video/mp4', 'doc' => 'application/msword', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
}
}

namespace Illuminate\Cookie {
class ModelledCookie
{
    public function __construct(private string $name, private $value, private $minutes) {}
    public function getName() { return $this->name; }
    public function getValue() { return $this->value; }
    public function getMaxAge() { return $this->minutes * 60; }
}
class CookieJar
{
    const IS_SHARED = true;
    private array $queued = [];
    public function make($name, $value, $minutes = 0, $path = null, $domain = null, $secure = null, $httpOnly = true, $raw = false, $sameSite = null) { return new ModelledCookie($name, $value, $minutes); }
    public function forever($name, $value) { return $this->make($name, $value, 576000); }
    public function forget($name, $path = null, $domain = null) { return $this->make($name, null, -2628000); }
    public function queue(...$parameters) { $cookie = $parameters[0] instanceof ModelledCookie ? $parameters[0] : $this->make(...$parameters); $this->queued[$cookie->getName()] = $cookie; }
    public function hasQueued($key) { return isset($this->queued[$key]); }
    public function queued($key, $default = null) { return $this->queued[$key] ?? $default; }
    public function unqueue($name) { unset($this->queued[$name]); }
}
}

namespace Illuminate\Encryption {
/** What is encrypted can be read again, and nothing else is true of it: the text is not that of Laravel, which differs each time. */
class Encrypter
{
    const IS_SHARED = true;
    public function encrypt($value, $serialize = true) { return 'encrypted:' . base64_encode($serialize ? json_encode(\TlaPhp\freeze($value)) : (string) $value) . ($serialize ? ':s' : ''); }
    public function encryptString($value) { return $this->encrypt($value, false); }
    public function decrypt($payload, $unserialize = true)
    {
        if (!is_string($payload) || !str_starts_with($payload, 'encrypted:') || str_ends_with($payload, ':s') !== $unserialize) {
            throw new \Illuminate\Contracts\Encryption\DecryptException('The payload is invalid.');
        }
        $value = base64_decode(explode(':', $payload)[1]);
        return $unserialize ? \TlaPhp\thaw(json_decode($value, true)) : $value;
    }
    public function decryptString($payload) { return $this->decrypt($payload, false); }
}
}
namespace Illuminate\Contracts\Encryption { class DecryptException extends \RuntimeException {} class EncryptException extends \RuntimeException {} interface Encrypter { const MODELLED_BY = \Illuminate\Encryption\Encrypter::class; } }

namespace Illuminate\Contracts\Session { interface Session { const MODELLED_BY = \Illuminate\Session\Store::class; } }
namespace Illuminate\Session {
/** The session of the request, which begins empty in every process. */
class Store implements \Illuminate\Contracts\Session\Session
{
    const IS_SHARED = true;
    private array $attributes = [];
    private ?string $id = null;
    public function __construct() { \TlaPhp\note('Each process begins with an empty session, and no other process sees what it puts there'); }
    public function all() { return $this->attributes; }
    public function only(array $keys) { return \Illuminate\Support\Arr::only($this->attributes, $keys); }
    public function except(array $keys) { return \Illuminate\Support\Arr::except($this->attributes, $keys); }
    public function exists($key) { return \Illuminate\Support\Arr::has($this->attributes, is_array($key) ? $key : func_get_args()); }
    public function missing($key) { return !$this->exists($key); }
    public function has($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if ($this->get($one) === null) { return false; } } return true; }
    public function hasAny($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if ($this->get($one) !== null) { return true; } } return false; }
    public function get($key, $default = null) { return \Illuminate\Support\Arr::get($this->attributes, self::name($key), $default); }
    public function pull($key, $default = null) { $value = $this->get($key, $default); $this->forget($key); return $value; }
    public function remove($key) { return $this->pull($key); }
    public function put($key, $value = null) { foreach (is_array($key) ? $key : [self::name($key) => $value] as $name => $one) { \Illuminate\Support\Arr::set($this->attributes, $name, $one); } }
    public function replace(array $attributes) { $this->put($attributes); }
    public function remember($key, \Closure $callback) { if (($value = $this->get($key)) !== null) { return $value; } $value = $callback(); $this->put($key, $value); return $value; }
    public function push($key, $value) { $this->put($key, [...$this->get($key, []), $value]); }
    public function increment($key, $amount = 1) { $value = $this->get($key, 0) + $amount; $this->put($key, $value); return $value; }
    public function decrement($key, $amount = 1) { return $this->increment($key, $amount * -1); }
    public function forget($keys) { foreach (is_array($keys) ? $keys : [$keys] as $key) { \Illuminate\Support\Arr::forget($this->attributes, self::name($key)); } }
    public function flush() { $this->attributes = []; }
    public function flash($key, $value = true) { $key = self::name($key); $this->put($key, $value); $this->push('_flash.new', $key); $this->put('_flash.old', array_diff($this->get('_flash.old', []), [$key])); }
    public function now($key, $value) { $key = self::name($key); $this->put($key, $value); $this->push('_flash.old', $key); }
    public function keep($keys = null) { $keys = is_array($keys) ? $keys : func_get_args(); $this->put('_flash.new', array_unique([...$this->get('_flash.new', []), ...$keys])); $this->put('_flash.old', array_diff($this->get('_flash.old', []), $keys)); }
    public function reflash() { $this->keep($this->get('_flash.old', [])); $this->put('_flash.old', []); }
    public function flashInput(array $value) { $this->flash('_old_input', $value); }
    public function getOldInput($key = null, $default = null) { return \Illuminate\Support\Arr::get($this->get('_old_input', []), $key, $default); }
    public function hasOldInput($key = null) { $old = $this->getOldInput($key); return $key === null ? count($old) > 0 : $old !== null; }
    public function invalidate() { $this->flush(); return $this->migrate(true); }
    public function regenerate($destroy = false) { $this->migrate($destroy); $this->regenerateToken(); return true; }
    public function migrate($destroy = false) { $this->id = \Illuminate\Support\Str::random(40); return true; }
    public function getId() { return $this->id ??= \Illuminate\Support\Str::random(40); }
    public function id() { return $this->getId(); }
    public function setId($id) { $this->id = $id; }
    public function isStarted() { return true; }
    public function start() { return true; }
    public function save() {}
    public function token() { if ($this->get('_token') === null) { $this->regenerateToken(); } return $this->get('_token'); }
    public function regenerateToken() { $this->put('_token', \Illuminate\Support\Str::random(40)); }
    public function previousUrl() { return $this->get('_previous.url'); }
    public function setPreviousUrl($url) { $this->put('_previous.url', $url); }
    public function passwordConfirmed() { $this->put('auth.password_confirmed_at', time()); }
    public function driver($driver = null) { return $this; }
    private static function name($key) { return $key instanceof \BackedEnum ? $key->value : $key; }
}
}
namespace Illuminate\Contracts\Routing {
interface UrlGenerator { const MODELLED_BY = \Illuminate\Routing\UrlGenerator::class; }
interface ResponseFactory { const MODELLED_BY = \Illuminate\Routing\ResponseFactory::class; }
}
namespace Illuminate\Routing {
/** No routes are read, so the address of a route is made of its name and its parameters. */
class UrlGenerator implements \Illuminate\Contracts\Routing\UrlGenerator
{
    const IS_SHARED = true;
    private function root(): string { return rtrim((string) config('app.url', 'http://localhost'), '/'); }
    private static function show($value): string { return (string) match (true) { $value instanceof \Illuminate\Database\Eloquent\Model => $value->getRouteKey(), $value instanceof \BackedEnum => $value->value, is_bool($value) => (int) $value, default => $value }; }
    public function to($path, $extra = [], $secure = null)
    {
        if (preg_match('~^(#|//|https?://|(mailto|tel|sms):)~', $path) === 1) {
            return $path;
        }
        $tail = implode('/', array_map(fn ($one) => rawurlencode(self::show($one)), (array) $extra));
        return rtrim($this->root() . '/' . trim($path . '/' . $tail, '/'), '/');
    }
    public function secure($path, $parameters = []) { return $this->to($path, $parameters, true); }
    public function asset($path, $secure = null) { return $this->to($path); }
    public function route($name, $parameters = [], $absolute = true)
    {
        $name = $name instanceof \BackedEnum ? $name->value : $name;
        \TlaPhp\note('No routes are read: route() makes an address of the name and the parameters');
        $path = str_replace('.', '/', $name);
        $query = [];
        foreach (is_array($parameters) ? $parameters : [$parameters] as $key => $value) {
            if ($value instanceof \Illuminate\Database\Eloquent\Model || is_int($key)) {
                $path .= '/' . rawurlencode(self::show($value));
            } elseif ($value !== null) {
                $query[$key] = is_array($value) ? $value : self::show($value);
            }
        }
        return ($absolute ? $this->root() : '') . "/{$path}" . ($query === [] ? '' : '?' . http_build_query($query));
    }
    public function signedRoute($name, $parameters = [], $expiration = null, $absolute = true) { return $this->route($name, [...(array) $parameters, 'signature' => 'signed'], $absolute); }
    public function temporarySignedRoute($name, $expiration, $parameters = [], $absolute = true) { return $this->signedRoute($name, $parameters, $expiration, $absolute); }
    public function action($action, $parameters = [], $absolute = true) { return $this->route(\Illuminate\Support\Str::kebab(class_basename(is_array($action) ? $action[0] : explode('@', $action)[0])) . (is_array($action) ? ".{$action[1]}" : ''), $parameters, $absolute); }
    public function current() { return \TlaPhp\Php\Container::get()->isGiven(\Illuminate\Http\Request::class) ? request()->url() : $this->root(); }
    public function full() { return \TlaPhp\Php\Container::get()->isGiven(\Illuminate\Http\Request::class) ? request()->fullUrl() : $this->root(); }
    public function previous($fallback = false) { return session()->previousUrl() ?? ($fallback ? $this->to($fallback) : $this->root()); }
}
class Redirector
{
    const IS_SHARED = true;
    private function url(): UrlGenerator { return app(UrlGenerator::class); }
    public function to($path, $status = 302, $headers = [], $secure = null) { return $this->away($this->url()->to((string) $path), $status, $headers); }
    public function away($path, $status = 302, $headers = []) { return new \Illuminate\Http\RedirectResponse((string) $path, $status, $headers); }
    public function secure($path, $status = 302, $headers = []) { return $this->to($path, $status, $headers); }
    public function back($status = 302, $headers = [], $fallback = false) { return $this->away($this->url()->previous($fallback), $status, $headers); }
    public function refresh($status = 302, $headers = []) { return $this->away($this->url()->current(), $status, $headers); }
    public function route($route, $parameters = [], $status = 302, $headers = []) { return $this->away($this->url()->route($route, $parameters), $status, $headers); }
    public function signedRoute($route, $parameters = [], $expiration = null, $status = 302, $headers = []) { return $this->away($this->url()->signedRoute($route, $parameters), $status, $headers); }
    public function action($action, $parameters = [], $status = 302, $headers = []) { return $this->away($this->url()->action($action, $parameters), $status, $headers); }
    public function guest($path, $status = 302, $headers = [], $secure = null) { $isPage = \TlaPhp\Php\Container::get()->isGiven(\Illuminate\Http\Request::class) && request()->isMethod('GET') && !request()->expectsJson(); $this->setIntendedUrl($isPage ? $this->url()->full() : $this->url()->previous()); return $this->to($path, $status, $headers); }
    public function intended($default = '/', $status = 302, $headers = [], $secure = null) { return $this->to(session()->pull('url.intended', $default), $status, $headers); }
    public function getIntendedUrl() { return session()->get('url.intended'); }
    public function setIntendedUrl($url) { session()->put('url.intended', $url); return $this; }
}
}
namespace Illuminate\Contracts\View { interface View extends \Illuminate\Contracts\Support\Renderable { const MODELLED_BY = \Illuminate\View\View::class; } interface Factory { const MODELLED_BY = \Illuminate\View\Factory::class; } }
namespace Illuminate\View {
/** A view is its name and its data. No template runs. */
class View implements \Illuminate\Contracts\View\View, \ArrayAccess
{
    public function __construct(private string $name = '', private array $data = []) {}
    public function name() { return $this->name; }
    public function getName() { return $this->name; }
    public function getData() { return $this->data; }
    public function with($key, $value = null) { $this->data = [...$this->data, ...(is_array($key) ? $key : [$key => $value])]; return $this; }
    public function withErrors($provider, $bag = 'default') { return $this->with('errors', (new \Illuminate\Support\ViewErrorBag())->put($bag, $provider instanceof \Illuminate\Contracts\Support\MessageProvider ? $provider->getMessageBag() : new \Illuminate\Support\MessageBag((array) $provider))); }
    public function render(?callable $callback = null) { \TlaPhp\note('Views are not rendered: the queries of a template do not run'); return "view {$this->name}"; }
    public function __toString(): string { return $this->render(); }
    public function __get($key) { return $this->data[$key]; }
    public function __isset($key) { return isset($this->data[$key]); }
    public function __call($method, $parameters) { return str_starts_with($method, 'with') ? $this->with(\Illuminate\Support\Str::camel(substr($method, 4)), $parameters[0]) : throw new \BadMethodCallException(sprintf('Method %s::%s does not exist.', static::class, $method)); }
    public function offsetExists($offset): bool { return isset($this->data[$offset]); }
    public function offsetGet($offset): mixed { return $this->data[$offset]; }
    public function offsetSet($offset, $value): void { $this->data[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->data[$offset]); }
}
class Factory implements \Illuminate\Contracts\View\Factory
{
    const IS_SHARED = true;
    private array $shared = [];
    public function make($view, $data = [], $mergeData = [])
    {
        \TlaPhp\note('Views are not rendered: the queries of a template do not run');
        return new View($view, [...$this->shared, ...$mergeData, ...($data instanceof \Illuminate\Contracts\Support\Arrayable ? $data->toArray() : $data)]);
    }
    public function first(array $views, $data = [], $mergeData = []) { return $this->make($views[0], $data, $mergeData); }
    public function share($key, $value = null) { $this->shared = [...$this->shared, ...(is_array($key) ? $key : [$key => $value])]; return $value; }
    public function shared($key, $default = null) { return $this->shared[$key] ?? $default; }
    public function exists($view) { return true; }
    public function composer($views, $callback) { return []; }
}
}

namespace Illuminate\Http {

class Response
{
    protected $content;
    protected int $status;
    public $headers;
    public $original;
    public function __construct($content = '', $status = 200, array $headers = []) { [$this->content, $this->status, $this->headers, $this->original] = [$content, $status, new ModelledHeaders($headers), $content]; }
    public function getOriginalContent() { return $this->original instanceof self ? $this->original->getOriginalContent() : $this->original; }
    public function status() { return $this->status; }
    public function getStatusCode() { return $this->status; }
    public function getContent() { return $this->content; }
    public function content() { return $this->content; }
    public function header($key, $values, $replace = true) { $this->headers->set($key, $values, $replace); return $this; }
    public function withHeaders($headers) { foreach ($headers as $key => $value) { $this->headers->set($key, $value); } return $this; }
    public function withoutHeader($key) { foreach ((array) $key as $one) { $this->headers->remove($one); } return $this; }
    public function cookie($cookie) { return $this->withCookie(...func_get_args()); }
    public function withCookie($cookie) { $this->headers->setCookie($cookie instanceof \Illuminate\Cookie\ModelledCookie ? $cookie : cookie(...func_get_args())); return $this; }
    public function withoutCookie($cookie, $path = null, $domain = null) { return $this->withCookie(cookie($cookie, null, -2628000)); }
    public function isRedirect() { return in_array($this->status, [201, 301, 302, 303, 307, 308], true); }
    public function isRedirection() { return $this->status >= 300 && $this->status < 400; }
    public function isSuccessful() { return $this->status >= 200 && $this->status < 300; }
    public function isOk() { return $this->status === 200; }
    public function isNotFound() { return $this->status === 404; }
    public function isForbidden() { return $this->status === 403; }
    public function setStatusCode($code) { $this->status = $code; return $this; }
}
class JsonResponse extends Response
{
    public function getData($assoc = false) { return json_decode($this->getContent(), $assoc); }
    public function getContent() { return json_encode($this->content); }
}
class RedirectResponse extends Response
{
    private string $target;
    public function __construct($url = '', $status = 302, array $headers = []) { parent::__construct('', $status, $headers); $this->setTargetUrl((string) $url); }
    public function getTargetUrl() { return $this->target; }
    public function setTargetUrl($url) { $this->target = $url; $this->headers->set('Location', $url); return $this; }
    public function getSession() { return session(); }
    public function with($key, $value = null) { foreach (is_array($key) ? $key : [$key => $value] as $name => $one) { session()->flash($name, $one); } return $this; }
    public function withInput(?array $input = null) { session()->flashInput($input ?? $this->input_()); return $this; }
    public function onlyInput() { return $this->withInput(\Illuminate\Support\Arr::only($this->input_(), func_get_args())); }
    public function exceptInput() { return $this->withInput(\Illuminate\Support\Arr::except($this->input_(), func_get_args())); }
    private function input_(): array { return \TlaPhp\Php\Container::get()->isGiven(Request::class) ? request()->input() : []; }
    public function withErrors($provider, $key = 'default')
    {
        $bag = $provider instanceof \Illuminate\Contracts\Support\MessageProvider ? $provider->getMessageBag() : new \Illuminate\Support\MessageBag((array) $provider);
        $errors = session()->get('errors');
        $errors = $errors instanceof \Illuminate\Support\ViewErrorBag ? $errors : new \Illuminate\Support\ViewErrorBag();
        session()->flash('errors', $errors->put($key, $bag));
        return $this;
    }
    public function withFragment($fragment) { return $this->withoutFragment()->setTargetUrl($this->target . '#' . \Illuminate\Support\Str::after($fragment, '#')); }
    public function withoutFragment() { return $this->setTargetUrl(\Illuminate\Support\Str::before($this->target, '#')); }
    public function __call($method, $parameters) { return str_starts_with($method, 'with') ? $this->with(\Illuminate\Support\Str::snake(substr($method, 4)), $parameters[0]) : throw new \BadMethodCallException(sprintf('Call to undefined method %s::%s()', static::class, $method)); }
}
/** The headers of a response. */
class ModelledHeaders
{
    private array $all = [];
    private array $cookies = [];
    public function __construct(array $headers) { foreach ($headers as $name => $value) { $this->set($name, $value); } }
    public function set($key, $values, $replace = true) { $key = strtolower(strtr($key, '_', '-')); $values = array_values((array) $values); $this->all[$key] = $replace || !isset($this->all[$key]) ? $values : [...$this->all[$key], ...$values]; }
    public function get($key, $default = null) { return $this->all[strtolower(strtr($key, '_', '-'))][0] ?? $default; }
    public function has($key) { return isset($this->all[strtolower(strtr($key, '_', '-'))]); }
    public function remove($key) { unset($this->all[strtolower(strtr($key, '_', '-'))]); }
    public function all($key = null) { return $key === null ? $this->all : ($this->all[strtolower(strtr($key, '_', '-'))] ?? []); }
    public function setCookie($cookie) { $this->cookies[] = $cookie; }
    public function getCookies() { return $this->cookies; }
}
/** An uploaded file is a name and a size. Its content is a text made of its name. */
class UploadedFile
{
    private string $path;
    private string $name;
    private string $mime;
    private int $error;
    private int $bytes = 1024;
    public function __construct($path, $originalName, $mimeType = null, $error = null, $test = false) { [$this->path, $this->name, $this->mime, $this->error] = [$path, basename(str_replace('\\', '/', $originalName)), $mimeType ?: 'application/octet-stream', $error ?? 0]; }
    public static function fake() { return new Testing\FileFactory(); }
    public function size($kilobytes) { $this->bytes = $kilobytes * 1024; return $this; }
    public function mimeType($mimeType) { $this->mime = $mimeType; return $this; }
    public function getSize(): int|false { return $this->bytes; }
    public function getError(): int { return $this->error; }
    public function isValid(): bool { return $this->error === 0; }
    public function path() { return $this->path; }
    public function getPath(): string { return dirname($this->path); }
    public function getPathname(): string { return $this->path; }
    public function getRealPath(): string|false { return $this->path; }
    public function getClientOriginalName() { return $this->name; }
    public function getClientOriginalExtension() { return pathinfo($this->name, PATHINFO_EXTENSION); }
    public function getClientMimeType() { return $this->mime; }
    public function getMimeType() { return $this->mime; }
    public function guessExtension() { $extension = strtolower($this->getClientOriginalExtension()); return $extension === '' ? null : ($extension === 'jpeg' ? 'jpg' : $extension); }
    public function extension() { return $this->guessExtension(); }
    public function clientExtension() { return $this->guessExtension(); }
    private ?string $hash = null;
    public function hashName($path = null)
    {
        $path = $path ? rtrim($path, '/') . '/' : '';
        $this->hash ??= \Illuminate\Support\Str::random(40);
        return $path . $this->hash . (($extension = $this->guessExtension()) ? ".{$extension}" : '');
    }
    public function get() { return $this->getContent(); }
    public function getContent() { return "content of {$this->name}"; }
    public function store($path = '', $options = []) { return $this->storeAs($path, $this->hashName(), $options); }
    public function storePublicly($path = '', $options = []) { return $this->store($path, $options); }
    public function storePubliclyAs($path, $name = null, $options = []) { return $this->storeAs($path, $name, $options); }
    public function storeAs($path, $name = null, $options = [])
    {
        if ($name === null || is_array($name)) {
            [$path, $name, $options] = ['', $path, $name ?? []];
        }
        $options = is_string($options) ? ['disk' => $options] : $options;
        return app(\Illuminate\Filesystem\FilesystemManager::class)->disk($options['disk'] ?? null)->putFileAs($path, $this, $name);
    }
    public function move($directory, $name = null) { \TlaPhp\unsupported('UploadedFile::move() is not modelled: store() is'); }
}

class Request implements \ArrayAccess
{
    protected array $data = [];
    protected array $files = [];
    protected array $headers = [];
    protected $userResolver = null;
    protected array $route = [];
    protected string $method = 'GET';
    protected array $inUrl_ = [];
    protected array $inBody_ = [];
    protected string $path_ = '';
    protected array $cookies_ = [];
    /** The last request that this process made is what request() answers, unless the scenario gave another. */
    private static ?Request $latest_ = null;

    public function __construct(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null) { [$this->data, $this->inUrl_, $this->inBody_, $this->cookies_] = [$request + $query, $query, $request, $cookies]; $this->files = array_map(self::file_(...), $files); }
    private static function file_($file) { return $file instanceof UploadedFile || $file === null ? $file : (is_array($file) ? array_map(self::file_(...), $file) : \TlaPhp\unsupported('A file of a request has to be an UploadedFile of Illuminate')); }
    public static function create($uri, $method = 'GET', array $parameters = [], array $cookies = [], array $files = [], array $server = [], $content = null)
    {
        [$path, $text] = [...explode('?', explode('#', $uri, 2)[0], 2), ''];
        parse_str($text, $inUrl);
        $hasBody = in_array(strtoupper($method), ['POST', 'PUT', 'DELETE', 'PATCH'], true);
        $request = $hasBody ? new static($inUrl, $parameters, [], $cookies, $files) : new static(array_replace($inUrl, $parameters), [], [], $cookies, $files);
        $request->method = strtoupper($method);
        $request->path_ = trim(preg_replace('~^[a-z]+://[^/]*~i', '', $path), '/');
        foreach ($server as $key => $value) {
            $request->headers[strtolower(str_replace('_', '-', preg_replace('/^HTTP_/', '', $key)))] = $value;
        }
        $container = \TlaPhp\Php\Container::get();
        if (!$container->isGiven(self::class) || $container->make(self::class) === self::$latest_) {
            $container->instance(self::class, $request);
            self::$latest_ = $request;
        }
        return $request;
    }
    public function method() { return $this->method; }
    public function isMethod($method) { return $this->method === strtoupper($method); }
    public function all($keys = null) { $all = $this->data; foreach ($this->files as $key => $file) { if (blank($all[$key] ?? null)) { $all[$key] = $file; } } if (!$keys) { return $all; } $results = []; foreach (is_array($keys) ? $keys : func_get_args() as $key) { \Illuminate\Support\Arr::set($results, $key, \Illuminate\Support\Arr::get($all, $key)); } return $results; }
    public function keys() { return [...array_keys($this->data), ...array_keys($this->files)]; }
    public function allFiles() { return $this->files; }
    public function file($key = null, $default = null) { return data_get($this->files, $key, $default); }
    public function hasFile($key) { foreach (is_array($files = $this->file($key)) ? $files : [$files] as $file) { if ($file instanceof UploadedFile) { return true; } } return false; }
    public function cookie($key = null, $default = null) { return $key === null ? $this->cookies_ : ($this->cookies_[$key] ?? $default); }
    public function hasCookie($key) { return $this->cookie($key) !== null; }
    public function session() { return session(); }
    public function getSession() { return session(); }
    public function setLaravelSession($session) {}
    public function hasSession($skipIfUninitialized = false) { return true; }
    public function old($key = null, $default = null) { return session()->getOldInput($key, $default); }
    public function flash() { session()->flashInput($this->data); }
    public function url() { return rtrim(rtrim((string) config('app.url', 'http://localhost'), '/') . '/' . $this->path_, '/'); }
    public function fullUrl() { return $this->url() . ($this->inUrl_ === [] ? '' : '?' . http_build_query($this->inUrl_)); }
    public function is(...$patterns) { foreach ($patterns as $pattern) { if (\Illuminate\Support\Str::is($pattern, $this->path())) { return true; } } return false; }
    public function segments() { return $this->path_ === '' ? [] : explode('/', $this->path_); }
    public function segment($index, $default = null) { return $this->segments()[$index - 1] ?? $default; }
    public function userAgent() { return $this->header('User-Agent'); }
    public function hasHeader($key) { return $this->header($key) !== null; }
    public function ajax() { return $this->header('X-Requested-With') === 'XMLHttpRequest'; }
    public function hasAny($keys) { foreach (is_array($keys) ? $keys : func_get_args() as $key) { if (\Illuminate\Support\Arr::has($this->all(), $key)) { return true; } } return false; }
    public function isNotFilled($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if (!$this->isEmpty_($one)) { return false; } } return true; }
    public function anyFilled($keys) { return !$this->isNotFilled(is_array($keys) ? $keys : func_get_args()); }
    public function whenHas($key, callable $callback, ?callable $default = null) { return $this->has($key) ? ($callback(data_get($this->all(), $key)) ?: $this) : ($default === null ? $this : $default()); }
    public function whenFilled($key, callable $callback, ?callable $default = null) { return $this->filled($key) ? ($callback(data_get($this->all(), $key)) ?: $this) : ($default === null ? $this : $default()); }
    public function mergeIfMissing(array $input) { return $this->merge(array_diff_key($input, $this->data)); }
    public function toArray(): array { return $this->all(); }
    public function input($key = null, $default = null) { return $key === null ? $this->data : data_get($this->data, $key, $default); }
    public function get(string $key, mixed $default = null): mixed { return $this->input($key, $default); }
    public function query($key = null, $default = null) { return $key === null ? $this->inUrl_ : ($this->inUrl_[$key] ?? $default); }
    public function post($key = null, $default = null) { return $key === null ? $this->inBody_ : ($this->inBody_[$key] ?? $default); }
    public function path() { return $this->path_ === '' ? '/' : rawurldecode($this->path_); }
    public function json($key = null, $default = null) { return $this->input($key, $default); }
    public function string($key, $default = null) { return new \Illuminate\Support\Stringable($this->input($key, $default)); }
    public function str($key, $default = null) { return $this->string($key, $default); }
    public function integer($key, $default = 0) { return intval($this->input($key, $default)); }
    public function float($key, $default = 0.0) { return floatval($this->input($key, $default)); }
    public function boolean($key = null, $default = false) { return filter_var($this->input($key, $default), FILTER_VALIDATE_BOOLEAN); }
    public function date($key) { return $this->input($key) === null ? null : \Illuminate\Support\Carbon::parse($this->input($key)); }
    public function enum($key, $enumClass) { return $this->input($key) === null ? null : $enumClass::tryFrom($this->input($key)); }
    public function collect($key = null) { return new \Illuminate\Support\Collection($this->input($key)); }
    public function only($keys) { $all = $this->all(); $results = []; foreach (is_array($keys) ? $keys : func_get_args() as $key) { if (\Illuminate\Support\Arr::has($all, $key)) { \Illuminate\Support\Arr::set($results, $key, data_get($all, $key)); } } return $results; }
    public function except($keys) { return \Illuminate\Support\Arr::except($this->all(), is_array($keys) ? $keys : func_get_args()); }
    public function has($key) { return \Illuminate\Support\Arr::has($this->all(), is_array($key) ? $key : func_get_args()); }
    public function exists($key) { return $this->has($key); }
    private function isEmpty_($key): bool { $value = $this->input($key); return !is_bool($value) && !is_array($value) && trim((string) $value) === ''; }
    public function filled($key) { foreach (is_array($key) ? $key : func_get_args() as $one) { if ($this->isEmpty_($one)) { return false; } } return true; }
    public function missing($key) { return !$this->has($key); }
    public function merge(array $input) { $query = array_diff_key($this->inUrl_, $this->inBody_); $this->data = $this->inBody_ === [] ? [...$this->data, ...$input] : [...array_diff_key($this->data, $query), ...$input] + $this->data; return $this; }
    public function replace(array $input) { $this->data = $input; return $this; }
    public function header($key = null, $default = null) { return $this->headers[strtolower($key)] ?? $default; }
    public function bearerToken() { $header = $this->header('Authorization', ''); return str_starts_with($header, 'Bearer ') ? substr($header, 7) : null; }
    public function ip() { return '127.0.0.1'; }
    public function expectsJson() { return true; }
    public function wantsJson() { return true; }
    public function user($guard = null) { return $this->userResolver === null ? app(\Illuminate\Auth\AuthManager::class)->user() : ($this->userResolver)(); }
    public function setUserResolver(\Closure $callback) { $this->userResolver = $callback; return $this; }
    /** What the request of the application holds, for a form request that the container makes. */
    public function copyFrom_(Request $other): void { [$this->data, $this->inUrl_, $this->inBody_, $this->headers, $this->route, $this->method, $this->path_, $this->userResolver, $this->files, $this->cookies_] = [$other->data, $other->inUrl_, $other->inBody_, $other->headers, $other->route, $other->method, $other->path_, $other->userResolver, $other->files, $other->cookies_]; }
    public function route($param = null, $default = null) { return $param === null ? \TlaPhp\unsupported('Request::route() without a name is not modelled') : ($this->route[$param] ?? $default); }
    /** For scenarios: what the route would have bound. */
    public function withRoute(array $parameters): static { $this->route = $parameters; return $this; }
    public function validate(array $rules, array $messages = [], array $attributes = []) { return (new \Illuminate\Validation\Validator($this->all(), $rules, $messages, $attributes))->validate(); }
    public function __get($key) { return $this->all()[$key] ?? $this->route[$key] ?? null; }
    public function __isset($key) { return $this->__get($key) !== null; }
    public function offsetExists($offset): bool { return isset($this->data[$offset]); }
    public function offsetGet($offset): mixed { return $this->__get($offset); }
    public function offsetSet($offset, $value): void { $this->data[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->data[$offset]); }
}
}

namespace Illuminate\Foundation\Http {
class FormRequest extends \Illuminate\Http\Request
{
    private ?array $validated_ = null;
    protected function check_(): array
    {
        if ($this->validated_ === null) {
            if (method_exists($this, 'prepareForValidation')) {
                $this->prepareForValidation();
            }
            if (method_exists($this, 'authorize') && !app()->call([$this, 'authorize'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
            $ask = fn (string $method) => method_exists($this, $method) ? app()->call([$this, $method]) : [];
            $validator = new \Illuminate\Validation\Validator(method_exists($this, 'validationData') ? $this->validationData() : $this->all(), $ask('rules'), $ask('messages'), $ask('attributes'));
            $validator->stopOnFirstFailure($this->stopOnFirstFailure ?? false);
            if (method_exists($this, 'withValidator')) {
                $this->withValidator($validator);
            }
            if (method_exists($this, 'after')) {
                $validator->after(app()->call([$this, 'after'], ['validator' => $validator]));
            }
            if ($validator->fails()) {
                method_exists($this, 'failedValidation') ? $this->failedValidation($validator) : $validator->validated();
            }
            if (method_exists($this, 'passedValidation')) {
                $this->passedValidation();
            }
            $this->validated_ = $validator->validated();
        }
        return $this->validated_;
    }
    /** What the container does when it gives a form request: it takes the request of the application, and checks it before anything else runs. */
    public function resolve_(): void
    {
        $current = \TlaPhp\Php\Container::get()->sharedInstance(\Illuminate\Http\Request::class);
        if ($current instanceof \Illuminate\Http\Request) {
            $this->copyFrom_($current);
        }
        $this->validateResolved();
    }
    public function setContainer($container) { return $this; }
    public function setRedirector($redirector) { return $this; }
    public function validated($key = null, $default = null) { return data_get($this->check_(), $key, $default); }
    public function safe(?array $keys = null) { return $keys === null ? new \Illuminate\Support\Collection($this->check_()) : \Illuminate\Support\Arr::only($this->check_(), $keys); }
    public function validateResolved() { $this->check_(); }
}
}

namespace Illuminate\Http\Resources {
interface PotentiallyMissing { public function isMissing(); }
class MissingValue implements PotentiallyMissing { public function isMissing() { return true; } }
class MergeValue
{
    public $data;
    public function __construct($data)
    {
        $this->data = match (true) {
            $data instanceof \Illuminate\Support\Collection => $data->all(),
            $data instanceof \JsonSerializable => $data->jsonSerialize(),
            default => $data,
        };
    }
}
trait ConditionallyLoadsAttributes
{
    protected function filter($data)
    {
        $index = -1;
        foreach ($data as $key => $value) {
            $index++;
            if (is_array($value)) {
                $data[$key] = $this->filter($value);
                continue;
            }
            if (is_numeric($key) && $value instanceof MergeValue) {
                return $this->mergeData($data, $index, $this->filter($value->data), array_values($value->data) === $value->data);
            }
            if ($value instanceof self && is_null($value->resource)) {
                $data[$key] = null;
            }
        }

        return $this->removeMissingValues($data);
    }

    protected function mergeData($data, $index, $merge, $numericKeys)
    {
        if ($numericKeys) {
            return $this->removeMissingValues(array_merge(array_merge(array_slice($data, 0, $index, true), $merge), $this->filter(array_values(array_slice($data, $index + 1, null, true)))));
        }

        return $this->removeMissingValues(array_slice($data, 0, $index, true) + $merge + $this->filter(array_slice($data, $index + 1, null, true)));
    }

    protected function removeMissingValues($data)
    {
        $numericKeys = true;
        foreach ($data as $key => $value) {
            if (($value instanceof PotentiallyMissing && $value->isMissing()) || ($value instanceof self && $value->resource instanceof PotentiallyMissing && $value->isMissing())) {
                unset($data[$key]);
            } else {
                $numericKeys = $numericKeys && is_numeric($key);
            }
        }
        if (property_exists($this, 'preserveKeys') && $this->preserveKeys === true) {
            return $data;
        }

        return $numericKeys ? array_values($data) : $data;
    }

    protected function when($condition, $value, $default = null)
    {
        if ($condition) {
            return value($value);
        }

        return func_num_args() === 3 ? value($default) : new MissingValue();
    }

    public function unless($condition, $value, $default = null)
    {
        return func_num_args() === 2 ? $this->when(!$condition, $value) : $this->when(!$condition, $value, $default);
    }

    protected function merge($value) { return $this->mergeWhen(true, $value); }

    protected function mergeWhen($condition, $value, $default = null)
    {
        if ($condition) {
            return new MergeValue(value($value));
        }

        return func_num_args() === 3 ? new MergeValue(value($default)) : new MissingValue();
    }

    protected function mergeUnless($condition, $value, $default = null)
    {
        return func_num_args() === 2 ? $this->mergeWhen(!$condition, $value) : $this->mergeWhen(!$condition, $value, $default);
    }

    protected function attributes($attributes) { return new MergeValue(\Illuminate\Support\Arr::only($this->resource->toArray(), $attributes)); }

    public function whenHas($attribute, $value = null, $default = null)
    {
        if (!array_key_exists($attribute, $this->resource->getAttributes())) {
            return func_num_args() === 3 ? value($default) : new MissingValue();
        }

        return func_num_args() === 1 ? $this->resource->{$attribute} : value($value, $this->resource->{$attribute});
    }

    protected function whenNull($value, $default = null) { return func_num_args() === 1 ? $this->when(is_null($value), $value) : $this->when(is_null($value), $value, $default); }
    protected function whenNotNull($value, $default = null) { return func_num_args() === 1 ? $this->when(!is_null($value), $value) : $this->when(!is_null($value), $value, $default); }

    protected function whenLoaded($relationship, $value = null, $default = null)
    {
        if (!$this->resource->relationLoaded($relationship)) {
            return func_num_args() === 3 ? value($default) : new MissingValue();
        }
        $loadedValue = $this->resource->{$relationship};
        if (func_num_args() === 1) {
            return $loadedValue;
        }
        if ($loadedValue === null) {
            return;
        }

        return $value === null ? $loadedValue : value($value, $loadedValue);
    }

    public function whenCounted($relationship, $value = null, $default = null)
    {
        $attribute = \Illuminate\Support\Str::snake($relationship) . '_count';
        if (!array_key_exists($attribute, $this->resource->getAttributes())) {
            return func_num_args() === 3 ? value($default) : new MissingValue();
        }
        if (func_num_args() === 1) {
            return $this->resource->{$attribute};
        }
        if ($this->resource->{$attribute} === null) {
            return;
        }

        return $value === null ? $this->resource->{$attribute} : value($value, $this->resource->{$attribute});
    }

    protected function whenPivotLoaded($table, $value, $default = null) { \TlaPhp\unsupported('whenPivotLoaded() is not modelled'); }

    protected function transform($value, callable $callback, $default = null) { return transform($value, $callback, func_num_args() === 3 ? $default : new MissingValue()); }
}
trait DelegatesToResource
{
    public function getRouteKey() { return $this->resource->getRouteKey(); }
    public function __isset($key) { return isset($this->resource->{$key}); }
    public function __unset($key) { unset($this->resource->{$key}); }
    public function __get($key) { return $this->resource->{$key}; }
    public function __call($method, $parameters) { return $this->resource->{$method}(...$parameters); }
    public function offsetExists($offset): bool { return isset($this->resource[$offset]); }
    public function offsetGet($offset): mixed { return $this->resource[$offset]; }
    public function offsetSet($offset, $value): void { $this->resource[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->resource[$offset]); }
}
}
namespace Illuminate\Http\Resources\Json {
class JsonResource implements \ArrayAccess, \JsonSerializable, \Illuminate\Contracts\Support\Responsable
{
    use \Illuminate\Http\Resources\ConditionallyLoadsAttributes, \Illuminate\Http\Resources\DelegatesToResource;
    public $resource;
    public $with = [];
    public $additional = [];
    public static $wrap = 'data';
    public static bool $forceWrapping = false;

    public function __construct($resource) { $this->resource = $resource; }
    public static function make(...$parameters) { return new static(...$parameters); }
    public static function collection($resource)
    {
        $collection = static::newCollection($resource);
        if (property_exists(static::class, 'preserveKeys')) {
            $collection->preserveKeys = (new static([]))->preserveKeys === true;
        }

        return $collection;
    }
    protected static function newCollection($resource) { return new AnonymousResourceCollection($resource, static::class); }

    public function resolve($request = null)
    {
        $data = $this->resolveResourceData($request ?: $this->resolveRequestFromContainer());
        if ($data instanceof \Illuminate\Contracts\Support\Arrayable) {
            $data = $data->toArray();
        } elseif ($data instanceof \JsonSerializable) {
            $data = $data->jsonSerialize();
        }

        return $this->filter((array) $data);
    }
    public function toAttributes($request)
    {
        if (property_exists($this, 'attributes')) {
            return $this->attributes;
        }

        return $this->toArray($request);
    }
    public function resolveResourceData($request) { return $this->toAttributes($request); }
    public function toArray($request)
    {
        if (is_null($this->resource)) {
            return [];
        }

        return is_array($this->resource) ? $this->resource : $this->resource->toArray();
    }
    public function toJson($options = 0) { return json_encode($this->jsonSerialize(), $options); }
    public function with($request) { return $this->with; }
    public function additional(array $data) { $this->additional = $data; return $this; }
    public function jsonOptions() { return 0; }
    public function withResponse($request, $response) {}
    protected function resolveRequestFromContainer() { return app('request'); }
    public static function wrap($value) { static::$wrap = $value; }
    public static function withoutWrapping() { static::$wrap = null; }
    public function response($request = null) { return $this->toResponse($request ?: $this->resolveRequestFromContainer()); }
    public function toResponse($request) { return (new ResourceResponse($this))->toResponse($request); }
    public function jsonSerialize(): array { return $this->resolve($this->resolveRequestFromContainer()); }
    public static function flushState() { static::$wrap = 'data'; static::$forceWrapping = false; }
}
class ResourceResponse implements \Illuminate\Contracts\Support\Responsable
{
    public $resource;
    public function __construct($resource) { $this->resource = $resource; }
    public function toResponse($request)
    {
        $response = response()->json(
            $this->wrap($this->resource->resolve($request), $this->resource->with($request), $this->resource->additional),
            $this->calculateStatus(),
            [],
            $this->resource->jsonOptions()
        );
        $response->original = $this->resource->resource;
        $this->resource->withResponse($request, $response);

        return $response;
    }
    protected function wrap($data, $with = [], $additional = [])
    {
        if ($data instanceof \Illuminate\Support\Collection) {
            $data = $data->all();
        }
        if ($this->haveDefaultWrapperAndDataIsUnwrapped($data)) {
            $data = [$this->wrapper() => $data];
        } elseif ($this->haveAdditionalInformationAndDataIsUnwrapped($data, $with, $additional)) {
            $data = [($this->wrapper() ?? 'data') => $data];
        }

        return array_merge_recursive($data, $with, $additional);
    }
    protected function haveDefaultWrapperAndDataIsUnwrapped($data)
    {
        if ($this->resource instanceof JsonResource && $this->resource::$forceWrapping) {
            return $this->wrapper() !== null;
        }

        return $this->wrapper() && !array_key_exists($this->wrapper(), $data);
    }
    protected function haveAdditionalInformationAndDataIsUnwrapped($data, $with, $additional)
    {
        return (!empty($with) || !empty($additional)) && (!$this->wrapper() || !array_key_exists($this->wrapper(), $data));
    }
    protected function wrapper() { return $this->resource::class::$wrap; }
    protected function calculateStatus() { return $this->resource->resource instanceof \Illuminate\Database\Eloquent\Model && $this->resource->resource->wasRecentlyCreated ? 201 : 200; }
}
class ResourceCollection extends JsonResource implements \Countable, \IteratorAggregate
{
    public $collects;
    public $collection;

    public function __construct($resource)
    {
        parent::__construct($resource);
        $this->resource = $this->collectResource($resource);
    }

    protected function collectResource($resource)
    {
        if ($resource instanceof \Illuminate\Http\Resources\MissingValue) {
            return $resource;
        }
        if ($resource instanceof \Illuminate\Pagination\AbstractPaginator) {
            \TlaPhp\unsupported('A resource collection of a paginator is not modelled');
        }
        if (is_array($resource)) {
            $resource = new \Illuminate\Support\Collection($resource);
        }
        $collects = $this->collects();
        $this->collection = $collects && !$resource->first() instanceof $collects ? $resource->mapInto($collects) : $resource->toBase();

        return $this->collection;
    }

    protected function collects()
    {
        $collects = null;
        if ($this->collects) {
            $collects = $this->collects;
        } elseif (str_ends_with(class_basename($this), 'Collection') && (class_exists($class = \Illuminate\Support\Str::replaceLast('Collection', '', $this::class)) || class_exists($class = \Illuminate\Support\Str::replaceLast('Collection', 'Resource', $this::class)))) {
            $collects = $class;
        }
        if (!$collects || is_a($collects, JsonResource::class, true)) {
            return $collects;
        }

        throw new \LogicException('Resource collections must collect instances of ' . JsonResource::class . '.');
    }

    public function getIterator(): \Traversable { return $this->collection->getIterator(); }
    public function count(): int { return $this->collection->count(); }

    public function toArray($request)
    {
        if ($this->collection->first() instanceof JsonResource) {
            return $this->collection->map(fn ($item) => $item->resolve($request))->all();
        }

        return $this->collection->map(fn ($item) => $item->toArray($request))->all();
    }
}
class AnonymousResourceCollection extends ResourceCollection
{
    public $collects;
    public $preserveKeys = false;
    public function __construct($resource, $collects)
    {
        $this->collects = $collects;
        parent::__construct($resource);
    }
    public function preserveKeys(bool $value = true): static { $this->preserveKeys = $value; return $this; }
}
}

namespace Illuminate\Validation {

class ValidationException extends \Exception
{
    public $validator;
    public $response;
    public $status = 422;
    public $errorBag = 'default';
    public $redirectTo;
    public function __construct($validator, $response = null, $errorBag = 'default')
    {
        [$this->validator, $this->response, $this->errorBag] = [$validator, $response, $errorBag];
        $messages = $validator->errors()->all();
        $more = count($messages) - 1;
        parent::__construct($messages === [] || !is_string($messages[0]) ? 'The given data was invalid.' : $messages[0] . ($more > 0 ? " (and {$more} more " . ($more === 1 ? 'error)' : 'errors)') : ''));
    }
    /** @internal */
    public static function of_($validator) { return new static($validator); }
    public static function withMessages(array $messages)
    {
        $validator = new Validator([], []);
        foreach ($messages as $key => $value) {
            foreach (\Illuminate\Support\Arr::wrap($value) as $message) {
                $validator->errors()->add($key, $message);
            }
        }
        return new static($validator);
    }
    public function errors() { return $this->validator->errors()->messages(); }
    public function status($status) { $this->status = $status; return $this; }
    public function errorBag($errorBag) { $this->errorBag = $errorBag; return $this; }
    public function redirectTo($url) { $this->redirectTo = $url; return $this; }
}
class Rule
{
    public static function unique($table, $column = 'NULL') { return new Rules\Unique($table, $column); }
    public static function exists($table, $column = 'NULL') { return new Rules\Exists($table, $column); }
    public static function in($values) { return new Rules\In(self::list_(func_get_args())); }
    public static function notIn($values) { return new Rules\NotIn(self::list_(func_get_args())); }
    private static function list_(array $arguments): array { $first = $arguments[0]; return $first instanceof \Illuminate\Contracts\Support\Arrayable ? $first->toArray() : (is_array($first) ? $first : $arguments); }
    public static function enum($type) { return new Rules\Enum($type); }
    public static function requiredIf($callback) { return value($callback) ? 'required' : ''; }
    public static function prohibitedIf($callback) { return value($callback) ? 'prohibited' : ''; }
    public static function excludeIf($callback) { return value($callback) ? 'exclude' : ''; }
    public static function when($condition, $rules, $defaultRules = []) { return new Rules\ModelledCondition($condition, $rules, $defaultRules); }
    public static function unless($condition, $rules, $defaultRules = []) { return new Rules\ModelledCondition($condition, $defaultRules, $rules); }
    public static function array($keys = null) { return $keys === null ? 'array' : 'array:' . implode(',', array_map(fn ($key) => $key instanceof \BackedEnum ? $key->value : $key, is_array($keys) ? $keys : func_get_args())); }
}
class Factory
{
    public function make(array $data, array $rules, array $messages = [], array $attributes = []) { return new Validator($data, $rules, $messages, $attributes); }
    public function validate(array $data, array $rules, array $messages = [], array $attributes = []) { return $this->make($data, $rules, $messages, $attributes)->validate(); }
}

/** The rules of Laravel that need no file; the others are errors. */
class Validator implements \Illuminate\Contracts\Validation\Validator
{
    /** Those that look at a field that is absent or empty too. */
    private const IMPLICIT = ['accepted', 'accepted_if', 'declined', 'declined_if', 'filled', 'missing', 'missing_if', 'missing_unless', 'missing_with', 'missing_with_all', 'present', 'present_if', 'present_unless', 'present_with', 'present_with_all', 'required', 'required_if', 'required_if_accepted', 'required_if_declined', 'required_unless', 'required_with', 'required_with_all', 'required_without', 'required_without_all'];
    private const EXCLUDING = ['exclude', 'exclude_if', 'exclude_unless', 'exclude_with', 'exclude_without'];
    private const SIZES = ['size', 'between', 'min', 'max', 'gt', 'gte', 'lt', 'lte'];
    private const NUMERIC = ['numeric', 'integer', 'decimal'];
    /** What the parameters of a rule are called in its message. */
    private const WORDS = [
        'between' => ['min', 'max'], 'digits_between' => ['min', 'max'], 'min' => ['min'], 'min_digits' => ['min'], 'max' => ['max'], 'max_digits' => ['max'],
        'size' => ['size'], 'digits' => ['digits'], 'date_format' => ['format'], 'multiple_of' => ['value'],
    ];

    private array $data;
    private array $given;
    /** @var array<string, list<array{mixed, list<mixed>}>> each rule and its parameters, by field */
    private array $rules = [];
    /** @var array<string, string> the rule with `*` that a field comes from */
    private array $patterns = [];
    private array $messages;
    private array $names;
    private ?\Illuminate\Support\MessageBag $errors = null;
    /** @var array<string, array<string, true>> */
    private array $failed = [];
    private array $excluded = [];
    private array $numeric = self::NUMERIC;
    private array $after = [];
    private bool $stopsAtFirst = false;
    private static array $lines = [];

    public function __construct(array $data, array $rules, array $messages = [], array $names = [])
    {
        [$this->data, $this->given, $this->messages, $this->names] = [$data, $rules, $messages, $names];
        // The fields of a rule with `*` come after the others, as in Laravel.
        $isPattern = fn ($field) => str_contains((string) $field, '*');
        foreach ([...array_filter(array_keys($rules), fn ($field) => !$isPattern($field)), ...array_filter(array_keys($rules), $isPattern)] as $field) {
            $given = $rules[$field];
            foreach ($this->expand((string) $field) as $one) {
                if ($one !== (string) $field) {
                    $this->patterns[$one] = (string) $field;
                }
                $this->rules[$one] = [...($this->rules[$one] ?? []), ...$this->parse($given)];
            }
        }
    }
    /** `items.*.id` as the fields there are, or would be. */
    private function expand(string $name): array
    {
        if (!str_contains($name, '*')) {
            return [$name];
        }
        [$head, $tail] = explode('*', $name, 2);
        $items = $head === '' ? $this->data : data_get($this->data, rtrim($head, '.'), []);
        $fields = [];
        foreach (is_array($items) ? array_keys($items) : [] as $key) {
            array_push($fields, ...$this->expand("{$head}{$key}{$tail}"));
        }
        return $fields;
    }
    /** @return list<array{mixed, list<mixed>}> */
    private function parse(mixed $rules): array
    {
        $parsed = [];
        foreach (is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]) as $rule) {
            if ($rule instanceof Rules\ModelledCondition) {
                array_push($parsed, ...$this->parse($rule->choose_($this->data)));
                continue;
            }
            if (is_array($rule)) {
                [$name, $parameters] = [(string) ($rule[0] ?? ''), array_slice($rule, 1)];
            } elseif (is_string($rule)) {
                [$name, $parameter] = explode(':', $rule, 2) + [1 => null];
                $parameters = $parameter === null ? [] : (in_array(strtolower($name), ['regex', 'not_regex', 'notregex'], true) ? [$parameter] : str_getcsv($parameter, ',', '"', '\\'));
            } elseif ($rule === null) {
                continue;
            } else {
                $parsed[] = [$rule, []];
                continue;
            }
            $name = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::studly(trim($name)));
            if ($name !== '') {
                $parsed[] = [match ($name) { 'int' => 'integer', 'bool' => 'boolean', default => $name }, $parameters];
            }
        }
        return $parsed;
    }

    private function run(): void
    {
        [$this->errors, $this->failed, $this->excluded] = [new \Illuminate\Support\MessageBag(), [], []];
        foreach ($this->rules as $field => $rules) {
            $field = (string) $field;
            if ($this->isExcluded($field)) {
                continue;
            }
            if ($this->stopsAtFirst && $this->errors->isNotEmpty()) {
                break;
            }
            foreach ($rules as [$rule, $parameters]) {
                $this->check($field, $rule, $parameters);
                if ($this->isExcluded($field) || ($this->hasRule($field, ['bail']) ? $this->errors->has($field) : array_intersect(array_keys($this->failed[$field] ?? []), self::IMPLICIT) !== [])) {
                    break;
                }
            }
        }
        foreach (array_keys($this->rules) as $field) {
            if ($this->isExcluded((string) $field)) {
                \Illuminate\Support\Arr::forget($this->data, $field);
                unset($this->rules[$field]);
            }
        }
        foreach ($this->after as $after) {
            $after($this);
        }
    }
    private function isExcluded(string $field): bool
    {
        for ($name = ''; $field !== ''; ) {
            [$part, $field] = explode('.', $field, 2) + [1 => ''];
            $name .= ($name === '' ? '' : '.') . $part;
            if (isset($this->excluded[$name])) {
                return true;
            }
        }
        return false;
    }
    public function hasRule($attribute, $rules) { return array_filter($this->rules[$attribute] ?? [], fn ($rule) => is_string($rule[0]) && in_array($rule[0], array_map(fn ($name) => \Illuminate\Support\Str::snake($name), (array) $rules), true)) !== []; }
    public function getValue($attribute) { return \Illuminate\Support\Arr::get($this->data, $attribute); }
    private function has(string $field): bool { return \Illuminate\Support\Arr::has($this->data, $field); }

    private function check(string $field, mixed $rule, array $parameters): void
    {
        if (in_array($rule, ['sometimes', 'nullable', 'bail'], true)) {
            return;
        }
        $value = $this->getValue($field);
        if (in_array($rule, self::EXCLUDING, true)) {
            if ($this->excludes($rule, $parameters)) {
                $this->excluded[$field] = true;
            }
            return;
        }
        $isImplicit = is_string($rule) ? in_array($rule, self::IMPLICIT, true) : ($rule->implicit ?? false) === true;
        if (!$isImplicit && ((is_string($value) && trim($value) === '') || !$this->has($field))) {
            return;
        }
        if (!$this->has($field) && $this->hasRule($field, ['sometimes'])) {
            return;
        }
        if (!$isImplicit && $value === null && $this->hasRule($field, ['nullable'])) {
            return;
        }
        $kind = $rule instanceof Rules\ModelledRule ? $rule->kind : $rule;
        if (in_array($kind, ['unique', 'exists'], true) && $this->errors->has($field)) {
            return;
        }
        if (is_string($rule) || ($rule instanceof Rules\ModelledRule && $kind !== '')) {
            $this->numeric = self::NUMERIC;
            // A field of the same list, for one of a list.
            $parameters = is_string($rule) && isset($this->patterns[$field]) ? array_map(fn ($one) => is_string($one) && str_contains($one, '*') && !in_array($rule, ['regex', 'not_regex'], true) ? $this->sibling($one, $field) : $one, $parameters) : $parameters;
            if (!(is_string($rule) ? $this->satisfies($rule, $parameters, $value, $field) : $rule->passes($value, $this->columnOf($field)))) {
                $this->addFailure($field, $kind, $parameters);
            }
            return;
        }
        $this->ask($rule, $field, $value);
    }
    /** `items.*.from` as seen from `items.3.to`. */
    private function sibling(string $pattern, string $field): string
    {
        $parts = explode('.', $field);
        $own = explode('.', $this->patterns[$field]);
        foreach (explode('.', $pattern) as $index => $part) {
            $names[] = $part === '*' && ($own[$index] ?? null) === '*' ? $parts[$index] : $part;
        }
        return implode('.', $names);
    }
    private function columnOf(string $field): string
    {
        $last = substr($field, (strrpos($field, '.') ?: -1) + 1);
        return isset($this->patterns[$field]) && !is_numeric($last) ? $last : $field;
    }
    /** A rule of the project: an object with validate(), or a function. */
    private function ask(object $rule, string $field, mixed $value): void
    {
        $messages = [];
        $fail = function ($message, $other = null) use (&$messages, $field) {
            $pending = new ModelledFailure($other ?? $message, fn ($message, array $words) => $this->fillIn(strtr($message, $words), $field, '', []));
            $messages[] = [$other === null ? $field : $message, $pending];
            return $pending;
        };
        if ($rule instanceof \Closure) {
            $rule($field, $value, $fail, $this);
        } elseif ($rule instanceof Rules\Password) {
            foreach ($rule->check_($this, $field, $value, $this->data, $this->messages, $this->names) as $message) {
                $messages[] = [$field, $message];
            }
        } elseif ($rule instanceof \Illuminate\Contracts\Validation\ValidationRule || $rule instanceof \Illuminate\Contracts\Validation\InvokableRule) {
            if ($rule instanceof \Illuminate\Contracts\Validation\DataAwareRule) {
                $rule->setData($this->data);
            }
            if ($rule instanceof \Illuminate\Contracts\Validation\ValidatorAwareRule) {
                $rule->setValidator($this);
            }
            $rule instanceof \Illuminate\Contracts\Validation\ValidationRule ? $rule->validate($field, $value, $fail) : $rule($field, $value, $fail);
        } elseif ($rule instanceof \Illuminate\Contracts\Validation\Rule) {
            if (!$rule->passes($field, $value)) {
                foreach ((array) $rule->message() as $message) {
                    $messages[] = [$field, $this->fillIn($message, $field, '', [])];
                }
            }
        } else {
            \TlaPhp\unsupported('The validation rule ' . $rule::class . ' is not modelled');
        }
        foreach ($messages as [$where, $message]) {
            $this->failed[$field][$rule::class] = true;
            $this->errors->add($where, (string) $message);
        }
    }

    // What a rule wants

    private function isGiven(mixed $value): bool { return !($value === null || (is_string($value) && trim($value) === '') || (is_countable($value) && count($value) < 1)); }
    private function isAccepted(mixed $value): bool { return in_array($value, ['yes', 'on', '1', 1, true, 'true'], true); }
    private function isDeclined(mixed $value): bool { return in_array($value, ['no', 'off', '0', 0, false, 'false'], true); }
    private function countGiven(array $fields): int { return count(array_filter($fields, fn ($one) => $this->isGiven($this->getValue($one)))); }
    /** Whether the other field has one of the values that `required_if:other,a,b` names. */
    private function matches(array $parameters): bool
    {
        $other = $this->getValue($parameters[0]);
        $values = array_slice($parameters, 1);
        if (is_bool($other) || $this->hasRule($parameters[0], ['boolean'])) {
            $values = array_map(fn ($value) => match ($value) { 'true' => true, 'false' => false, default => $value }, $values);
        }
        if ($other === null) {
            $values = array_map(fn ($value) => strtolower((string) $value) === 'null' ? null : $value, $values);
        }
        return in_array($other, $values, is_bool($other) || $other === null);
    }
    private function excludes(string $rule, array $parameters): bool
    {
        return match ($rule) {
            'exclude' => true,
            'exclude_if' => $this->has($parameters[0]) && $this->matches($parameters),
            'exclude_unless' => !$this->matches($parameters),
            'exclude_with' => $this->has($parameters[0]),
            'exclude_without' => $this->countGiven($parameters) < count($parameters),
        };
    }
    /** Whether an implicit rule applies here, and so whether the field has to be as it says. */
    private function applies(string $condition, array $parameters): bool
    {
        return match ($condition) {
            '' => true,
            'if' => $this->matches($parameters),
            'unless' => !$this->matches($parameters),
            'if_accepted' => $this->isAccepted($this->getValue($parameters[0])),
            'if_declined' => $this->isDeclined($this->getValue($parameters[0])),
        };
    }
    private function sizeOf(string $field, mixed $value): int|float
    {
        return match (true) {
            is_numeric($value) && $this->hasRule($field, $this->numeric) => trim((string) $value) + 0,
            is_array($value) => count($value),
            $value instanceof \Illuminate\Http\UploadedFile => $value->getSize() / 1024,
            default => mb_strlen((string) ($value ?? '')),
        };
    }
    private function compareWith(string $field, mixed $value, string $parameter, callable $isRight): bool
    {
        $other = $this->getValue($parameter);
        if (is_numeric($value)) {
            $this->numeric = [...self::NUMERIC, 'gt', 'gte', 'lt', 'lte'];
        }
        if ($other === null && is_numeric($value) && is_numeric($parameter)) {
            return $isRight($this->sizeOf($field, $value), $parameter + 0);
        }
        if (is_numeric($parameter)) {
            return false;
        }
        if ($this->hasRule($field, $this->numeric) && is_numeric($value) && is_numeric($other)) {
            return $isRight($value + 0, $other + 0);
        }
        return gettype($value) === gettype($other) && $isRight($this->sizeOf($field, $value), $this->sizeOf($field, $other));
    }
    private function timeOf(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        $time = is_string($value) || is_numeric($value) ? strtotime(is_string($value) ? $value : "@{$value}") : false;
        return $time === false ? null : $time;
    }
    private function isDateRight(string $field, mixed $value, string $parameter, string $rule): bool
    {
        if (!is_string($value) && !is_numeric($value) && !$value instanceof \DateTimeInterface) {
            return false;
        }
        $format = array_values(array_filter($this->rules[$field] ?? [], fn ($one) => $one[0] === 'date_format'))[0][1][0] ?? null;
        if ($format !== null) {
            $read = fn ($text) => is_scalar($text) && ($date = \DateTime::createFromFormat("!{$format}", (string) $text)) ? $date->getTimestamp() : $this->timeOf($text);
            $other = $read($parameter);
            if ($other === null && $this->getValue($parameter) === null) {
                return true;
            }
            [$first, $second] = [$read($value), $other ?? $read($this->getValue($parameter))];
            if ($first === null || $second === null) {
                return false;
            }
        } else {
            [$first, $second] = [$this->timeOf($value), $this->timeOf($parameter) ?? $this->timeOf($this->getValue($parameter))];
        }
        return match ($rule) { 'after' => $first > $second, 'after_or_equal' => $first >= $second, 'before' => $first < $second, 'before_or_equal' => $first <= $second, 'date_equals' => $first === $second };
    }
    /** What egulias/email-validator accepts, except for what hardly anybody writes: quotes, comments and addresses in brackets. */
    private static function isEmail(mixed $value, array $kinds): bool
    {
        if (!is_string($value) && !$value instanceof \Stringable) {
            return false;
        }
        $value = (string) $value;
        if (strlen($value) > 254 || preg_match('/[\r\n]/', $value) === 1) {
            return false;
        }
        $isRight = true;
        foreach ($kinds === [] ? ['rfc'] : array_unique($kinds) as $kind) {
            if ($kind === 'filter' || $kind === 'filter_unicode') {
                $isRight = $isRight && filter_var($value, FILTER_VALIDATE_EMAIL, $kind === 'filter' ? 0 : FILTER_FLAG_EMAIL_UNICODE) !== false;
                continue;
            }
            if (class_exists($kind)) {
                \TlaPhp\unsupported("The validation {$kind} of an e-mail address is not modelled");
            }
            $at = strrpos($value, '@');
            if ($at === false || $at === 0 || $at === strlen($value) - 1) {
                return false;
            }
            [$local, $domain] = [substr($value, 0, $at), substr($value, $at + 1)];
            if (preg_match('/["()\[\]\\\\]/', $value) !== 1 && preg_match('/[^\s@]\s+([^\s@]|\z)/', $value) === 1) {
                return false;
            }
            if (preg_match('/["()\[\]\\\\\s]/', $value) === 1) {
                \TlaPhp\unsupported("Whether '{$value}' is an e-mail address is not modelled: it has quotes, spaces, brackets or a comment");
            }
            $isRight = $isRight && preg_match('/[,<>:;@\x00-\x1f\x7f]|^\.|\.$|\.\./', $local) === 0 && preg_match('/^(?:[a-zA-Z0-9\x80-\xff]+(?:-+[a-zA-Z0-9\x80-\xff]+)*\.)*[a-zA-Z0-9\x80-\xff]+(?:-+[a-zA-Z0-9\x80-\xff]+)*$/', $domain) === 1
                && strlen($domain) <= 253 && max(array_map(strlen(...), explode('.', $domain))) <= 63;
            if ($kind === 'strict') {
                $isRight = $isRight && str_contains($domain, '.') && strlen($local) <= 64;
            } elseif ($kind === 'dns') {
                \TlaPhp\note('A domain of an e-mail address is taken as one that has a mail server (email:dns).');
            } elseif ($kind === 'spoof' && preg_match('/[\x80-\xff]/', $value) === 1) {
                \TlaPhp\unsupported('email:spoof of an address with letters outside of ASCII is not modelled');
            }
        }
        return $isRight;
    }
    /** The values of a list, for `distinct` and `in_array:other.*`. */
    private function valuesOf(string $pattern): array
    {
        $values = [];
        foreach ($this->expand($pattern) as $one) {
            if ($this->has($one)) {
                $values[$one] = $this->getValue($one);
            }
        }
        return $values;
    }

    private function satisfies(string $rule, array $parameters, mixed $value, string $field): bool
    {
        $least = ['accepted_if' => 2, 'declined_if' => 2, 'required_if' => 2, 'required_unless' => 2, 'prohibited_if' => 2, 'prohibited_unless' => 2, 'missing_if' => 2, 'missing_unless' => 2, 'present_if' => 2, 'present_unless' => 2, 'between' => 2, 'digits_between' => 2,
            'min' => 1, 'max' => 1, 'size' => 1, 'gt' => 1, 'gte' => 1, 'lt' => 1, 'lte' => 1, 'digits' => 1, 'same' => 1, 'different' => 1, 'regex' => 1, 'not_regex' => 1, 'date_format' => 1, 'decimal' => 1, 'multiple_of' => 1, 'after' => 1, 'before' => 1, 'after_or_equal' => 1, 'before_or_equal' => 1, 'date_equals' => 1, 'in_array' => 1,
            'exists' => 1, 'unique' => 1, 'min_digits' => 1, 'max_digits' => 1, 'required_with' => 1, 'required_with_all' => 1, 'required_without' => 1, 'required_without_all' => 1][$rule] ?? 0;
        if (count($parameters) < $least) {
            throw new \InvalidArgumentException("Validation rule {$rule} requires at least {$least} parameters.");
        }
        $isText = is_string($value) || is_numeric($value);
        $isArray = is_array($value);
        foreach (['required_', 'accepted_', 'declined_', 'prohibited_', 'missing_', 'present_'] as $prefix) {
            $condition = str_starts_with($rule, $prefix) ? substr($rule, strlen($prefix)) : null;
            if (in_array($condition, ['if', 'unless', 'if_accepted', 'if_declined'], true)) {
                if ($rule === 'required_if' && !$this->has($parameters[0])) {
                    return true;
                }
                return !$this->applies($condition, $parameters) || $this->satisfies(rtrim($prefix, '_'), [], $value, $field);
            }
        }
        switch ($rule) {
            case 'required':
                return $this->isGiven($value);
            case 'required_with':
                return $this->countGiven($parameters) === 0 || $this->isGiven($value);
            case 'required_with_all':
                return $this->countGiven($parameters) < count($parameters) || $this->isGiven($value);
            case 'required_without':
                return $this->countGiven($parameters) === count($parameters) || $this->isGiven($value);
            case 'required_without_all':
                return $this->countGiven($parameters) > 0 || $this->isGiven($value);
            case 'accepted':
                return $this->isAccepted($value);
            case 'declined':
                return $this->isDeclined($value);
            case 'present':
                return $this->has($field);
            case 'missing':
                return !$this->has($field);
            case 'present_with':
            case 'present_with_all':
            case 'missing_with':
            case 'missing_with_all':
                $there = count(array_filter($parameters, fn ($one) => $this->has($one)));
                $applies = str_ends_with($rule, '_all') ? $there === count($parameters) : $there > 0;
                return !$applies || $this->has($field) === str_starts_with($rule, 'present');
            case 'filled':
                return !$this->has($field) || $this->isGiven($value);
            case 'prohibited':
                return !$this->isGiven($value);
            case 'prohibits':
                return !$this->isGiven($value) || $this->countGiven($parameters) === 0;
            case 'integer':
                return ($parameters[0] ?? null) === 'strict' ? is_int($value) : !$isArray && filter_var($value, FILTER_VALIDATE_INT) !== false;
            case 'numeric':
                return is_numeric($value) && !(($parameters[0] ?? null) === 'strict' && is_string($value));
            case 'decimal':
                if (!is_numeric($value) || preg_match('/^[+-]?\d*\.?(\d*)$/', (string) $value, $found) !== 1) {
                    return false;
                }
                $places = strlen($found[1]);
                return isset($parameters[1]) ? $places >= $parameters[0] && $places <= $parameters[1] : $places == $parameters[0];
            case 'multiple_of':
                if (!is_numeric($value) || !is_numeric($parameters[0]) || $parameters[0] + 0 == 0) {
                    return false;
                }
                $times = $value / $parameters[0];
                return abs($times - round($times)) < 1e-9;
            case 'digits':
                return $isText && preg_match('/[^0-9]/', (string) $value) === 0 && strlen((string) $value) == $parameters[0];
            case 'digits_between':
                return $isText && preg_match('/[^0-9]/', (string) $value) === 0 && strlen((string) $value) >= $parameters[0] && strlen((string) $value) <= $parameters[1];
            case 'min_digits':
                return $isText && preg_match('/[^0-9]/', (string) $value) === 0 && strlen((string) $value) >= $parameters[0];
            case 'max_digits':
                return $isText && preg_match('/[^0-9]/', (string) $value) === 0 && strlen((string) $value) <= $parameters[0];
            case 'string':
                return is_string($value);
            case 'boolean':
                return in_array($value, ($parameters[0] ?? null) === 'strict' ? [true, false] : [true, false, 0, 1, '0', '1'], true);
            case 'array':
            case 'array_keys':
                return $isArray && ($parameters === [] || array_diff_key($value, array_fill_keys($parameters, '')) === []);
            case 'list':
                return $isArray && array_is_list($value);
            case 'required_array_keys':
                return $isArray && array_filter($parameters, fn ($key) => !array_key_exists($key, $value)) === [];
            case 'in_array_keys':
                return $isArray && array_filter($parameters, fn ($key) => array_key_exists($key, $value)) !== [];
            case 'contains':
                return $isArray && array_filter($parameters, fn ($one) => !in_array($one, $value)) === [];
            case 'doesnt_contain':
                return $isArray && array_intersect(array_map(fn ($one) => is_array($one) ? '' : (string) $one, $value), $parameters) === [];
            case 'alpha':
                return is_string($value) && preg_match(($parameters[0] ?? null) === 'ascii' ? '/\A[a-zA-Z]+\z/u' : '/\A[\pL\pM]+\z/u', $value) === 1;
            case 'alpha_dash':
                return $isText && preg_match(($parameters[0] ?? null) === 'ascii' ? '/\A[a-zA-Z0-9_-]+\z/u' : '/\A[\pL\pM\pN_-]+\z/u', (string) $value) === 1;
            case 'alpha_num':
                return $isText && preg_match(($parameters[0] ?? null) === 'ascii' ? '/\A[a-zA-Z0-9]+\z/u' : '/\A[\pL\pM\pN]+\z/u', (string) $value) === 1;
            case 'ascii':
                return !$isArray && preg_match('/[^\x00-\x7F]/', (string) $value) === 0;
            case 'base64':
                return is_string($value) && $value !== '' && base64_decode($value, true) !== false && base64_encode(base64_decode($value, true)) === $value;
            case 'lowercase':
                return is_string($value) && mb_strtolower($value) === $value;
            case 'uppercase':
                return is_string($value) && mb_strtoupper($value) === $value;
            case 'hex_color':
                return is_string($value) && preg_match('/^#(?:(?:[0-9a-f]{3}){1,2}|(?:[0-9a-f]{4}){1,2})$/i', $value) === 1;
            case 'starts_with':
                return $isText && \Illuminate\Support\Str::startsWith((string) $value, $parameters);
            case 'doesnt_start_with':
                return $isText && !\Illuminate\Support\Str::startsWith((string) $value, $parameters);
            case 'ends_with':
                return $isText && \Illuminate\Support\Str::endsWith((string) $value, $parameters);
            case 'doesnt_end_with':
                return $isText && !\Illuminate\Support\Str::endsWith((string) $value, $parameters);
            case 'email':
                return self::isEmail($value, $parameters);
            case 'url':
                return self::isUrl($value, $parameters);
            case 'ip':
            case 'ipv4':
            case 'ipv6':
                return !$isArray && filter_var($value, FILTER_VALIDATE_IP, match ($rule) { 'ip' => 0, 'ipv4' => FILTER_FLAG_IPV4, 'ipv6' => FILTER_FLAG_IPV6 }) !== false;
            case 'mac_address':
                return !$isArray && filter_var($value, FILTER_VALIDATE_MAC) !== false;
            case 'json':
                return is_scalar($value) && json_validate((string) $value);
            case 'uuid':
                if ($parameters !== [] && is_string($value)) {
                    return \Illuminate\Support\Str::isUuid($value) && match ($parameters[0]) { 'max' => strtolower($value) === 'ffffffff-ffff-ffff-ffff-ffffffffffff', '0' => $value === '00000000-0000-0000-0000-000000000000', default => $value[14] === $parameters[0] && in_array(strtolower($value[19]), ['8', '9', 'a', 'b'], true) };
                }
                return \Illuminate\Support\Str::isUuid($value);
            case 'ulid':
                return is_string($value) && preg_match('/\A[0-7][0-9a-hjkmnp-tv-z]{25}\z/i', $value) === 1;
            case 'timezone':
                if ($parameters !== []) {
                    \TlaPhp\unsupported('The validation rule timezone with a group is not modelled');
                }
                return in_array($value, timezone_identifiers_list(), true);
            case 'date':
                if ($value instanceof \DateTimeInterface) {
                    return true;
                }
                if (!$isText || strtotime((string) $value) === false) {
                    return false;
                }
                $date = date_parse((string) $value);
                return checkdate((int) $date['month'], (int) $date['day'], (int) $date['year']);
            case 'date_format':
                foreach ($isText ? $parameters : [] as $format) {
                    $date = \DateTime::createFromFormat("!{$format}", (string) $value);
                    if ($date !== false && $date->format($format) == $value) {
                        return true;
                    }
                }
                return false;
            case 'after':
            case 'after_or_equal':
            case 'before':
            case 'before_or_equal':
            case 'date_equals':
                return $this->isDateRight($field, $value, (string) $parameters[0], $rule);
            case 'min':
                return $this->sizeOf($field, $value) >= trim($parameters[0]) + 0;
            case 'max':
                return $this->sizeOf($field, $value) <= trim($parameters[0]) + 0;
            case 'size':
                return $this->sizeOf($field, $value) == trim($parameters[0]) + 0;
            case 'between':
                return $this->sizeOf($field, $value) >= trim($parameters[0]) + 0 && $this->sizeOf($field, $value) <= trim($parameters[1]) + 0;
            case 'gt':
                return $this->compareWith($field, $value, (string) $parameters[0], fn ($a, $b) => $a > $b);
            case 'gte':
                return $this->compareWith($field, $value, (string) $parameters[0], fn ($a, $b) => $a >= $b);
            case 'lt':
                return $this->compareWith($field, $value, (string) $parameters[0], fn ($a, $b) => $a < $b);
            case 'lte':
                return $this->compareWith($field, $value, (string) $parameters[0], fn ($a, $b) => $a <= $b);
            case 'in':
                if ($isArray) {
                    return $this->hasRule($field, ['array']) && array_filter($value, is_array(...)) === [] && array_diff($value, $parameters) === [];
                }
                return in_array((string) $value, $parameters, true);
            case 'not_in':
                foreach ($isArray ? $value : [$value] as $one) {
                    foreach (is_array($one) ? [] : $parameters as $parameter) {
                        if ((string) $one === (string) $parameter || (is_numeric($one) && is_numeric($parameter) && $one == $parameter)) {
                            return false;
                        }
                    }
                }
                return true;
            case 'in_array':
                return in_array($value, $this->valuesOf($parameters[0]), true);
            case 'distinct':
                foreach ($this->valuesOf($this->patterns[$field] ?? $field) as $name => $other) {
                    $isSame = in_array('ignore_case', $parameters, true) && is_string($value) ? is_scalar($other) && mb_strtolower((string) $other) === mb_strtolower($value) : (in_array('strict', $parameters, true) ? $other === $value : $other == $value);
                    if ((string) $name !== $field && $isSame) {
                        return false;
                    }
                }
                return true;
            case 'regex':
                return $isText && preg_match($parameters[0], (string) $value) === 1;
            case 'not_regex':
                return $isText && preg_match($parameters[0], (string) $value) === 0;
            case 'same':
                return $value === $this->getValue($parameters[0]);
            case 'confirmed':
                return $value === $this->getValue($parameters[0] ?? "{$field}_confirmation");
            case 'different':
                return array_filter($parameters, fn ($one) => $this->has($one) && $this->getValue($one) === $value) === [];
            case 'exists':
                $exists = new Rules\Exists($parameters[0], $parameters[1] ?? 'NULL');
                return $exists->with_(array_slice($parameters, 2))->passes($value, $this->columnOf($field));
            case 'unique':
                $unique = new Rules\Unique($parameters[0], $parameters[1] ?? 'NULL');
                $except = $parameters[2] ?? null;
                if ($except !== null && preg_match('/\[(.*)\]/', $except, $found) === 1) {
                    $except = $this->getValue($found[1]);
                }
                if ($except !== null && strtolower((string) $except) !== 'null') {
                    $unique->ignore($except, $parameters[3] ?? null);
                }
                return $unique->with_(array_slice($parameters, 4))->passes($value, $this->columnOf($field));
            case 'file':
                return $value instanceof \Illuminate\Http\UploadedFile;
            case 'image':
                return $value instanceof \Illuminate\Http\UploadedFile && in_array($value->guessExtension(), ['jpg', 'png', 'gif', 'bmp', 'webp', ...(in_array('allow_svg', $parameters, true) ? ['svg'] : [])], true);
            case 'mimes':
                return $value instanceof \Illuminate\Http\UploadedFile && ($value->guessExtension() === 'jpg' ? array_intersect(['jpg', 'jpeg'], $parameters) !== [] : in_array($value->guessExtension(), $parameters, true));
            case 'mimetypes':
                return $value instanceof \Illuminate\Http\UploadedFile && (in_array($value->getMimeType(), $parameters, true) || in_array(explode('/', $value->getMimeType())[0] . '/*', $parameters, true));
            case 'extensions':
                return $value instanceof \Illuminate\Http\UploadedFile && in_array(strtolower($value->getClientOriginalExtension()), $parameters, true);
            case 'current_password':
                $user = app(\Illuminate\Auth\AuthManager::class)->user();
                return $user !== null && \password_verify((string) $value, $user->getAuthPassword());
        }
        \TlaPhp\unsupported("The validation rule {$rule} is not modelled");
    }
    private static function isUrl(mixed $value, array $protocols): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if (preg_match('~^([a-z][a-z0-9+.\-]*)://~i', $value, $found) !== 1) {
            return false;
        }
        if ($protocols === [] && !in_array(strtolower($found[1]), ['http', 'https', 'ftp', 'ftps', 'sftp', 'ssh', 'git', 'ws', 'wss', 'file', 'ldap', 'ldaps', 'irc', 'redis', 'rtmp', 'rtsp', 'svn', 'telnet', 's3', 'mongodb', 'postgresql', 'mysql', 'amqp', 'amqps', 'jdbc'], true)) {
            \TlaPhp\unsupported("Whether Laravel takes {$found[1]}:// for a URL is not modelled");
        }
        if (str_contains($value, '://[')) {
            \TlaPhp\unsupported('A URL with an IPv6 address is not modelled');
        }
        $protocols = $protocols === [] ? '[a-z][a-z0-9+.\-]*' : implode('|', $protocols);
        return preg_match('~^(?:' . $protocols . ')://(?:(?:(?:[_.\pL\pN-]|%[0-9A-Fa-f]{2})+:)?(?:[_.\pL\pN-]|%[0-9A-Fa-f]{2})+@)?(?:(?:(?:[\pL\pN\pS\pM\-_]++\.)+(?:xn--[a-z0-9-]++|[\pL\pN\pM]++)|[a-z0-9\-_]++)\.?|\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})(?::[0-9]+)?(?:/(?:[\pL\pN\-._\~!$&\'()*+,;=:@]|%[0-9A-Fa-f]{2})*)*(?:\?(?:[\pL\pN\-._\~!$&\'\[\]()*+,;=:@/?]|%[0-9A-Fa-f]{2})*)?(?:\#(?:[\pL\pN\-._\~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*)?$~iu', $value) === 1;
    }

    // Messages

    public function addFailure($attribute, $rule, $parameters = [])
    {
        $this->errors ?? $this->run();
        $rule = str_contains($rule, '.') ? $rule : \Illuminate\Support\Str::snake($rule);
        $this->failed[$attribute][$rule] = true;
        $this->errors->add($attribute, $this->fillIn($this->messageOf($attribute, $rule), $attribute, $rule, $parameters));
    }
    private function typeOf(string $field): string { return $this->hasRule($field, $this->numeric) ? 'numeric' : ($this->hasRule($field, ['array', 'list']) ? 'array' : ($this->getValue($field) instanceof \Illuminate\Http\UploadedFile ? 'file' : 'string')); }
    /** @return array<string, mixed> the lines of the project, on top of those that Laravel has for English */
    private static function lines(): array
    {
        $locale = (string) config('app.locale', 'en');
        return self::$lines[$locale] ??= [...ModelledLines::VALIDATION, ...(\TlaPhp\returned("lang/{$locale}/validation.php") ?? \TlaPhp\returned("resources/lang/{$locale}/validation.php") ?? [])];
    }
    private function messageOf(string $field, string $rule): string
    {
        $own = $this->findOwn($field, $rule, $this->messages);
        $lines = self::lines();
        $own ??= $lines['custom'][$field][$rule] ?? $lines['custom'][$this->patterns[$field] ?? $field][$rule] ?? null;
        $line = $own ?? data_get($lines, $rule) ?? "validation.{$rule}";
        return is_array($line) ? $line[$this->typeOf($field)] ?? "validation.{$rule}." . $this->typeOf($field) : $line;
    }
    private function findOwn(string $field, string $rule, array $source): mixed
    {
        foreach (["{$field}.{$rule}", $rule, $field] as $wanted) {
            foreach ($source as $name => $message) {
                if (\Illuminate\Support\Str::is((string) $name, $wanted)) {
                    return is_array($message) && $wanted === $field ? $message[$rule] ?? null : $message;
                }
            }
        }
        return null;
    }
    private function nameOf(string $field): string
    {
        $names = $this->names + (self::lines()['attributes'] ?? []);
        foreach ([$field, $this->patterns[$field] ?? $field] as $one) {
            if (isset($names[$one])) {
                return $names[$one];
            }
        }
        foreach ($names as $name => $shown) {
            if (str_contains((string) $name, '*') && \Illuminate\Support\Str::is((string) $name, $field)) {
                return $shown;
            }
        }
        return isset($this->patterns[$field]) ? $field : str_replace('_', ' ', \Illuminate\Support\Str::snake($field));
    }
    private function show(string $field, mixed $value): string { return self::lines()['values'][$field][is_scalar($value) ? (string) $value : ''] ?? match (true) { is_array($value) => 'array', is_bool($value) => $value ? 'true' : 'false', $value === null => 'empty', default => (string) $value }; }
    private function fillIn(string $message, string $field, string $rule, array $parameters): string
    {
        $words = ['attribute' => $this->nameOf($field)];
        foreach (self::WORDS[$rule] ?? [] as $index => $word) {
            $words[$word] = (string) $parameters[$index];
        }
        $names = fn () => implode(' / ', array_map(fn ($one) => $this->nameOf($one), $parameters));
        if (str_ends_with($rule, '_if') || in_array($rule, ['missing_unless', 'present_unless'], true)) {
            $words += ['other' => $this->nameOf($parameters[0]), 'value' => $this->show($parameters[0], str_ends_with($rule, '_if') ? $this->getValue($parameters[0]) : $parameters[1])];
        } elseif (in_array($rule, ['required_unless', 'prohibited_unless'], true)) {
            $words += ['other' => $this->nameOf($parameters[0]), 'values' => implode(', ', array_map(fn ($one) => $this->show($parameters[0], $one), array_slice($parameters, 1)))];
        } elseif (str_contains($rule, '_with')) {
            $words += in_array($rule, ['starts_with', 'ends_with', 'doesnt_start_with', 'doesnt_end_with'], true) ? ['values' => implode(', ', $parameters)] : ['values' => $names()];
        } elseif (in_array($rule, ['same', 'different', 'in_array', 'required_if_accepted', 'required_if_declined', 'prohibited_if_accepted', 'prohibited_if_declined'], true)) {
            $words['other'] = $this->nameOf($parameters[0]);
        } elseif ($rule === 'prohibits') {
            $words['other'] = $names();
        } elseif (in_array($rule, ['in', 'not_in', 'mimes', 'mimetypes', 'extensions', 'array_keys', 'in_array_keys', 'required_array_keys', 'doesnt_contain'], true)) {
            $words['values'] = implode(', ', array_map(fn ($one) => $this->show($field, $one), $parameters));
        } elseif (in_array($rule, ['gt', 'gte', 'lt', 'lte'], true)) {
            $other = $this->getValue($parameters[0]);
            $words['value'] = $other === null ? $this->nameOf((string) $parameters[0]) : (string) $this->sizeOf($field, $other);
        } elseif (in_array($rule, ['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'], true)) {
            $words['date'] = strtotime((string) $parameters[0]) ? (string) $parameters[0] : $this->nameOf($parameters[0]);
        } elseif ($rule === 'decimal') {
            $words['decimal'] = implode('-', array_slice($parameters, 0, 2));
        }
        if (str_contains($message, ':input')) {
            $words['input'] = $this->show($field, $this->getValue($field));
        }
        if (str_contains($message, ':index') || str_contains($message, ':position')) {
            $index = array_values(array_filter(explode('.', $field), is_numeric(...)))[0] ?? null;
            $words += $index === null ? [] : ['index' => $index, 'position' => (string) ($index + 1)];
        }
        $replaced = [];
        foreach ($words as $word => $text) {
            $replaced += [":{$word}" => $text, ':' . strtoupper($word) => mb_strtoupper($text), ':' . ucfirst($word) => \Illuminate\Support\Str::ucfirst($text)];
        }
        return strtr($message, $replaced);
    }

    // What the application asks

    public function fails() { return !$this->passes(); }
    public function passes() { $this->run(); return $this->errors->isEmpty(); }
    public function errors() { $this->errors ?? $this->run(); return $this->errors; }
    public function messages() { return $this->errors(); }
    public function getMessageBag() { return $this->errors(); }
    public function failed() { $this->errors ?? $this->run(); $failed = []; foreach ($this->failed as $field => $rules) { foreach (array_keys($rules) as $rule) { $failed[$field][str_contains($rule, '\\') ? $rule : \Illuminate\Support\Str::studly($rule)] = []; } } return $failed; }
    public function after($callback) { foreach (is_array($callback) && !is_callable($callback) ? $callback : [$callback] as $one) { $this->after[] = is_object($one) && method_exists($one, 'after') ? $one->after(...) : $one; } return $this; }
    public function sometimes($attribute, $rules, callable $callback)
    {
        $data = new \Illuminate\Support\Fluent($this->data);
        foreach ((array) $attribute as $field) {
            if ($callback($data, $data)) {
                $this->rules[$field] = [...($this->rules[$field] ?? []), ...$this->parse($rules)];
            }
        }
        return $this;
    }
    public function stopOnFirstFailure($stopOnFirstFailure = true) { $this->stopsAtFirst = $stopOnFirstFailure; return $this; }
    public function getData() { return $this->data; }
    public function setData(array $data) { $this->__construct($data, $this->given, $this->messages, $this->names); return $this; }
    public function getRules() { return $this->given; }
    public function safe(?array $keys = null) { return $keys === null ? new \Illuminate\Support\Collection($this->validated()) : \Illuminate\Support\Arr::only($this->validated(), $keys); }
    public function validate() { $this->run(); return $this->validated(); }
    /** Only what has a rule; and of an array, only the parts that have one, as soon as any has. */
    public function validated()
    {
        $this->errors ?? $this->run();
        if ($this->errors->isNotEmpty()) {
            throw ValidationException::of_($this);
        }
        $parents = [];
        foreach (array_keys($this->rules) as $field) {
            for ($field = (string) $field; ($dot = strrpos($field, '.')) !== false; ) {
                $field = substr($field, 0, $dot);
                $parents[$field] = true;
            }
        }
        $values = [];
        foreach (array_keys($this->rules) as $field) {
            $value = $this->getValue($field);
            if ($this->has((string) $field) && !($this->hasRule($field, ['array', 'list']) && $value !== null && isset($parents[$field]))) {
                \Illuminate\Support\Arr::set($values, $field, $value);
            }
        }
        return $values;
    }
}
/** What `$fail(...)` gives back, so that the message can still be translated. */
class ModelledFailure implements \Stringable
{
    private string $message;
    private \Closure $finish;
    private array $words = [];
    public function __construct($message, \Closure $finish) { [$this->message, $this->finish] = [(string) $message, $finish]; }
    public function translate(array $replace = [], $locale = null) { foreach ($replace as $word => $text) { $this->words[":{$word}"] = (string) $text; } return $this; }
    public function translateChoice($number, array $replace = [], $locale = null) { \TlaPhp\unsupported('translateChoice() of a validation message is not modelled'); }
    public function __toString(): string { return ($this->finish)($this->message, $this->words); }
}
/** What Laravel says in English. */
class ModelledLines
{
    const VALIDATION = [
        'accepted' => 'The :attribute field must be accepted.',
        'file' => 'The :attribute field must be a file.',
        'image' => 'The :attribute field must be an image.',
        'mimes' => 'The :attribute field must be a file of type: :values.',
        'mimetypes' => 'The :attribute field must be a file of type: :values.',
        'extensions' => 'The :attribute field must have one of the following extensions: :values.',
        'accepted_if' => 'The :attribute field must be accepted when :other is :value.',
        'after' => 'The :attribute field must be a date after :date.',
        'after_or_equal' => 'The :attribute field must be a date after or equal to :date.',
        'alpha' => 'The :attribute field must only contain letters.',
        'alpha_dash' => 'The :attribute field must only contain letters, numbers, dashes, and underscores.',
        'alpha_num' => 'The :attribute field must only contain letters and numbers.',
        'array' => 'The :attribute field must be an array.',
        'array_keys' => 'The :attribute field must only contain the following keys: :values.',
        'ascii' => 'The :attribute field must only contain single-byte alphanumeric characters and symbols.',
        'base64' => 'The :attribute field must be a valid Base64 string.',
        'before' => 'The :attribute field must be a date before :date.',
        'before_or_equal' => 'The :attribute field must be a date before or equal to :date.',
        'between' => [
            'array' => 'The :attribute field must have between :min and :max items.',
            'file' => 'The :attribute field must be between :min and :max kilobytes.',
            'numeric' => 'The :attribute field must be between :min and :max.',
            'string' => 'The :attribute field must be between :min and :max characters.',
        ],
        'boolean' => 'The :attribute field must be true or false.',
        'confirmed' => 'The :attribute field confirmation does not match.',
        'contains' => 'The :attribute field is missing a required value.',
        'current_password' => 'The password is incorrect.',
        'date' => 'The :attribute field must be a valid date.',
        'date_equals' => 'The :attribute field must be a date equal to :date.',
        'date_format' => 'The :attribute field must match the format :format.',
        'decimal' => 'The :attribute field must have :decimal decimal places.',
        'declined' => 'The :attribute field must be declined.',
        'declined_if' => 'The :attribute field must be declined when :other is :value.',
        'different' => 'The :attribute field and :other must be different.',
        'digits' => 'The :attribute field must be :digits digits.',
        'digits_between' => 'The :attribute field must be between :min and :max digits.',
        'distinct' => 'The :attribute field has a duplicate value.',
        'doesnt_contain' => 'The :attribute field must not contain any of the following: :values.',
        'doesnt_end_with' => 'The :attribute field must not end with one of the following: :values.',
        'doesnt_start_with' => 'The :attribute field must not start with one of the following: :values.',
        'email' => 'The :attribute field must be a valid email address.',
        'ends_with' => 'The :attribute field must end with one of the following: :values.',
        'enum' => 'The selected :attribute is invalid.',
        'exists' => 'The selected :attribute is invalid.',
        'filled' => 'The :attribute field must have a value.',
        'gt' => [
            'array' => 'The :attribute field must have more than :value items.',
            'numeric' => 'The :attribute field must be greater than :value.',
            'string' => 'The :attribute field must be greater than :value characters.',
        ],
        'gte' => [
            'array' => 'The :attribute field must have :value items or more.',
            'numeric' => 'The :attribute field must be greater than or equal to :value.',
            'string' => 'The :attribute field must be greater than or equal to :value characters.',
        ],
        'hex_color' => 'The :attribute field must be a valid hexadecimal color.',
        'in' => 'The selected :attribute is invalid.',
        'in_array' => 'The :attribute field must exist in :other.',
        'in_array_keys' => 'The :attribute field must contain at least one of the following keys: :values.',
        'integer' => 'The :attribute field must be an integer.',
        'ip' => 'The :attribute field must be a valid IP address.',
        'ipv4' => 'The :attribute field must be a valid IPv4 address.',
        'ipv6' => 'The :attribute field must be a valid IPv6 address.',
        'json' => 'The :attribute field must be a valid JSON string.',
        'list' => 'The :attribute field must be a list.',
        'lowercase' => 'The :attribute field must be lowercase.',
        'lt' => [
            'array' => 'The :attribute field must have less than :value items.',
            'numeric' => 'The :attribute field must be less than :value.',
            'string' => 'The :attribute field must be less than :value characters.',
        ],
        'lte' => [
            'array' => 'The :attribute field must not have more than :value items.',
            'numeric' => 'The :attribute field must be less than or equal to :value.',
            'string' => 'The :attribute field must be less than or equal to :value characters.',
        ],
        'mac_address' => 'The :attribute field must be a valid MAC address.',
        'max' => [
            'array' => 'The :attribute field must not have more than :max items.',
            'file' => 'The :attribute field must not be greater than :max kilobytes.',
            'numeric' => 'The :attribute field must not be greater than :max.',
            'string' => 'The :attribute field must not be greater than :max characters.',
        ],
        'max_digits' => 'The :attribute field must not have more than :max digits.',
        'min' => [
            'array' => 'The :attribute field must have at least :min items.',
            'file' => 'The :attribute field must be at least :min kilobytes.',
            'numeric' => 'The :attribute field must be at least :min.',
            'string' => 'The :attribute field must be at least :min characters.',
        ],
        'min_digits' => 'The :attribute field must have at least :min digits.',
        'missing' => 'The :attribute field must be missing.',
        'missing_if' => 'The :attribute field must be missing when :other is :value.',
        'missing_unless' => 'The :attribute field must be missing unless :other is :value.',
        'missing_with' => 'The :attribute field must be missing when :values is present.',
        'missing_with_all' => 'The :attribute field must be missing when :values are present.',
        'multiple_of' => 'The :attribute field must be a multiple of :value.',
        'not_in' => 'The selected :attribute is invalid.',
        'not_regex' => 'The :attribute field format is invalid.',
        'numeric' => 'The :attribute field must be a number.',
        'password' => [
            'letters' => 'The :attribute field must contain at least one letter.',
            'mixed' => 'The :attribute field must contain at least one uppercase and one lowercase letter.',
            'numbers' => 'The :attribute field must contain at least one number.',
            'symbols' => 'The :attribute field must contain at least one symbol.',
            'uncompromised' => 'The given :attribute has appeared in a data leak. Please choose a different :attribute.',
        ],
        'present' => 'The :attribute field must be present.',
        'present_if' => 'The :attribute field must be present when :other is :value.',
        'present_unless' => 'The :attribute field must be present unless :other is :value.',
        'present_with' => 'The :attribute field must be present when :values is present.',
        'present_with_all' => 'The :attribute field must be present when :values are present.',
        'prohibited' => 'The :attribute field is prohibited.',
        'prohibited_if' => 'The :attribute field is prohibited when :other is :value.',
        'prohibited_if_accepted' => 'The :attribute field is prohibited when :other is accepted.',
        'prohibited_if_declined' => 'The :attribute field is prohibited when :other is declined.',
        'prohibited_unless' => 'The :attribute field is prohibited unless :other is in :values.',
        'prohibits' => 'The :attribute field prohibits :other from being present.',
        'regex' => 'The :attribute field format is invalid.',
        'required' => 'The :attribute field is required.',
        'required_array_keys' => 'The :attribute field must contain entries for: :values.',
        'required_if' => 'The :attribute field is required when :other is :value.',
        'required_if_accepted' => 'The :attribute field is required when :other is accepted.',
        'required_if_declined' => 'The :attribute field is required when :other is declined.',
        'required_unless' => 'The :attribute field is required unless :other is in :values.',
        'required_with' => 'The :attribute field is required when :values is present.',
        'required_with_all' => 'The :attribute field is required when :values are present.',
        'required_without' => 'The :attribute field is required when :values is not present.',
        'required_without_all' => 'The :attribute field is required when none of :values are present.',
        'same' => 'The :attribute field must match :other.',
        'size' => [
            'array' => 'The :attribute field must contain :size items.',
            'file' => 'The :attribute field must be :size kilobytes.',
            'numeric' => 'The :attribute field must be :size.',
            'string' => 'The :attribute field must be :size characters.',
        ],
        'starts_with' => 'The :attribute field must start with one of the following: :values.',
        'string' => 'The :attribute field must be a string.',
        'timezone' => 'The :attribute field must be a valid timezone.',
        'unique' => 'The :attribute has already been taken.',
        'uppercase' => 'The :attribute field must be uppercase.',
        'url' => 'The :attribute field must be a valid URL.',
        'ulid' => 'The :attribute field must be a valid ULID.',
        'uuid' => 'The :attribute field must be a valid UUID.',
    ];
}
}

namespace Illuminate\Validation\Rules {
/** Rule::when(): what it stands for is known only with the data. */
class ModelledCondition
{
    private $condition;
    private $rules;
    private $others;
    public function __construct($condition, $rules, $others) { [$this->condition, $this->rules, $this->others] = [$condition, $rules, $others]; }
    public function choose_(array $data) { $data = new \Illuminate\Support\Fluent($data); return value((is_callable($this->condition) ? ($this->condition)($data) : $this->condition) ? $this->rules : $this->others, $data); }
}
abstract class ModelledRule
{
    /** The rule of the same name says what is wrong. */
    public string $kind = '';
    abstract public function passes(mixed $value, string $field): bool;
}
abstract class DatabaseRule extends ModelledRule
{
    protected string $table;
    protected string $column;
    protected string $key = 'id';
    protected array $wheres = [];
    public function __construct($table, $column = 'NULL')
    {
        if (str_contains($table, '.')) {
            \TlaPhp\note('The database connection ' . strstr($table, '.', true) . ' is taken as the only one: the model has one database.');
            $table = substr($table, strpos($table, '.') + 1);
        }
        if (str_contains($table, '\\') && class_exists($table)) {
            $model = new $table();
            [$table, $this->key] = [$model->getTable(), $model->getKeyName()];
        }
        [$this->table, $this->column] = [$table, $column];
    }
    /** `exists:table,column,name,value,...` */
    public function with_(array $pairs): static
    {
        for ($i = 0; $i + 1 < count($pairs); $i += 2) {
            [$column, $value] = [$pairs[$i], $pairs[$i + 1]];
            match (true) {
                $value === 'NULL' => $this->whereNull($column),
                $value === 'NOT_NULL' => $this->whereNotNull($column),
                str_starts_with((string) $value, '!') => $this->whereNot($column, substr($value, 1)),
                default => $this->where($column, $value),
            };
        }
        return $this;
    }
    public function where($column, $value = null)
    {
        if (is_array($value)) {
            return $this->whereIn($column, $value);
        }
        $value = $value instanceof \BackedEnum ? $value->value : $value;
        $this->wheres[] = $column instanceof \Closure ? $column : ($value === null ? fn ($query) => $query->whereNull($column) : fn ($query) => $query->where($column, $value));
        return $this;
    }
    public function whereNull($column) { $this->wheres[] = fn ($query) => $query->whereNull($column); return $this; }
    public function whereNotNull($column) { $this->wheres[] = fn ($query) => $query->whereNotNull($column); return $this; }
    public function whereNot($column, $value) { $this->wheres[] = fn ($query) => $query->where($column, '!=', $value); return $this; }
    public function whereIn($column, $values) { $this->wheres[] = fn ($query) => $query->whereIn($column, $values); return $this; }
    public function whereNotIn($column, $values) { $this->wheres[] = fn ($query) => $query->whereNotIn($column, $values); return $this; }
    public function using(\Closure $callback) { $this->wheres[] = $callback; return $this; }
    public function withoutTrashed($deletedAtColumn = 'deleted_at') { return $this->whereNull($deletedAtColumn); }
    public function onlyTrashed($deletedAtColumn = 'deleted_at') { return $this->whereNotNull($deletedAtColumn); }
    protected function countOf_(mixed $value, string $field): int
    {
        $name = $this->column === 'NULL' ? $field : $this->column;
        $query = (new \Illuminate\Database\Connection())->table($this->table);
        is_array($value) ? $query->whereIn($name, $value) : $query->where($name, '=', $value);
        foreach ($this->wheres as $where) {
            $where($query);
        }
        return is_array($value) ? $query->distinct()->count($name) : $query->count();
    }
}
class Exists extends DatabaseRule
{
    public string $kind = 'exists';
    public function passes(mixed $value, string $field): bool { return $value === [] || $this->countOf_($value, $field) >= (is_array($value) ? count(array_unique($value)) : 1); }
}
class Unique extends DatabaseRule
{
    public string $kind = 'unique';
    public function ignore($id, $idColumn = null)
    {
        if ($id instanceof \Illuminate\Database\Eloquent\Model) {
            [$id, $idColumn] = [$id->{$idColumn ?? $id->getKeyName()}, $idColumn ?? $id->getKeyName()];
        }
        return $id === null ? $this : $this->whereNot($idColumn ?? $this->key, $id);
    }
    public function ignoreModel($model, $idColumn = null) { return $this->ignore($model, $idColumn); }
    public function passes(mixed $value, string $field): bool { return $this->countOf_($value, $field) === 0; }
}
class In extends ModelledRule
{
    public string $kind = 'in';
    protected array $values;
    public function __construct($values) { $this->values = array_map(fn ($value) => (string) ($value instanceof \BackedEnum ? $value->value : ($value instanceof \UnitEnum ? $value->name : $value)), array_values($values)); }
    public function passes(mixed $value, string $field): bool { return is_array($value) ? array_filter($value, is_array(...)) === [] && array_diff($value, $this->values) === [] : in_array((string) $value, $this->values, true); }
}
class NotIn extends In { public string $kind = 'not_in'; public function passes(mixed $value, string $field): bool { return array_intersect(array_map(strval(...), is_array($value) ? $value : [$value]), $this->values) === []; } }
class Enum extends ModelledRule
{
    public string $kind = 'enum';
    private string $type;
    private ?array $only = null;
    private array $except = [];
    public function __construct($type) { $this->type = $type; }
    public function only($values) { $this->only = is_array($values) ? $values : [$values]; return $this; }
    public function except($values) { $this->except = is_array($values) ? $values : [$values]; return $this; }
    public function passes(mixed $value, string $field): bool
    {
        if (!$value instanceof $this->type) {
            // A text that is not a number is a TypeError for an enum of numbers, which counts as wrong.
            $isNumber = is_int($this->type::cases()[0]->value ?? '');
            $value = $value === null || (!is_int($value) && !is_string($value)) || ($isNumber && !is_numeric($value)) ? null : $this->type::tryFrom($isNumber ? (int) $value : (string) $value);
        }
        return $value !== null && ($this->only === null || in_array($value, $this->only, true)) && !in_array($value, $this->except, true);
    }
}
class Password
{
    public bool $implicit = false;
    private int $min;
    private ?int $max = null;
    private array $wanted = [];
    private array $more = [];
    private static $default = null;
    public function __construct($min) { $this->min = max((int) $min, 1); }
    public static function min($size) { return new static($size); }
    public static function defaults($callback = null) { if ($callback === null) { return static::default(); } self::$default = $callback; }
    public static function default() { $password = is_callable(self::$default) ? (self::$default)() : self::$default; return $password ?? static::min(8); }
    public static function required() { return ['required', static::default()]; }
    public static function sometimes() { return ['sometimes', static::default()]; }
    public function max($size) { $this->max = $size; return $this; }
    public function mixedCase() { $this->wanted['mixed'] = '/(\p{Ll}+.*\p{Lu})|(\p{Lu}+.*\p{Ll})/u'; return $this; }
    public function letters() { $this->wanted['letters'] = '/\pL/u'; return $this; }
    public function symbols() { $this->wanted['symbols'] = '/\p{Z}|\p{S}|\p{P}/u'; return $this; }
    public function numbers() { $this->wanted['numbers'] = '/\pN/u'; return $this; }
    public function uncompromised($threshold = 0) { \TlaPhp\note('Password::uncompromised() asks a service on the internet: every password is taken as one that has not leaked.'); return $this; }
    public function rules($rules) { $this->more = \Illuminate\Support\Arr::wrap($rules); return $this; }
    /** @return list<string> what is wrong with it */
    public function check_($validator, string $field, mixed $value, array $data, array $messages, array $names): array
    {
        $own = new \Illuminate\Validation\Validator($data, [$field => ['string', "min:{$this->min}", ...($this->max === null ? [] : ["max:{$this->max}"]), ...$this->more]], $messages, $names);
        $own->after(function ($own) use ($field, $value): void {
            foreach (['mixed', 'letters', 'symbols', 'numbers'] as $kind) {
                if (is_string($value) && isset($this->wanted[$kind]) && preg_match($this->wanted[$kind], $value) !== 1) {
                    $own->addFailure($field, "password.{$kind}");
                }
            }
        });
        return $own->errors()->all();
    }
}
}

namespace Illuminate\Http\Client {
class ConnectionException extends \Exception {}
class RequestException extends \Exception { public $response; public function __construct($response) { $this->response = $response; $body = $response->body(); parent::__construct('HTTP request returned status code ' . $response->status() . ($body === '' || preg_match('/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', $body) !== 0 ? '' : ":\n" . (strlen($body) > 120 ? substr($body, 0, 120) . ' (truncated...)' : $body) . "\n"), $response->status()); } }
class Response implements \ArrayAccess
{
    private $body;
    private int $status;
    private array $headers;
    public function __construct($body = '', int $status = 200, array $headers = []) { [$this->body, $this->status, $this->headers] = [$body, $status, $headers]; }
    public function headers() { $headers = is_string($this->body) || isset($this->headers['Content-Type']) ? [] : ['Content-Type' => ['application/json']]; foreach ($this->headers as $name => $value) { $headers[$name] = (array) $value; } return $headers; }
    public function header(string $header) { foreach ($this->headers() as $name => $values) { if (strcasecmp($name, $header) === 0) { return implode(', ', $values); } } return ''; }
    public function hasHeader(string $header) { return $this->header($header) !== ''; }
    public function status() { return $this->status; }
    public function body() { return is_string($this->body) ? $this->body : json_encode($this->body); }
    public function json($key = null, $default = null) { $data = is_string($this->body) ? json_decode($this->body, true) : $this->body; return $key === null ? $data : data_get($data, $key, $default); }
    public function object() { return json_decode($this->body()); }
    public function collect($key = null) { return new \Illuminate\Support\Collection($this->json($key)); }
    public function ok() { return $this->status === 200; }
    public function successful() { return $this->status >= 200 && $this->status < 300; }
    public function failed() { return $this->status >= 400; }
    public function clientError() { return $this->status >= 400 && $this->status < 500; }
    public function serverError() { return $this->status >= 500; }
    public function throw($callback = null) { if ($this->failed()) { throw new RequestException($this); } return $this; }
    public function throwIf($condition) { return value($condition) ? $this->throw() : $this; }
    public function offsetExists($offset): bool { return isset($this->json()[$offset]); }
    public function offsetGet($offset): mixed { return $this->json()[$offset]; }
    public function offsetSet($offset, $value): void { throw new \LogicException('Response data may not be mutated using array access.'); }
    public function offsetUnset($offset): void { throw new \LogicException('Response data may not be mutated using array access.'); }
}
class ResponseSequence
{
    protected $responses;
    protected $failWhenEmpty = true;
    protected $emptyResponse;
    public function __construct(array $responses) { $this->responses = $responses; }
    public function push($body = null, int $status = 200, array $headers = []) { return $this->pushResponse(new Response($body ?? '', $status, $headers)); }
    public function pushStatus(int $status, array $headers = []) { return $this->pushResponse(new Response('', $status, $headers)); }
    public function pushResponse($response) { $this->responses[] = $response; return $this; }
    public function pushFailedConnection($message = null) { return $this->pushResponse(fn () => throw new ConnectionException($message ?? 'Connection refused')); }
    public function whenEmpty($response) { $this->failWhenEmpty = false; $this->emptyResponse = $response; return $this; }
    public function dontFailWhenEmpty() { return $this->whenEmpty(new Response()); }
    public function isEmpty() { return count($this->responses) === 0; }
    public function __invoke($request)
    {
        if ($this->failWhenEmpty && $this->isEmpty()) {
            throw new \OutOfBoundsException('A request was made, but the response sequence is empty.');
        }
        if (!$this->failWhenEmpty && $this->isEmpty()) {
            return value($this->emptyResponse ?? new Response());
        }
        $response = array_shift($this->responses);

        return $response instanceof \Closure ? $response($request) : $response;
    }
}
/** Every request needs an answer declared with Http::fake() in the scenario's boot(). */
class Factory
{
    const IS_SHARED = true;
    private array $fakes = [];
    private array $recorded = [];
    public function sequence(array $responses = []) { return new ResponseSequence($responses); }
    public function fakeSequence($url = '*') { $sequence = new ResponseSequence([]); $this->fake([$url => $sequence]); return $sequence; }
    public function recorded($callback = null)
    {
        $all = new \Illuminate\Support\Collection($this->recorded);

        return $callback === null ? $all : $all->filter(fn ($pair) => $callback($pair[0], $pair[1]));
    }
    public function fake($callback = null)
    {
        foreach (is_array($callback) ? $callback : ['*' => $callback ?? new Response()] as $pattern => $answer) {
            $this->fakes[$pattern] = $answer;
        }
        return $this;
    }
    public function response($body = null, $status = 200, $headers = []) { return new Response($body ?? '', $status, $headers); }
    public function preventStrayRequests($prevent = true) { return $this; }
    public function answer(string $method, string $url, array $data, array $headers = []): Response
    {
        foreach ($this->fakes as $pattern => $answer) {
            if ($pattern === '*' || \Illuminate\Support\Str::is(\Illuminate\Support\Str::startsWith($pattern, ['http://', 'https://', '*']) ? $pattern : "*{$pattern}", $url)) {
                $request = new ModelledRequest($method, $url, $data, $headers);
                $answer = \TlaPhp\Php\Model::ask_("{$method} {$url}", function () use ($answer, $request) {
                    while ($answer instanceof \Closure || $answer instanceof ResponseSequence) {
                        $answer = $answer($request);
                    }
                    return $answer instanceof Response ? $answer : new Response($answer);
                }, fn (bool $isDone) => new ConnectionException($isDone ? "cURL error 28: Operation timed out for {$url}" : "cURL error 7: Failed to connect to {$url}"));
                $this->recorded[] = [$request, $answer];

                return $answer;
            }
        }
        \TlaPhp\unsupported("Nothing says what {$method} {$url} answers: declare it with Http::fake() in the scenario's boot()");
    }
    public function __call($method, $arguments) { return (new PendingRequest($this))->{$method}(...$arguments); }
}
class ModelledRequest implements \ArrayAccess
{
    private string $method;
    private string $url;
    private array $data;
    private array $headers;
    public function __construct(string $method, string $url, array $data, array $headers = [])
    {
        [$this->method, $this->url, $this->data, $this->headers] = [$method, $url, $data, $headers];
    }
    public function method() { return $this->method; }
    public function url() { return $this->url; }
    public function data() { return $this->data; }
    public function body() { return match (true) { $this->isJson() => json_encode($this->data), $this->isForm() => http_build_query($this->data), default => '' }; }
    public function headers() { return $this->headers; }
    public function header($key) { return array_change_key_case($this->headers)[strtolower($key)] ?? []; }
    public function hasHeader($key, $value = null)
    {
        $has = array_key_exists(strtolower($key), array_change_key_case($this->headers));

        return $value === null ? $has : $has && array_diff(is_array($value) ? $value : [$value], $this->header($key)) === [];
    }
    public function hasHeaders($headers)
    {
        foreach (is_string($headers) ? [$headers => null] : $headers as $key => $value) {
            if (!$this->hasHeader($key, $value)) {
                return false;
            }
        }

        return true;
    }
    public function isForm() { return $this->hasHeader('Content-Type', 'application/x-www-form-urlencoded'); }
    public function isJson() { return $this->hasHeader('Content-Type') && str_contains($this->header('Content-Type')[0], 'json'); }
    public function offsetExists($offset): bool { return isset($this->data[$offset]); }
    public function offsetGet($offset): mixed { return $this->data[$offset]; }
    public function offsetSet($offset, $value): void { throw new \LogicException('Request data may not be mutated using array access.'); }
    public function offsetUnset($offset): void { throw new \LogicException('Request data may not be mutated using array access.'); }
}
class PendingRequest
{
    private Factory $factory;
    private string $base = '';
    private int $tries = 1;
    private bool $throws = false;
    public function __construct(Factory $factory) { $this->factory = $factory; }
    public function baseUrl($url) { $this->base = rtrim($url, '/') . '/'; return $this; }
    private array $headers = [];
    private array $query = [];
    private string $type = 'application/json';
    public function withHeaders(array $headers)
    {
        foreach ($headers as $name => $value) {
            $this->headers[$name] = array_merge($this->headers[$name] ?? [], is_array($value) ? $value : [(string) $value]);
        }

        return $this;
    }
    public function withHeader($name, $value) { return $this->withHeaders([$name => $value]); }
    public function replaceHeaders(array $headers) { $this->headers = array_diff_key($this->headers, $headers); return $this->withHeaders($headers); }
    public function withToken($token, $type = 'Bearer') { return $this->replaceHeaders(['Authorization' => trim("{$type} {$token}")]); }
    public function withBasicAuth($username, $password) { return $this->replaceHeaders(['Authorization' => 'Basic ' . base64_encode("{$username}:{$password}")]); }
    public function withUserAgent($userAgent) { return $this->replaceHeaders(['User-Agent' => trim((string) $userAgent)]); }
    public function withQueryParameters(array $parameters) { $this->query = array_replace($this->query, $parameters); return $this; }
    public function accept($contentType) { return $this->withHeaders(['Accept' => $contentType]); }
    public function acceptJson() { return $this->accept('application/json'); }
    public function contentType($contentType) { $this->type = $contentType; return $this; }
    public function asJson() { return $this->contentType('application/json'); }
    public function asForm() { return $this->contentType('application/x-www-form-urlencoded'); }
    public function withoutVerifying() { return $this; }
    public function withoutRedirecting() { return $this; }
    public function timeout($seconds) { return $this; }
    public function connectTimeout($seconds) { return $this; }
    public function throw($callback = null) { $this->throws = true; return $this; }
    public function retry($times, $sleepMilliseconds = 0, $when = null, $throw = true) { if ($when !== null) { \TlaPhp\unsupported('retry() with a condition is not modelled'); } $this->tries = $times; $this->throws = $this->throws || $throw; return $this; }
    private function send(string $method, $url, $data, bool $isQuery = false): Response
    {
        $url = str_starts_with($url, 'http') ? $url : $this->base . ltrim($url, '/');
        $data = match (true) {
            $data instanceof \JsonSerializable => $data->jsonSerialize(),
            $data instanceof \Illuminate\Contracts\Support\Arrayable => $data->toArray(),
            is_string($data) => \TlaPhp\unsupported('A query given as text is not modelled: give it as an array'),
            default => $data ?? [],
        };
        $query = $isQuery ? array_replace($this->query, $data) : $this->query;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = $isQuery || array_key_exists('content-type', array_change_key_case($this->headers)) ? $this->headers : $this->headers + ['Content-Type' => [$this->type]];
        for ($try = 1; ; $try++) {
            try {
                $response = $this->factory->answer($method, $url, $data, $headers);
                if ($try >= $this->tries || !$response->failed()) {
                    return $this->throws ? $response->throw() : $response;
                }
            } catch (ConnectionException $error) {
                if ($try >= $this->tries) {
                    throw $error;
                }
            }
        }
    }
    public function get($url, $query = null) { return $this->send('GET', $url, $query, true); }
    public function head($url, $query = null) { return $this->send('HEAD', $url, $query, true); }
    public function post($url, $data = []) { return $this->send('POST', $url, $data); }
    public function put($url, $data = []) { return $this->send('PUT', $url, $data); }
    public function patch($url, $data = []) { return $this->send('PATCH', $url, $data); }
    public function delete($url, $data = []) { return $this->send('DELETE', $url, $data); }
}
}

namespace {

use Illuminate\Support\Collection;

function app($abstract = null, array $parameters = []) { $app = \TlaPhp\Php\Container::get()->make(\Illuminate\Foundation\Application::class); return $abstract === null ? $app : $app->make($abstract, $parameters); }
function resolve($name, array $parameters = []) { return app($name, $parameters); }
function config($key = null, $default = null)
{
    $config = app(\Illuminate\Config\Repository::class);
    return match (true) { $key === null => $config, is_array($key) => $config->set($key), func_num_args() === 1 => $config->get($key), default => $config->get($key, $default) };
}
function env($key, $default = null) { return value($default); }
/** The places of the application: there is no server here, so they are those of an application in /var/www/html. */
function base_path($path = '') { return '/var/www/html' . ($path === '' ? '' : '/' . ltrim($path, '/')); }
function app_path($path = '') { return base_path('app' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function storage_path($path = '') { return base_path('storage' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function public_path($path = '') { return base_path('public' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function resource_path($path = '') { return base_path('resources' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function database_path($path = '') { return base_path('database' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function config_path($path = '') { return base_path('config' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function lang_path($path = '') { return base_path('lang' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function bootstrap_path($path = '') { return base_path('bootstrap' . ($path === '' ? '' : '/' . ltrim($path, '/'))); }
function fake($locale = null) { return app(\Faker\Generator::class); }
function now($tz = null) { return \Illuminate\Support\Carbon::now($tz); }
function today($tz = null) { return \Illuminate\Support\Carbon::today($tz); }
function collect($value = []) { return new Collection($value); }
function value($value, ...$args) { return $value instanceof \Closure ? $value(...$args) : $value; }
function data_get($target, $key, $default = null)
{
    if ($key === null) {
        return $target;
    }
    $parts = is_array($key) ? $key : (is_string($key) ? explode('.', $key) : [$key]);
    foreach ($parts as $index => $part) {
        if ($part === '*') {
            $rest = array_slice($parts, $index + 1);
            $items = [];
            foreach ($target instanceof Collection ? $target->all() : $target as $item) {
                $items[] = data_get($item, $rest);
            }
            return in_array('*', $rest, true) ? array_merge([], ...$items) : $items;
        }
        if (is_array($target) && array_key_exists($part, $target)) {
            $target = $target[$part];
        } elseif ($target instanceof \ArrayAccess && isset($target[$part])) {
            $target = $target[$part];
        } elseif (is_object($target) && isset($target->{$part})) {
            $target = $target->{$part};
        } else {
            return value($default);
        }
    }
    return $target;
}
function data_set(&$target, $key, $value, $overwrite = true)
{
    $parts = is_array($key) ? $key : explode('.', $key);
    $part = array_shift($parts);
    if ($part === '*') {
        \TlaPhp\unsupported('data_set() with * is not modelled');
    }
    if (is_object($target) && !$target instanceof \ArrayAccess) {
        if ($parts !== []) {
            $inner = $target->{$part} ?? [];
            data_set($inner, $parts, $value, $overwrite);
            $target->{$part} = $inner;
        } elseif ($overwrite || !isset($target->{$part})) {
            $target->{$part} = $value;
        }
        return $target;
    }
    if (!is_array($target) && !$target instanceof \ArrayAccess) {
        $target = [];
    }
    if ($parts !== []) {
        $inner = \Illuminate\Support\Arr::exists($target, $part) ? $target[$part] : [];
        data_set($inner, $parts, $value, $overwrite);
        $target[$part] = $inner;
    } elseif ($overwrite || !\Illuminate\Support\Arr::exists($target, $part)) {
        $target[$part] = $value;
    }
    return $target;
}
function data_fill(&$target, $key, $value) { return data_set($target, $key, $value, false); }
function tap($value, $callback = null) { if ($callback === null) { \TlaPhp\unsupported('tap() without a callback is not modelled'); } $callback($value); return $value; }
function with($value, ?callable $callback = null) { return $callback === null ? $value : $callback($value); }
function optional($value = null, ?callable $callback = null) { return $callback === null ? new \Illuminate\Support\Optional($value) : ($value === null ? null : $callback($value)); }
function transform($value, callable $callback, $default = null) { return filled($value) ? $callback($value) : value($default, $value); }
function blank($value) { return $value === null || (is_string($value) && trim($value) === '') || (!is_bool($value) && !is_numeric($value) && ($value instanceof \Countable ? count($value) === 0 : empty($value))); }
function filled($value) { return !blank($value); }
function class_basename($class) { $class = is_object($class) ? $class::class : $class; $at = strrpos($class, '\\'); return $at === false ? $class : substr($class, $at + 1); }
function throw_if($condition, $exception = 'RuntimeException', ...$parameters) { if ($condition) { throw is_string($exception) ? (class_exists($exception) ? new $exception(...$parameters) : new \RuntimeException($exception)) : value($exception, ...$parameters); } return $condition; }
function throw_unless($condition, $exception = 'RuntimeException', ...$parameters) { throw_if(!$condition, $exception, ...$parameters); return $condition; }
function abort($code, $message = '', array $headers = []) { throw $code === 404 ? new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException($message) : new \Symfony\Component\HttpKernel\Exception\HttpException($code, $message); }
function abort_if($boolean, $code, $message = '', array $headers = []) { if ($boolean) { abort($code, $message); } }
function abort_unless($boolean, $code, $message = '', array $headers = []) { if (!$boolean) { abort($code, $message); } }
function dispatch($job) { return new \Illuminate\Foundation\Bus\PendingDispatch($job instanceof \Closure ? \Illuminate\Queue\CallQueuedClosure::create($job) : $job); }
function class_uses_recursive($class) { $traits = \TlaPhp\traits(is_object($class) ? $class::class : $class); return array_combine($traits, $traits); }
function dispatch_sync($job, $handler = null) { return app(\Illuminate\Bus\Dispatcher::class)->dispatchSync($job); }
function event(...$args) { return app(\Illuminate\Events\Dispatcher::class)->dispatch(...$args); }
function broadcast($event = null) { return event($event); }
function report($exception) {}
function rescue(callable $callback, $rescue = null, $report = true) { try { return $callback(); } catch (\Throwable $error) { return value($rescue, $error); } }
function logger($message = null, array $context = []) { return $message === null ? app(\Illuminate\Log\Logger::class) : null; }
function info($message, $context = []) {}
function auth($guard = null) { return app(\Illuminate\Auth\AuthManager::class); }
function cache($key = null, $default = null) { $cache = app(\Illuminate\Cache\Repository::class); return $key === null ? $cache : (is_array($key) ? $cache->put(array_key_first($key), reset($key), $default) : $cache->get($key, $default)); }
function response($content = null, $status = 200, array $headers = []) { $factory = new \Illuminate\Routing\ResponseFactory(); return func_num_args() === 0 ? $factory : $factory->make($content, $status, $headers); }
function redirect($to = null, $status = 302, $headers = [], $secure = null) { $redirector = app(\Illuminate\Routing\Redirector::class); return $to === null ? $redirector : $redirector->to($to, $status, $headers); }
function back($status = 302, $headers = [], $fallback = false) { return app(\Illuminate\Routing\Redirector::class)->back($status, $headers, $fallback); }
function to_route($route, $parameters = [], $status = 302, $headers = []) { return redirect()->route($route, $parameters, $status, $headers); }
function route($name, $parameters = [], $absolute = true) { return app(\Illuminate\Routing\UrlGenerator::class)->route($name, $parameters, $absolute); }
function url($path = null, $parameters = [], $secure = null) { $url = app(\Illuminate\Routing\UrlGenerator::class); return $path === null ? $url : $url->to($path, $parameters); }
function secure_url($path, $parameters = []) { return url($path, $parameters); }
function asset($path, $secure = null) { return app(\Illuminate\Routing\UrlGenerator::class)->asset($path); }
function action($name, $parameters = [], $absolute = true) { return app(\Illuminate\Routing\UrlGenerator::class)->action($name, $parameters, $absolute); }
function view($view = null, $data = [], $mergeData = []) { $views = app(\Illuminate\View\Factory::class); return $view === null ? $views : $views->make($view, $data, $mergeData); }
function session($key = null, $default = null) { $session = app(\Illuminate\Session\Store::class); return $key === null ? $session : (is_array($key) ? $session->put($key) : $session->get($key, $default)); }
function old($key = null, $default = null) { return session()->getOldInput($key, $default); }
function csrf_token() { return session()->token(); }
function cookie($name = null, $value = null, $minutes = 0) { $jar = app(\Illuminate\Cookie\CookieJar::class); return $name === null ? $jar : $jar->make($name, $value, $minutes); }
function encrypt($value, $serialize = true) { return app(\Illuminate\Encryption\Encrypter::class)->encrypt($value, $serialize); }
function decrypt($value, $unserialize = true) { return app(\Illuminate\Encryption\Encrypter::class)->decrypt($value, $unserialize); }
function validator(array $data = [], array $rules = [], array $messages = [], array $attributes = []) { $factory = app(\Illuminate\Validation\Factory::class); return func_num_args() === 0 ? $factory : $factory->make($data, $rules); }
function request($key = null, $default = null)
{
    if (!\TlaPhp\Php\Container::get()->isGiven(\Illuminate\Http\Request::class)) {
        \TlaPhp\unsupported("request() needs the request of this process: app()->instance('request', Request::create('/path', 'POST', [...]))");
    }
    $request = app(\Illuminate\Http\Request::class);
    return $key === null ? $request : (is_array($key) ? $request->only($key) : $request->input($key, $default));
}
function policy($class) { return app(\Illuminate\Auth\Access\Gate::class)->getPolicyFor($class); }
function bcrypt($value) { return \password_hash($value, PASSWORD_BCRYPT); }
function str($string = null) { return $string === null ? \TlaPhp\unsupported('str() without a text is not modelled: use the Str class') : new \Illuminate\Support\Stringable($string); }
function __($key = null, $replace = [], $locale = null) { return $key; }
function trans($key = null, $replace = [], $locale = null) { return $key; }
function retry($times, callable $callback, $sleepMilliseconds = 0, $when = null)
{
    for ($attempt = 1; ; $attempt++) {
        try {
            return $callback($attempt);
        } catch (\Throwable $error) {
            if ($attempt >= $times || ($when !== null && !$when($error))) {
                throw $error;
            }
        }
    }
}
}
