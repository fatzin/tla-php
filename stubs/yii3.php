<?php

declare(strict_types=1);

// yiisoft/db, yiisoft/active-record, yiisoft/mutex and yiisoft/cache of Yii 3, as the
// interpreter of `tla php` runs them. Parts follow their code: see THIRD-PARTY.md.
// What is not here is an error, never ignored. This file is read, never executed.

namespace Yiisoft\Db\Exception {
class Exception extends \Exception { public ?array $errorInfo; public function __construct(string $message, ?array $errorInfo = [], ?\Exception $previous = null) { $this->errorInfo = $errorInfo; parent::__construct($message, 0, $previous); } }
class IntegrityException extends Exception {}
class SerializationFailureException extends Exception {}
class InvalidConfigException extends Exception {}
class InvalidCallException extends \BadMethodCallException {}
class NotSupportedException extends Exception {}
}

namespace Yiisoft\Db\Expression {
interface ExpressionInterface extends \TlaPhp\Yii\Node {}
class Expression implements ExpressionInterface, \Stringable
{
    private string $expression;
    private array $params;
    public function __construct(string $expression, array $params = []) { [$this->expression, $this->params] = [$expression, $params]; }
    public function node_(array $parameters = []): array { return \TlaPhp\Yii\Condition::parse($this->expression, [...$parameters, ...$this->params]); }
    public function text_(): string { return $this->expression; }
    public function getParams(): array { return $this->params; }
    public function __toString(): string { return $this->expression; }
}
}

namespace Yiisoft\Db\Connection {

interface ConnectionInterface { const MODELLED_BY = Connection::class; }
/** The settings of the connection do not matter: there is one database. */
class Connection implements ConnectionInterface
{
    const IS_SHARED = true;
    const NOT_MODELLED = ['getSchema', 'getTableSchema', 'getQueryBuilder', 'getQuoter', 'createBatchQueryResult', 'getServerInfo', 'getColumnFactory', 'close', 'createTransaction'];
    private ?\Yiisoft\Db\Transaction\Transaction $transaction_ = null;
    private $lastId_ = '';
    public function perform_(string $operation, mixed ...$arguments): mixed
    {
        return \TlaPhp\Php\Db::perform(function ($error) use ($operation, $arguments) {
            $info = [$error->sqlState, $error->errno, $error->text];
            $previous = new \PDOException($error->getMessage());
            \TlaPhp\write_property($previous, 'code', $error->sqlState);
            $previous->errorInfo = $info;
            $sql = match ($operation) { 'statement' => \TlaPhp\render($arguments[0]), 'sql' => $arguments[1] === [] ? $arguments[0] : \TlaPhp\render(\TlaPhp\sql('statement', $arguments[0], $arguments[1])), default => null };
            $message = $sql === null ? $error->getMessage() : $error->getMessage() . PHP_EOL . 'The SQL being executed was: ' . $sql;
            $class = $error->sqlState === '40001' ? \Yiisoft\Db\Exception\SerializationFailureException::class : (str_contains($message, 'SQLSTATE[23') || str_contains($message, 'SQLSTATE[HY') ? \Yiisoft\Db\Exception\IntegrityException::class : \Yiisoft\Db\Exception\Exception::class);
            return new $class($message, $info, $previous);
        }, $operation, ...$arguments);
    }
    /** PDO::ATTR_STRINGIFY_FETCHES is on: what a plain query reads is text, whatever the column, and NULL. Records are read by the type of their column instead. */
    public static function text_(mixed $value): mixed { return is_int($value) || is_float($value) ? (string) $value : (is_bool($value) ? (string) (int) $value : $value); }
    public static function texts_(array $rows): array { return array_map(fn ($row) => array_map(self::text_(...), $row), $rows); }
    public function result_(mixed $result): mixed { if (is_array($result) && isset($result['ids'])) { $this->lastId_ = \TlaPhp\Php\Db::lastId($result['ids'], $this->lastId_); return $result['rows'] ?? $result['count']; } return $result; }
    public function run_(array $statement): mixed { return $this->result_($this->perform_('statement', $statement)); }
    public function open(): void {}
    public function isActive(): bool { return true; }
    public function getDriverName(): string { return \TlaPhp\Php\Db::isPostgres() ? 'pgsql' : 'mysql'; }
    public function getTablePrefix(): string { return ''; }
    public function isSavepointEnabled(): bool { return true; }
    public function getLastInsertId(?string $sequenceName = null): string { return (string) $this->lastId_; }
    public function createCommand(?string $sql = null, array $params = []) { return new \Yiisoft\Db\Command\Command($this, $sql, $params); }
    public function createQuery() { return new \Yiisoft\Db\Query\Query($this); }
    public function select($columns = [], ?string $option = null) { return $this->createQuery()->select($columns, $option); }
    public function getTransaction() { return $this->transaction_ !== null && $this->transaction_->isActive() ? $this->transaction_ : null; }
    public function beginTransaction(?string $isolationLevel = null)
    {
        $transaction = $this->getTransaction() ?? ($this->transaction_ = new \Yiisoft\Db\Transaction\Transaction($this));
        $transaction->begin($isolationLevel);
        return $transaction;
    }
    public function transaction(\Closure $closure, ?string $isolationLevel = null): mixed
    {
        $transaction = $this->beginTransaction($isolationLevel);
        $level = $transaction->getLevel();
        try {
            $result = $closure($this);
            if ($transaction->isActive() && $transaction->getLevel() === $level) {
                $transaction->commit();
            }
        } catch (\Throwable $error) {
            if ($transaction->isActive() && $transaction->getLevel() === $level) {
                try {
                    $transaction->rollBack();
                } catch (\Throwable) {
                    // Yii only logs it.
                }
            }
            throw $error;
        }
        return $result;
    }
}
class ConnectionProvider
{
    const DEFAULT = 'default';
    private static array $given = [];
    public static function set($db, string $key = self::DEFAULT): void { self::$given[$key] = $db; }
    /** The default connection is the one of the container, when none was set; any other name has to be set. */
    public static function get(string $key = self::DEFAULT): ConnectionInterface
    {
        if ($key !== self::DEFAULT && !isset(self::$given[$key])) {
            throw new \InvalidArgumentException("Connection with name '{$key}' does not exist.");
        }
        return self::$given[$key] ??= \TlaPhp\Php\Container::get()->make(ConnectionInterface::class);
    }
    public static function has(string $key = self::DEFAULT): bool { return $key === self::DEFAULT || isset(self::$given[$key]); }
}
}

namespace Yiisoft\Db\Transaction {
interface TransactionInterface { const READ_UNCOMMITTED = 'READ UNCOMMITTED'; const READ_COMMITTED = 'READ COMMITTED'; const REPEATABLE_READ = 'REPEATABLE READ'; const SERIALIZABLE = 'SERIALIZABLE'; }
/** A transaction inside another is a savepoint. */
class Transaction implements TransactionInterface
{
    const NOT_MODELLED = ['setIsolationLevel', 'createSavepoint', 'rollBackSavepoint', 'releaseSavepoint'];
    private $db;
    private int $level = 0;
    public function __construct($db) { $this->db = $db; }
    public function isActive(): bool { return $this->level > 0 && \TlaPhp\Php\Db::inTransaction(); }
    public function getLevel(): int { return $this->level; }
    public function begin(?string $isolationLevel = null): void
    {
        if ($this->level === 0) {
            if ($isolationLevel === self::READ_UNCOMMITTED) {
                \TlaPhp\unsupported('READ UNCOMMITTED is not modelled');
            }
            $this->db->perform_('begin', $isolationLevel === null ? null : strtolower($isolationLevel));
        } else {
            $this->db->perform_('savepoint', "LEVEL{$this->level}");
        }
        $this->level++;
    }
    public function commit(): void
    {
        if (!$this->isActive()) {
            throw new \Yiisoft\Db\Exception\Exception('Failed to commit transaction: transaction was inactive.');
        }
        $this->level--;
        $this->level === 0 ? $this->db->perform_('commit') : $this->db->perform_('release', "LEVEL{$this->level}");
    }
    public function rollBack(): void
    {
        if ($this->isActive()) {
            $this->level--;
            $this->level === 0 ? $this->db->perform_('rollback') : $this->db->perform_('rollback_to', "LEVEL{$this->level}");
        }
    }
}
}

namespace Yiisoft\Db\Command {
interface CommandInterface {}
class Command implements CommandInterface
{
    const NOT_MODELLED = ['bindParam', 'query', 'setRetryHandler', 'truncateTable', 'dropTable', 'setRawSql', 'upsertReturning', 'upsertReturningPks', 'withTypecasting', 'withPhpTypecasting', 'withDbTypecasting', 'createTable', 'addColumn', 'createIndex', 'addForeignKey'];
    private $db;
    private ?string $sql;
    private array $params = [];
    private ?array $statement;
    public function __construct($db, ?string $sql = null, array $params = [], ?array $statement = null) { [$this->db, $this->sql, $this->statement] = [$db, $sql, $statement]; $this->bindValues($params); }
    public function setSql(string $sql): static { [$this->sql, $this->statement, $this->params] = [$sql, null, []]; return $this; }
    public function getSql(): string { return $this->statement === null ? \TlaPhp\Yii\Condition::clean($this->sql) : \TlaPhp\render($this->statement); }
    public function getRawSql(): string { return $this->statement !== null || $this->params === [] ? $this->getSql() : \TlaPhp\render(\TlaPhp\sql('statement', $this->getSql(), $this->params)); }
    public function bindValue(int|string $name, mixed $value, ?int $dataType = null): static { $this->params[is_int($name) ? $name - 1 : $name] = \TlaPhp\Yii\Condition::plain($value); return $this; }
    public function bindValues(array $values): static { foreach ($values as $name => $value) { $this->params[$name] = \TlaPhp\Yii\Condition::plain($value); } return $this; }
    private function perform(): mixed { return $this->statement !== null ? $this->db->run_($this->statement) : $this->db->result_($this->db->perform_('sql', $this->getSql(), $this->params)); }
    public function execute(): int { $result = $this->perform(); return is_array($result) ? count($result) : (int) $result; }
    public function queryAll(): array { return \Yiisoft\Db\Connection\Connection::texts_($this->perform()); }
    public function queryOne(): ?array { return \Yiisoft\Db\Connection\Connection::texts_($this->perform())[0] ?? null; }
    public function queryColumn(): array { return array_map(fn ($row) => reset($row), \Yiisoft\Db\Connection\Connection::texts_($this->perform())); }
    public function queryScalar(): bool|string|int|float|null { $rows = \Yiisoft\Db\Connection\Connection::texts_($this->perform()); return $rows === [] ? false : reset($rows[0]); }
    private function make(array $statement): static { [$this->statement, $this->sql, $this->params] = [$statement, null, []]; return $this; }
    private static function values(array $columns, array $params = []): array { return array_map(fn ($value) => \TlaPhp\Yii\Condition::value($value, $params), $columns); }
    private static function insertion(string $table, mixed $columns): array { return \TlaPhp\Php\Db::insert(\TlaPhp\Yii\Condition::clean($table), [\TlaPhp\Yii\Tables::typed($table, self::values(is_array($columns) ? $columns : \TlaPhp\unsupported('insert ... select is not modelled')), true)]); }
    public function insert(string $table, $columns): static { return $this->make(self::insertion($table, $columns)); }
    /** The key of an auto increment column is what the connection says was made, as text. */
    public function insertReturningPks(string $table, $columns): array { $this->insert($table, $columns)->execute(); $key = \TlaPhp\op('columns', \TlaPhp\Yii\Condition::clean($table))['id'] ?? null; return $key === null ? [] : [$key => $this->db->getLastInsertId()]; }
    public function insertBatch(string $table, iterable $rows, array $columns = []): static { return $this->make(\TlaPhp\Php\Db::insert(\TlaPhp\Yii\Condition::clean($table), array_map(fn ($row) => \TlaPhp\Yii\Tables::typed($table, self::values(array_is_list($row) ? array_combine($columns, $row) : $row), true), is_array($rows) ? $rows : iterator_to_array($rows, false)))); }
    public function upsert(string $table, $insertColumns, array|bool $updateColumns = true): static
    {
        $statement = self::insertion($table, $insertColumns);
        $statement['conflict'] = $updateColumns === false ? 'ignore' : 'update';
        $statement['set'] = $updateColumns === false ? [] : \TlaPhp\Yii\Tables::typed($table, self::values($updateColumns === true ? $insertColumns : $updateColumns), true);
        return $this->make($statement);
    }
    public function update(string $table, array $columns, $condition = '', $from = null, array $params = []): static
    {
        if ($from !== null) {
            \TlaPhp\unsupported('update() with a second table is not modelled');
        }
        return $this->make(\TlaPhp\Php\Db::update(\TlaPhp\Yii\Condition::clean($table), \TlaPhp\Yii\Tables::typed($table, self::values($columns, $params), true), \TlaPhp\Yii\Condition::build($condition, $params)));
    }
    public function delete(string $table, $condition = '', array $params = []): static { return $this->make(\TlaPhp\Php\Db::delete(\TlaPhp\Yii\Condition::clean($table), \TlaPhp\Yii\Condition::build($condition, $params))); }
}
}

namespace Yiisoft\Db\Query {
interface QueryInterface {}
/** What yiisoft/db adds to the queries of Yii 2: where() once only, and FOR. */
trait ModelledParts
{
    private bool $hasFor_ = false;
    private ?\Closure $callback_ = null;
    public function where($condition, array $params = []): static
    {
        if ($this->where_ !== null) {
            throw new \LogicException('The `where` condition was set earlier. Use the `setWhere()`, `andWhere()` or `orWhere()` method.');
        }
        return $this->setWhere_($condition, $params);
    }
    public function setWhere($condition, array $params = []): static { return $this->setWhere_($condition, $params); }
    public function for($value): static { if ($this->hasFor_) { throw new \LogicException('The `FOR` part was set earlier. Use the `setFor()` or `addFor()` method.'); } return $this->setFor($value); }
    public function setFor($value): static
    {
        $this->hasFor_ = $value !== null;
        $value = is_array($value) ? (count($value) === 1 ? $value[0] : \TlaPhp\unsupported('Several FOR parts are not modelled')) : $value;
        return $this->setLock_($value === null ? null : match (strtoupper(trim($value))) { 'UPDATE' => 'update', 'UPDATE SKIP LOCKED' => 'update skip', 'UPDATE NOWAIT' => 'update nowait', 'SHARE' => 'share', default => \TlaPhp\unsupported("FOR {$value} is not modelled") });
    }
    public function resultCallback(?\Closure $resultCallback): static { $this->callback_ = $resultCallback; return $this; }
    private function called_(array $rows): array { return $this->callback_ === null || $rows === [] ? $rows : ($this->callback_)($rows); }
}
class Query extends \TlaPhp\Yii\BaseQuery implements QueryInterface
{
    use ModelledParts;
    const NOT_MODELLED = ['union', 'batch', 'each', 'withQuery', 'addWithQuery', 'emulateExecution', 'withTypecasting', 'addFor', 'getWhere', 'getFrom', 'setHaving'];
    private $db_;
    public function __construct($db) { $this->db_ = $db; }
    public function createCommand() { return new \Yiisoft\Db\Command\Command($this->db_, null, [], $this->statement_()); }
    public function all(): array { return $this->index_($this->called_(\Yiisoft\Db\Connection\Connection::texts_($this->rows_($this->db_)))); }
    public function one(): array|object|null { return $this->called_(\Yiisoft\Db\Connection\Connection::texts_(array_slice($this->rows_($this->db_), 0, 1)))[0] ?? null; }
    public function scalar(): bool|int|string|float|null { return \Yiisoft\Db\Connection\Connection::text_($this->first_($this->db_)); }
    public function column(): array { return array_map(fn ($row) => reset($row), \Yiisoft\Db\Connection\Connection::texts_($this->rows_($this->db_))); }
    public function exists(): bool { return $this->exists_($this->db_); }
    public function count(string $sql = '*'): int|string { return $this->aggregate_($this->db_, 'count', $sql); }
    public function sum(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_(\TlaPhp\Php\Db::explainSum($this->aggregate_($this->db_, 'sum', $sql))); }
    public function average(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->aggregate_($this->db_, 'avg', $sql)); }
    public function min(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->aggregate_($this->db_, 'min', $sql)); }
    public function max(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->aggregate_($this->db_, 'max', $sql)); }
}
}

namespace Yiisoft\ActiveRecord {

use TlaPhp\Yii\Condition;

class OptimisticLockException extends \RuntimeException {}
class NotFoundException extends \RuntimeException {}
class UnknownPropertyException extends \RuntimeException {}
interface OptimisticLockInterface { public function optimisticLockPropertyName(): string; }
interface ActiveRecordInterface {}
interface ActiveQueryInterface extends \Yiisoft\Db\Query\QueryInterface {}

class ActiveQuery extends \TlaPhp\Yii\BaseActiveQuery implements ActiveQueryInterface
{
    use \Yiisoft\Db\Query\ModelledParts;
    const NOT_MODELLED = ['union', 'batch', 'each', 'withQuery', 'addWithQuery', 'emulateExecution', 'withTypecasting', 'addFor', 'getWhere', 'getFrom', 'setHaving'];
    private string $class_;
    private ?array $sql_ = null;
    public function __construct($modelClass) { $this->class_ = is_object($modelClass) ? $modelClass::class : $modelClass; }
    protected function make_(array $row): object { $record = $this->sample_(); $record->populateRecord($row); return $record; }
    protected function sample_(): object { return \TlaPhp\construct($this->class_, method_exists($this->class_, '__construct') && \TlaPhp\method_info($this->class_, '__construct')['params'] === 0 ? [] : null); }
    protected function tableName_(): string { return Condition::clean($this->sample_()->tableName()); }
    protected function key_(): ?string { return $this->sample_()->primaryKey()[0] ?? null; }
    protected function db_(): object { return $this->sample_()->db(); }
    protected function relationOf_(object $record, string $name): \TlaPhp\Yii\BaseActiveQuery { return $record->relationQuery($name); }
    protected function newQuery_(): \TlaPhp\Yii\BaseActiveQuery { return new ActiveQuery($this->class_); }
    protected static function read_(object $record, string $column): mixed { return $record->get($column); }
    protected static function relate_(object $record, string $name, mixed $related): void { $record->populateRelation($name, $related); }
    protected static function related_(object $record, string $name): mixed { return $record->isRelationPopulated($name) ? $record->relatedRecords()[$name] : null; }
    public function getModel() { return $this->sample_(); }
    public function sql(?string $value): static { $this->sql_ = $value === null ? null : [$value, []]; return $this; }
    public function setSql_(string $sql, array $params): static { $this->sql_ = [$sql, $params]; return $this; }
    private function bySql(): array { $rows = (new \Yiisoft\Db\Command\Command($this->db_(), ...$this->sql_))->queryAll(); return $this->isArray_ ? $rows : array_map($this->make_(...), $rows); }
    public function findByPk($values) { return (clone $this)->andWhere([($this->key_() ?? \TlaPhp\unsupported('findByPk() without a primary key is not modelled')) => is_array($values) ? (count($values) === 1 ? reset($values) : \TlaPhp\unsupported('A key of several columns is not modelled')) : $values])->one(); }
    public function all(): array { return $this->called_($this->sql_ === null ? $this->all_() : $this->index_($this->bySql())); }
    public function one(): array|ActiveRecordInterface|null { return $this->sql_ === null ? $this->one_() : ($this->bySql()[0] ?? null); }
    public function createCommand() { return new \Yiisoft\Db\Command\Command($this->db_(), null, [], $this->prepared_()->statement_()); }
    public function scalar(): bool|int|string|float|null { return \Yiisoft\Db\Connection\Connection::text_($this->prepared_()->first_($this->db_())); }
    public function column(): array { return array_map(fn ($row) => reset($row), \Yiisoft\Db\Connection\Connection::texts_($this->prepared_()->rows_($this->db_()))); }
    public function exists(): bool { return $this->prepared_()->exists_($this->db_()); }
    public function count(string $sql = '*'): int|string { return $this->prepared_()->aggregate_($this->db_(), 'count', $sql); }
    public function sum(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_(\TlaPhp\Php\Db::explainSum($this->prepared_()->aggregate_($this->db_(), 'sum', $sql))); }
    public function average(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->prepared_()->aggregate_($this->db_(), 'avg', $sql)); }
    public function min(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->prepared_()->aggregate_($this->db_(), 'min', $sql)); }
    public function max(string $sql): int|float|null|string { return \Yiisoft\Db\Connection\Connection::text_($this->prepared_()->aggregate_($this->db_(), 'max', $sql)); }
}

abstract class AbstractActiveRecord implements ActiveRecordInterface
{
    private ?array $old_ = null;
    private array $related_ = [];

    public function db(): \Yiisoft\Db\Connection\ConnectionInterface { return \Yiisoft\Db\Connection\ConnectionProvider::get(); }
    public function tableName(): string { $class = $this::class; $name = substr($class, (strrpos($class, '\\') ?: -1) + 1); return strtolower(preg_replace('/(?<=[a-z\d])([A-Z])/', '_$1', $name)); }
    private function schema(): array { $table = Condition::clean($this->tableName()); return \TlaPhp\op('columns', $table) ?? throw new \Yiisoft\Db\Exception\InvalidConfigException("The table does not exist: {$table}"); }
    public function tableSchema() { \TlaPhp\unsupported('tableSchema() is not modelled'); }
    public function primaryKey(): array { $id = $this->schema()['id']; return $id === null ? [] : [$id]; }
    public function propertyNames(): array { return $this->schema()['names']; }
    public function hasProperty(string $name): bool { return in_array($name, $this->propertyNames(), true); }

    /** Where the values are: in the properties of the class, whatever their visibility. */
    protected function valueOf_(string $name): array { return array_key_exists($name, \TlaPhp\properties($this::class)) || property_exists($this, $name) ? (\TlaPhp\uninitialized($this, $name) ? [] : [\TlaPhp\read_property($this, $name)]) : []; }
    /** A property that the class does not declare is made as a dynamic one, as `$this->$name = $value` does. */
    protected function put_(string $name, mixed $value): void
    {
        if (!isset(\TlaPhp\properties($this::class)[$name]) && !in_array('AllowDynamicProperties', array_column(\TlaPhp\attributes($this::class), 0), true)) {
            \TlaPhp\note('Creating the dynamic property ' . $this::class . "::\${$name} is deprecated since PHP 8.2.");
        }
        \TlaPhp\write_property($this, $name, $value);
    }
    /** The value of a column as the type of its property wants it. */
    private function toPhp(string $name, mixed $value): mixed
    {
        $type = ltrim((string) (\TlaPhp\properties($this::class)[$name]['type'] ?? ''), '?\\');
        $value = ($this->schema()['columns'][$name]['php'] ?? '') === 'json' && is_string($value) ? json_decode($value, true) : $value;
        return match (true) {
            $value === null => null,
            $type === 'bool' => (bool) $value,
            $type === 'int' => (int) $value,
            $type === 'float' => (float) $value,
            $type === 'string' => (string) $value,
            in_array($type, ['DateTimeImmutable', 'DateTimeInterface'], true) => new \DateTimeImmutable($value),
            $type !== '' && enum_exists($type) => $type::from($value),
            default => $value,
        };
    }
    public function get(string $propertyName): mixed { return $this->valueOf_($propertyName)[0] ?? null; }
    public function set(string $propertyName, mixed $value): void { $this->put_($propertyName, $value); }
    public function propertyValues(?array $names = null, array $except = []): array { $values = []; foreach ($names ?? $this->propertyNames() as $name) { if (!in_array($name, $except, true)) { $values[$name] = $this->get($name); } } return $values; }
    /** What the properties hold, in the order the class declares them (the order of `(array) $record`), then the others. */
    private function given(?array $names = null): array
    {
        $wanted = $names ?? $this->propertyNames();
        $values = [];
        foreach ([...array_keys(\TlaPhp\properties($this::class)), ...$wanted] as $name) {
            if (in_array($name, $wanted, true) && !array_key_exists($name, $values) && ($value = $this->valueOf_($name)) !== []) {
                $values[$name] = $value[0];
            }
        }
        return $values;
    }
    public function isNew(): bool { return $this->old_ === null; }
    public function markAsNew(): void { $this->old_ = null; }
    public function markAsExisting(): void { $this->old_ = $this->given(); }
    public function oldValue(string $propertyName): mixed { return $this->old_[$propertyName] ?? null; }
    public function oldValues(): array { return $this->old_ ?? []; }
    public function assignOldValue(string $propertyName, mixed $value): void { $this->old_[$propertyName] = $value; }
    public function assignOldValues(?array $propertyValues = null): void { $this->old_ = $propertyValues; }
    public function markPropertyChanged(string $name): void { unset($this->old_[$name]); }
    /** What has no old value comes first, then what differs from it, as `===` says: two date objects of one time are two values. */
    public function newValues(?array $propertyNames = null): array
    {
        $values = $this->given($propertyNames);
        if ($this->old_ === null) {
            return $values;
        }
        $result = array_diff_key($values, $this->old_);
        foreach (array_diff_key($values, $result) as $name => $value) {
            if ($value !== $this->old_[$name]) {
                $result[$name] = $value;
            }
        }
        return $result;
    }
    public function isPropertyChanged(string $name): bool
    {
        $values = $this->given();
        return empty($this->old_) || !array_key_exists($name, $this->old_) ? array_key_exists($name, $values) : !array_key_exists($name, $values) || $values[$name] !== $this->old_[$name];
    }
    public function isChanged(): bool { return $this->newValues() !== []; }
    private function key(): string { $key = $this->primaryKey(); return count($key) === 1 ? $key[0] : throw new \Yiisoft\Db\Exception\Exception($this::class . ' has no primary key or more than one.'); }
    public function primaryKeyValue(): float|int|string|null { return $this->get($this->key()); }
    public function primaryKeyValues(): array { return [$this->key() => $this->get($this->key())]; }
    public function primaryKeyOldValue(): float|int|string|null { return $this->oldValue($this->key()); }
    public function primaryKeyOldValues(): array { return [$this->key() => $this->oldValue($this->key())]; }
    public function equals($record): bool { return !$this->isNew() && !$record->isNew() && $this->tableName() === $record->tableName() && $this->primaryKeyValues() === $record->primaryKeyValues(); }
    public function populateProperties(array $values): void { foreach ($values as $name => $value) { $this->set($name, $value); } }
    public function populateRecord(array|object $row): static { foreach ($row as $name => $value) { if (in_array($name, $this->propertyNames(), true)) { $this->put_($name, $this->toPhp($name, $value)); $this->old_[$name] = $this->get($name); } } $this->related_ = []; return $this; }
    public function loadDefaultValues(bool $skipIfSet = true): static { foreach ($this->schema()['columns'] ?? [] as $name => $column) { if ($column['default'] !== null && !is_array($column['default']) && (!$skipIfSet || $this->get($name) === null)) { $this->put_($name, $this->toPhp($name, $column['default'])); } } return $this; }

    // Reading

    public static function query($modelClass = null) { return new ActiveQuery($modelClass ?? static::class); }
    public function createQuery($modelClass = null) { return static::query($modelClass ?? $this); }
    public function refresh(): bool
    {
        $record = $this->createQuery()->findByPk($this->primaryKeyOldValue());
        if ($record === null) {
            return false;
        }
        foreach ($record->given() as $name => $value) {
            $this->put_($name, $value);
        }
        [$this->old_, $this->related_] = [$record->old_, []];
        return true;
    }

    // Writing

    public function updateAll(array $propertyValues, $condition = [], $from = null, array $params = []): int { return $this->db()->createCommand()->update($this->tableName(), $propertyValues, $condition, $from, $params)->execute(); }
    public function deleteAll(array $condition = []): int { return $this->db()->createCommand()->delete($this->tableName(), $condition)->execute(); }
    public function updateAllCounters(array $counters, $condition = '', $from = null, array $params = []): int { $set = []; foreach ($counters as $name => $by) { $set[$name] = \TlaPhp\Yii\Fixed::of(['op', '+', ['col', $name], ['val', $by]]); } return $this->updateAll($set, $condition, $from, $params); }
    public function updateCounters(array $counters): void
    {
        $this->updateAllCounters($counters, $this->primaryKeyOldValues());
        foreach ($counters as $name => $by) {
            $this->put_($name, ($this->get($name) ?? 0) + $by);
            $this->old_[$name] = $this->get($name);
        }
    }
    public function save(?array $properties = null): void { if ($this->isNew()) { $this->insert($properties); } else { $this->update($properties); } }
    private function needNew(): void { if (!$this->isNew()) { throw new \Yiisoft\Db\Exception\InvalidCallException('The record is not new and cannot be inserted.'); } }
    /** Names, and names with their new values. */
    private function names(?array $properties): ?array
    {
        if ($properties === null) {
            return null;
        }
        $names = [];
        foreach ($properties as $name => $value) {
            if (is_string($name)) { $this->set($name, $value); $names[] = $name; } else { $names[] = $value; }
        }
        return $names;
    }
    public function insert(?array $properties = null): void
    {
        $this->needNew();
        $values = $this->newValues($this->names($properties));
        $this->inserted($values, $this->db()->createCommand()->insertReturningPks($this->tableName(), $values));
    }
    private function inserted(array $values, array $keys): void { foreach ($keys as $name => $value) { $this->put_($name, $this->toPhp($name, $value)); $values[$name] = $this->get($name); } $this->old_ = $values; }
    public function upsert(?array $insertProperties = null, array|bool $updateProperties = true): void
    {
        $this->needNew();
        $values = $this->newValues($this->names($insertProperties));
        $this->db()->createCommand()->upsert($this->tableName(), $values, $updateProperties)->execute();
        \TlaPhp\note('After upsert() the record keeps the values it had: what the database made of them is not read.');
        $this->old_ = $values;
    }
    private function lock(array &$condition): ?string
    {
        if (!$this instanceof OptimisticLockInterface) {
            return null;
        }
        $name = $this->optimisticLockPropertyName();
        $condition[$name] = $this->get($name);
        return $name;
    }
    public function update(?array $properties = null): int
    {
        if ($this->isNew()) {
            throw new \Yiisoft\Db\Exception\InvalidCallException('The record is new and cannot be updated.');
        }
        $values = $this->newValues($this->names($properties));
        if ($values === []) {
            return 0;
        }
        $condition = $this->primaryKeyOldValues();
        $lock = $this->lock($condition);
        if ($lock !== null) {
            $values[$lock] = $this->get($lock) + 1;
        }
        $rows = $this->updateAll($values, $condition);
        if ($lock !== null && $rows === 0) {
            throw new OptimisticLockException('The object being updated is outdated.');
        }
        if ($lock !== null) {
            $this->put_($lock, $values[$lock]);
        }
        $this->old_ = [...$this->old_, ...$values];
        return $rows;
    }
    /** A new record is deleted by its old key, which is NULL: nothing. */
    public function delete(): int
    {
        $condition = $this->primaryKeyOldValues();
        $lock = $this->lock($condition);
        $rows = $this->deleteAll($condition);
        if ($lock !== null && $rows === 0) {
            throw new OptimisticLockException('The object being deleted is outdated.');
        }
        $this->old_ = null;
        return $rows;
    }

    // Relations

    public function hasOne($modelClass, array $link) { return $this->createQuery($modelClass)->relation_($link, false, $this); }
    public function hasMany($modelClass, array $link) { return $this->createQuery($modelClass)->relation_($link, true, $this); }
    public function relationQuery(string $name): ActiveQueryInterface { throw new \InvalidArgumentException($this::class . " has no relation named \"{$name}\"."); }
    public function relation(string $name): array|ActiveRecordInterface|null
    {
        if (!array_key_exists($name, $this->related_)) {
            $query = $this->relationQuery($name);
            $this->related_[$name] = $query->isMultiple_() ? $query->all() : $query->one();
        }
        return $this->related_[$name];
    }
    public function populateRelation(string $name, $records): void { $this->related_[$name] = $records; }
    public function isRelationPopulated(string $name): bool { return array_key_exists($name, $this->related_); }
    public function relatedRecords(): array { return $this->related_; }
    public function resetRelation(string $name): void { unset($this->related_[$name]); }
    public function link(string $relationName, $linkModel, array $extraColumns = []): void
    {
        $relation = $this->relationQuery($relationName);
        [$via, $link] = [$relation->getVia_(), $relation->getLink_()];
        if ($via !== null) {
            if ($this->isNew() || $linkModel->isNew()) {
                throw new \Yiisoft\Db\Exception\InvalidCallException('Unable to link models: the models being linked cannot be newly created.');
            }
            $columns = $extraColumns;
            foreach ((is_array($via) ? $via[1] : $via)->getLink_() as $own => $column) { $columns[$own] = $this->get($column); }
            foreach ($link as $column => $own) { $columns[$own] = $linkModel->get($column); }
            if (is_array($via)) {
                $between = $via[1]->getModel();
                $between->populateProperties($columns);
                $between->insert();
            } else {
                $this->db()->createCommand()->insert($via->statement_()['from'][0], $columns)->execute();
            }
        } elseif (array_keys($link) === $linkModel->primaryKey() && !$linkModel->isNew()) {
            foreach ($link as $theirs => $own) { $this->set($own, $linkModel->get($theirs)); }
            $this->save();
        } elseif (!$this->isNew()) {
            foreach ($link as $theirs => $own) { $linkModel->set($theirs, $this->get($own)); }
            $linkModel->save();
        } else {
            throw new \Yiisoft\Db\Exception\InvalidCallException('Unable to link models: at most one model can be newly created.');
        }
        if (!$relation->isMultiple_()) { $this->related_[$relationName] = $linkModel; } elseif (isset($this->related_[$relationName])) { $this->related_[$relationName][] = $linkModel; }
    }
    public function unlink(string $relationName, $linkedModel, bool $delete = false): void { \TlaPhp\unsupported('unlink() is not modelled'); }
    public function unlinkAll(string $relationName, bool $delete = false): void { \TlaPhp\unsupported('unlinkAll() is not modelled'); }
}
class ActiveRecord extends AbstractActiveRecord {}
}

namespace Yiisoft\ActiveRecord\Trait {
/** Allows private properties, which are read here anyway. */
trait PrivatePropertiesTrait {}
/** Keeps the values in one place, with relations read by `get...Query()` or relationQuery(). */
trait MagicPropertiesTrait
{
    private array $magic_ = [];
    protected function valueOf_(string $name): array { return array_key_exists($name, $this->magic_) ? [$this->magic_[$name]] : []; }
    protected function put_(string $name, mixed $value): void { $this->magic_[$name] = $value; }
    public function set(string $propertyName, mixed $value): void { if (!$this->hasProperty($propertyName)) { throw new \InvalidArgumentException($this::class . " has no property named \"{$propertyName}\"."); } $this->put_($propertyName, $value); }
    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->magic_) || $this->hasProperty($name)) {
            return $this->magic_[$name] ?? null;
        }
        if (method_exists($this, "get{$name}")) {
            return $this->{"get{$name}"}();
        }
        if ($this->isRelationPopulated($name) || method_exists($this, "get{$name}Query")) {
            return $this->relation($name);
        }
        throw new \Yiisoft\ActiveRecord\UnknownPropertyException('Getting unknown property: ' . $this::class . "::{$name}");
    }
    public function __set(string $name, mixed $value): void
    {
        if ($this->hasProperty($name)) {
            $this->magic_[$name] = $value;
        } elseif (method_exists($this, "set{$name}")) {
            $this->{"set{$name}"}($value);
        } else {
            throw new \Yiisoft\ActiveRecord\UnknownPropertyException('Setting unknown property: ' . $this::class . "::{$name}");
        }
    }
    public function __isset(string $name): bool { return isset($this->magic_[$name]) || (!$this->hasProperty($name) && method_exists($this, "get{$name}Query") && $this->relation($name) !== null); }
    public function __unset(string $name): void { unset($this->magic_[$name]); }
}
trait MagicRelationsTrait { public function relationQuery(string $name): \Yiisoft\ActiveRecord\ActiveQueryInterface { return method_exists($this, "get{$name}Query") ? $this->{"get{$name}Query"}() : parent::relationQuery($name); } }
trait RepositoryTrait
{
    public static function find($condition = null, array $params = []) { return $condition === null ? static::query() : static::query()->where($condition, $params); }
    public static function findAll($condition = null, array $params = []): array { return static::find($condition, $params)->all(); }
    public static function findAllOrFail($condition = null, array $params = []): array { $found = static::findAll($condition, $params); return $found === [] ? throw new \Yiisoft\ActiveRecord\NotFoundException('No records found.') : $found; }
    public static function findByPk($values) { return static::query()->findByPk($values); }
    public static function findByPkOrFail($values) { return static::findByPk($values) ?? throw new \Yiisoft\ActiveRecord\NotFoundException('No records found.'); }
    public static function findBySql(string $sql, array $params = []) { return static::query()->setSql_($sql, $params); }
    public static function findOne($condition = null, array $params = []) { return static::find($condition, $params)->one(); }
    public static function findOneOrFail($condition = null, array $params = []) { return static::findOne($condition, $params) ?? throw new \Yiisoft\ActiveRecord\NotFoundException('No records found.'); }
}
trait CustomTableNameTrait { private string $tableName_ = ''; public function withTableName(string $tableName): static { $new = clone $this; $new->tableName_ = $tableName; return $new; } public function tableName(): string { return $this->tableName_ === '' ? parent::tableName() : $this->tableName_; } }
trait CustomConnectionTrait { private $connection_ = null; public function withDb($db): static { $new = clone $this; $new->connection_ = $db; return $new; } public function db(): \Yiisoft\Db\Connection\ConnectionInterface { return $this->connection_ ?? parent::db(); } }
}

namespace Yiisoft\Db\Constant {
class IndexType { const UNIQUE = 'UNIQUE'; const BTREE = 'BTREE'; const HASH = 'HASH'; }
class ReferentialAction { const CASCADE = 'CASCADE'; const SET_NULL = 'SET NULL'; const RESTRICT = 'RESTRICT'; const NO_ACTION = 'NO ACTION'; const SET_DEFAULT = 'SET DEFAULT'; }
}
namespace Yiisoft\Db\Schema\Column {
interface ColumnInterface {}
class ModelledColumn extends \TlaPhp\Yii\Column implements ColumnInterface {}
class ColumnBuilder
{
    public static function primaryKey(bool $autoIncrement = true) { return new ModelledColumn('primarykey'); }
    public static function smallPrimaryKey(bool $autoIncrement = true) { return new ModelledColumn('smallprimarykey'); }
    public static function bigPrimaryKey(bool $autoIncrement = true) { return new ModelledColumn('bigprimarykey'); }
    public static function uuidPrimaryKey(bool $autoIncrement = false) { return new ModelledColumn('uuidprimarykey'); }
    public static function boolean() { return new ModelledColumn('boolean'); }
    public static function tinyint(?int $size = null) { return new ModelledColumn('tinyint'); }
    public static function smallint(?int $size = null) { return new ModelledColumn('smallint'); }
    public static function integer(?int $size = null) { return new ModelledColumn('integer'); }
    public static function bigint(?int $size = null) { return new ModelledColumn('bigint'); }
    public static function float(?int $size = null, ?int $scale = null) { return new ModelledColumn('float'); }
    public static function double(?int $size = null, ?int $scale = null) { return new ModelledColumn('double'); }
    public static function decimal(?int $size = 10, ?int $scale = 0) { return new ModelledColumn('decimal', $scale ?? 0, $size); }
    public static function money(?int $size = 19, ?int $scale = 4) { return new ModelledColumn('money', $scale ?? 4, $size ?? 19); }
    public static function char(?int $size = 1) { return new ModelledColumn('char', 0, $size); }
    public static function string(?int $size = 255) { return new ModelledColumn('string', 0, $size); }
    public static function text(?int $size = null) { return new ModelledColumn('text'); }
    public static function uuid() { return new ModelledColumn('uuid'); }
    public static function timestamp(?int $size = 0) { return new ModelledColumn('timestamp'); }
    public static function datetime(?int $size = 0) { return new ModelledColumn('datetime'); }
    public static function date() { return new ModelledColumn('date'); }
    public static function json() { return new ModelledColumn('json'); }
}
}
namespace Yiisoft\Db\Migration {
interface MigrationInterface {}
interface RevertibleMigrationInterface extends MigrationInterface {}
interface TransactionalMigrationInterface {}
class MigrationBuilder
{
    const NOT_MODELLED = ['dropTable', 'dropColumn', 'renameTable', 'renameColumn', 'truncateTable', 'dropIndex', 'dropForeignKey', 'dropPrimaryKey', 'execute', 'createView'];
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function getDb() { return $this->db; }
    public function columnBuilder() { return new \Yiisoft\Db\Schema\Column\ColumnBuilder(); }
    public function createTable(string $table, array $columns, ?string $options = null): void { \TlaPhp\Yii\Tables::create($table, $columns); }
    public function addColumn(string $table, string $column, $type): void { \TlaPhp\Yii\Tables::change($table, [$column => $type]); }
    public function alterColumn(string $table, string $column, $type): void { \TlaPhp\Yii\Tables::change($table, [$column => $type]); }
    public function addPrimaryKey(string $table, string $name, $columns): void { \TlaPhp\Yii\Tables::key($table, \TlaPhp\Yii\Tables::list($columns)); }
    public function createIndex(string $table, string $name, $columns, ?string $indexType = null, ?string $indexMethod = null): void { if (strtoupper((string) $indexType) === 'UNIQUE') { \TlaPhp\Yii\Tables::change($table, [], [\TlaPhp\Yii\Tables::list($columns)]); } }
    public function addForeignKey(string $table, string $name, $columns, string $referenceTable, $referenceColumns, ?string $delete = null, ?string $update = null): void { \TlaPhp\Yii\Tables::change($table, [], [], [\TlaPhp\Yii\Tables::foreign($columns, $referenceTable, $referenceColumns, $delete)]); }
    public function addCommentOnColumn(string $table, string $column, string $comment): void {}
    public function addCommentOnTable(string $table, string $comment): void {}
    public function insert(string $table, array $columns): void { $this->db->createCommand()->insert($table, $columns)->execute(); }
    public function batchInsert(string $table, array $columns, iterable $rows): void { $this->db->createCommand()->insertBatch($table, $rows, $columns)->execute(); }
}
class ModelledMigrations
{
    public static function run(): void
    {
        foreach (['migrations', 'src/Migration', 'src/Migrations'] as $directory) {
            foreach (\TlaPhp\migrations($directory) as $migration) {
                $problem = \TlaPhp\attempt(fn () => $migration->up(new MigrationBuilder(\Yiisoft\Db\Connection\ConnectionProvider::get())), true);
                if ($problem !== null) {
                    \TlaPhp\note("WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: {$problem}");
                }
            }
        }
    }
}
}

namespace Yiisoft\Mutex\Exception { final class MutexLockedException extends \RuntimeException {} final class MutexReleaseException extends \RuntimeException {} }
namespace Yiisoft\Mutex {
interface MutexInterface {}
interface MutexFactoryInterface { const MODELLED_BY = ModelledMutexFactory::class; }
/**
 * Free again when it is released, or when its process ends or dies. Only one in Redis runs out, after 30 seconds. The lock of a
 * process is by the name of the mutex, not by the object: any object of that name releases it. So does an object of that
 * name that is destroyed, also one that did not get the mutex (Mutex::__destruct).
 */
class ModelledMutex implements MutexInterface
{
    private string $name;
    private int $retryDelay = 50;
    public function __construct(string $name) { $this->name = $name; }
    /** What this process has now: the token of each mutex, by name. */
    private static array $held = [];
    public function __destruct() { $this->free_('an object of its name is destroyed'); }
    public function withRetryDelay(int $retryDelay): static
    {
        if ($retryDelay < 1) {
            throw new \InvalidArgumentException("Retry delay value must be a positive number greater than zero, \"{$retryDelay}\" is received.");
        }
        $new = clone $this;
        $new->retryDelay = $retryDelay;
        return $new;
    }
    public function acquire(int $timeout = 0): bool
    {
        if (isset(self::$held[$this->name])) {
            return false;
        }
        $token = \TlaPhp\token();
        $seconds = \TlaPhp\version_of('yiisoft/mutex-redis') === null ? 0 : 30;
        $isTaken = \TlaPhp\op('lock_get', "mutex {$this->name}", $token, $seconds, $seconds === 0);
        if (!$isTaken && $timeout > 0) {
            $isTaken = \TlaPhp\op('lock_block', "mutex {$this->name}", $token, $seconds, null, null, $seconds === 0);
            if (!$isTaken) {
                \TlaPhp\note('A wait for a mutex may time out: whoever has the mutex may be slow.');
            }
        }
        if ($isTaken) {
            self::$held[$this->name] = $token;
        }
        return $isTaken;
    }
    public function release(): void { $this->free_(); }
    private function free_(string $why = ''): void
    {
        $token = self::$held[$this->name] ?? null;
        if ($token !== null) {
            \TlaPhp\op('lock_release', "mutex {$this->name}", $token, $why);
            unset(self::$held[$this->name]);
        }
    }
}
class ModelledMutexFactory implements MutexFactoryInterface
{
    const IS_SHARED = true;
    public function create(string $name): MutexInterface { return new ModelledMutex($name); }
    public function createAndAcquire(string $name, int $timeout = 0): MutexInterface { $mutex = $this->create($name); return $mutex->acquire($timeout) ? $mutex : throw new Exception\MutexLockedException("Unable to acquire the \"{$name}\" mutex."); }
}
class SimpleMutex
{
    private $factory;
    private array $taken = [];
    public function __construct(MutexFactoryInterface $mutexFactory) { $this->factory = $mutexFactory; }
    public function acquire(string $name, int $timeout = 0): bool { $mutex = $this->factory->create($name); if (!$mutex->acquire($timeout)) { return false; } $this->taken[$name] = $mutex; return true; }
    public function release(string $name): void { if (isset($this->taken[$name])) { $this->taken[$name]->release(); unset($this->taken[$name]); } }
}
class Synchronizer
{
    private $factory;
    public function __construct(MutexFactoryInterface $mutexFactory) { $this->factory = $mutexFactory; }
    public function execute(string $name, callable $callback, int $timeout = 0): mixed { $mutex = $this->factory->createAndAcquire($name, $timeout); try { return $callback(); } finally { $mutex->release(); } }
}
}

namespace Yiisoft\Cache {
interface CacheInterface { const MODELLED_BY = Cache::class; }
/** The PSR-16 face of the cache: the handler's, except that has() is a get() that gives something, so a null that was set is not there. Dependencies are not modelled. */
final class DependencyAwareCache implements \Psr\SimpleCache\CacheInterface
{
    public function __construct(private readonly \Psr\SimpleCache\CacheInterface $handler) {}
    public function get(string $key, mixed $default = null): mixed { return $this->handler->get($key, $default); }
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool { return $this->handler->set($key, $value, $ttl); }
    public function delete(string $key): bool { return $this->handler->delete($key); }
    public function clear(): bool { return $this->handler->clear(); }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { return $this->handler->getMultiple($keys, $default); }
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool { return $this->handler->setMultiple($values, $ttl); }
    public function deleteMultiple(iterable $keys): bool { return $this->handler->deleteMultiple($keys); }
    public function has(string $key): bool { return $this->get($key) !== null; }
    public function getRaw(string $key): mixed { return $this->handler->get($key); }
}
class Cache implements CacheInterface
{
    const IS_SHARED = true;
    private $handler;
    private DependencyAwareCache $psr;
    private int|\DateInterval|null $defaultTtl;
    public function __construct(\Psr\SimpleCache\CacheInterface $handler, int|\DateInterval|null $defaultTtl = null) { [$this->handler, $this->defaultTtl, $this->psr] = [$handler, $defaultTtl, new DependencyAwareCache($handler)]; }
    public function psr(): \Psr\SimpleCache\CacheInterface { return $this->psr; }
    /** A key of text or a number is kept, unless it has one of `{}()/\@:` or is not 1 to 64 bytes long: then it is its md5. */
    private static function normalize(mixed $key): string
    {
        if (is_string($key) || is_int($key)) {
            $key = (string) $key;
            return strpbrk($key, '{}()/\@:') !== false || strlen($key) < 1 || strlen($key) > 64 ? md5($key) : $key;
        }
        return md5(json_encode($key));
    }
    /** Reads, computes and writes in separate steps. What the callback gives is a miss when it is null. */
    public function getOrSet(mixed $key, callable $callable, int|\DateInterval|null $ttl = null, $dependency = null, float $beta = 1.0): mixed
    {
        if ($dependency !== null) {
            \TlaPhp\unsupported('Dependencies of the cache are not modelled');
        }
        $key = self::normalize($key);
        $kept = $this->handler->get($key);
        if ($kept !== null) {
            return $kept;
        }
        $value = $callable($this->psr);
        $this->psr->set($key, $value, $ttl ?? $this->defaultTtl);
        return $value;
    }
    public function remove(mixed $key): void { $this->psr->delete(self::normalize($key)); }
}
}

namespace Yiisoft\Http { class Status { const OK = 200; const CREATED = 201; const ACCEPTED = 202; const NO_CONTENT = 204; const FOUND = 302; const SEE_OTHER = 303; const BAD_REQUEST = 400; const UNAUTHORIZED = 401; const FORBIDDEN = 403; const NOT_FOUND = 404; const CONFLICT = 409; const UNPROCESSABLE_ENTITY = 422; const TOO_MANY_REQUESTS = 429; const INTERNAL_SERVER_ERROR = 500; const SERVICE_UNAVAILABLE = 503; } }
namespace Yiisoft\DataResponse { interface DataResponseFactoryInterface { const MODELLED_BY = DataResponseFactory::class; } class DataResponseFactory implements DataResponseFactoryInterface { public function createResponse($data = null, int $code = 200, string $reasonPhrase = ''): DataResponse { return new DataResponse($data, $code); } } class DataResponse extends \Psr\Http\Message\ModelledResponse { private $data; public function __construct($data, int $code) { $this->data = $data; parent::__construct($code); } public function getData(): mixed { return $this->data; } } }
