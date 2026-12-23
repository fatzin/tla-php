<?php

declare(strict_types=1);

// laminas-db and the parts of laminas-servicemanager that services see, as the interpreter
// of `tla php` runs them. Parts follow their code: see THIRD-PARTY.md.
// What is not here is an error, never ignored. This file is read, never executed.

namespace Laminas\Db\Exception {
interface ExceptionInterface extends \Throwable {}
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface {}
class RuntimeException extends \RuntimeException implements ExceptionInterface {}
class UnexpectedValueException extends \UnexpectedValueException implements ExceptionInterface {}
}
namespace Laminas\Db\Adapter\Exception {
interface ExceptionInterface extends \Laminas\Db\Exception\ExceptionInterface {}
class InvalidArgumentException extends \Laminas\Db\Exception\InvalidArgumentException implements ExceptionInterface {}
class RuntimeException extends \Laminas\Db\Exception\RuntimeException implements ExceptionInterface {}
class UnexpectedValueException extends \Laminas\Db\Exception\UnexpectedValueException implements ExceptionInterface {}
class InvalidQueryException extends UnexpectedValueException {}
}
namespace Laminas\Db\Sql\Exception {
interface ExceptionInterface extends \Laminas\Db\Exception\ExceptionInterface {}
class InvalidArgumentException extends \Laminas\Db\Exception\InvalidArgumentException implements ExceptionInterface {}
class RuntimeException extends \Laminas\Db\Exception\RuntimeException implements ExceptionInterface {}
}
namespace Laminas\Db\ResultSet\Exception {
interface ExceptionInterface extends \Laminas\Db\Exception\ExceptionInterface {}
class InvalidArgumentException extends \Laminas\Db\Exception\InvalidArgumentException implements ExceptionInterface {}
class RuntimeException extends \Laminas\Db\Exception\RuntimeException implements ExceptionInterface {}
}
namespace Laminas\Db\TableGateway\Exception { class RuntimeException extends \Laminas\Db\Exception\RuntimeException {} }

namespace Laminas\Db\Adapter {

interface AdapterInterface { const MODELLED_BY = Adapter::class; }
class ParameterContainer { private array $data; public function __construct(array $data = []) { $this->data = $data; } public function getNamedArray(): array { return $this->data; } public function getPositionalArray(): array { return array_values($this->data); } }

class Adapter implements AdapterInterface
{
    const IS_SHARED = true;
    const QUERY_MODE_EXECUTE = 'execute';
    const QUERY_MODE_PREPARE = 'prepare';
    private Driver\ModelledDriver $driver_;
    private $queryResultSetPrototype_;
    /** Of the configuration of the connection only MYSQL_ATTR_FOUND_ROWS matters: there is one database. */
    public function __construct($driver = null, $platform = null, $queryResultPrototype = null, $profiler = null)
    {
        $this->driver_ = new Driver\ModelledDriver(is_array($driver) ? ($driver['driver_options'] ?? $driver['options'] ?? [])[\PDO::MYSQL_ATTR_FOUND_ROWS] ?? false : false);
        $this->queryResultSetPrototype_ = $queryResultPrototype ?? new \Laminas\Db\ResultSet\ResultSet();
    }
    public function getDriver() { return $this->driver_; }
    public function getPlatform() { return \TlaPhp\Php\Db::isPostgres() ? new Platform\Postgresql() : new Platform\Mysql(); }
    public function getQueryResultSetPrototype() { return $this->queryResultSetPrototype_; }
    public function getCurrentSchema() { return 'app'; }
    public function createStatement($initialSql = null, $initialParameters = null) { return new Driver\ModelledStatement($this->driver_, $initialSql ?? '', self::list_($initialParameters)); }
    public static function list_($parameters): array { return $parameters instanceof ParameterContainer ? $parameters->getNamedArray() : ($parameters ?? []); }
    public function query($sql, $parametersOrQueryMode = self::QUERY_MODE_PREPARE, $resultPrototype = null)
    {
        if (is_string($parametersOrQueryMode) && in_array($parametersOrQueryMode, [self::QUERY_MODE_PREPARE, self::QUERY_MODE_EXECUTE])) {
            [$mode, $parameters] = [$parametersOrQueryMode, null];
        } elseif (is_array($parametersOrQueryMode) || $parametersOrQueryMode instanceof ParameterContainer) {
            [$mode, $parameters] = [self::QUERY_MODE_PREPARE, $parametersOrQueryMode];
        } else {
            throw new Exception\InvalidArgumentException('Parameter 2 to this method must be a flag, an array, or ParameterContainer');
        }
        if ($mode === self::QUERY_MODE_PREPARE) {
            $statement = $this->createStatement($sql);
            if ($parameters === null) {
                return $statement;
            }
            $result = $statement->execute($parameters);
        } else {
            $result = $this->driver_->getConnection()->execute($sql);
        }
        return $result->isQueryResult() ? (clone ($resultPrototype ?? $this->queryResultSetPrototype_))->initialize($result) : $result;
    }
}
}
namespace Laminas\Db\Adapter\Platform {
class Mysql
{
    public function getName() { return 'MySQL'; }
    public function quoteIdentifier($identifier) { return \TlaPhp\Php\Db::quoteName($identifier); }
    /** As PDO::quote() does through the connection. */
    public function quoteValue($value) { return \TlaPhp\Php\Db::quote((string) $value); }
}
class Postgresql extends Mysql
{
    public function getName() { return 'PostgreSQL'; }
}
}

namespace Laminas\Db\Adapter\Driver {
interface ConnectionInterface {}
interface StatementInterface {}
interface ResultInterface extends \Countable, \Iterator {}

class ModelledDriver
{
    private ModelledConnection $connection;
    /** What the connection answers for lastInsertId(): the id of the last statement that made one, 0 after any other that worked. */
    public $lastId = 0;
    private bool $countsFound;
    public function __construct($countsFound = false) { $this->connection = new ModelledConnection($this); $this->countsFound = (bool) $countsFound; }
    public function getConnection() { return $this->connection; }
    public function getLastGeneratedValue($name = null) { return (string) $this->lastId; }
    public function getDatabasePlatformName() { return \TlaPhp\Php\Db::isPostgres() ? 'Postgresql' : 'Mysql'; }
    /** A statement: the errors are those of PDO, inside an InvalidQueryException. */
    public function run(string $operation, mixed ...$arguments): ModelledResult { return $this->perform_(false, $operation, $arguments); }
    /** A query of the connection: the errors are those of PDO. */
    public function runRaw(string $operation, mixed ...$arguments): ModelledResult { return $this->perform_(true, $operation, $arguments); }
    private function perform_(bool $isRaw, string $operation, array $arguments): ModelledResult
    {
        $this->connection->connect();
        $result = \TlaPhp\Php\Db::perform(function ($error) use ($isRaw) {
            [$code, $text] = [$error->errno, $error->text];
            $previous = new \PDOException($error->getMessage());
            \TlaPhp\write_property($previous, 'code', $error->sqlState);
            $previous->errorInfo = [$error->sqlState, $code, $text];
            return $isRaw ? $previous : new \Laminas\Db\Adapter\Exception\InvalidQueryException("Statement could not be executed ({$error->sqlState} - {$code} - {$text})", 0, $previous);
        }, $operation, ...($this->countsFound ? \TlaPhp\Php\Db::countingFound($operation, $arguments) : $arguments));
        if (is_array($result) && isset($result['ids'])) {
            $this->lastId = \TlaPhp\Php\Db::lastId($result['ids']);
            if (isset($result['rows'])) {
                return new ModelledResult($result['rows'], $result['count'], $this->lastId, [$operation, ...$arguments]);
            }
            return new ModelledResult(null, $result['count'], $this->lastId);
        }
        $this->lastId = 0;
        return is_array($result) ? new ModelledResult($result, count($result), 0, [$operation, ...$arguments]) : new ModelledResult(null, (int) $result, 0);
    }
}
/** Transactions inside another are only counted: the outermost commit is the one that counts. The connection opens at its first use. */
class ModelledConnection implements ConnectionInterface
{
    private ModelledDriver $driver;
    private int $level = 0;
    private bool $isConnected = false;
    public function __construct($driver) { $this->driver = $driver; }
    public function connect() { $this->isConnected = true; return $this; }
    public function isConnected() { return $this->isConnected; }
    public function disconnect() { $this->isConnected = false; return $this; }
    public function inTransaction() { return $this->level > 0; }
    public function beginTransaction() { $this->connect(); if ($this->level === 0) { $this->driver->run('begin'); } $this->level++; return $this; }
    public function commit()
    {
        $this->connect();
        if ($this->level === 0) {
            throw new \PDOException('There is no active transaction');
        }
        $this->level--;
        if ($this->level === 0) {
            $this->driver->run('commit');
        }
        return $this;
    }
    public function rollback()
    {
        if (!$this->isConnected) {
            throw new \Laminas\Db\Adapter\Exception\RuntimeException('Must be connected before you can rollback');
        }
        if ($this->level === 0) {
            throw new \Laminas\Db\Adapter\Exception\RuntimeException('Must call beginTransaction() before you can rollback');
        }
        $this->level = 0;
        $this->driver->run('rollback');
        return $this;
    }
    public function execute($sql) { return $this->driver->runRaw('sql', $sql, []); }
    public function getLastGeneratedValue($name = null) { return $this->isConnected ? $this->driver->getLastGeneratedValue() : throw new \Error('Call to a member function lastInsertId() on null'); }
    public function getCurrentSchema() { return 'app'; }
}
class ModelledStatement implements StatementInterface
{
    private ModelledDriver $driver;
    private string $sql;
    private array $parameters;
    private ?array $statement;
    public function __construct($driver, string $sql, array $parameters, ?array $statement = null) { [$this->driver, $this->sql, $this->parameters, $this->statement] = [$driver, $sql, $parameters, $statement]; }
    public function getSql() { return $this->statement === null ? $this->sql : \TlaPhp\unsupported('The SQL of a statement built with objects is not modelled'); }
    public function setSql($sql) { $this->sql = $sql; return $this; }
    public function prepare($sql = null) { $this->sql = $sql ?? $this->sql; return $this; }
    public function execute($parameters = null)
    {
        if ($this->statement !== null) {
            return $this->driver->run('statement', $this->statement);
        }
        return $this->driver->run('sql', $this->sql, array_map(\Laminas\Db\Sql\ModelledValue::plain(...), $parameters === null ? $this->parameters : \Laminas\Db\Adapter\Adapter::list_($parameters)));
    }
}
/** The result of PDO: its rows can be read once, and only forwards. */
class ModelledResult implements ResultInterface
{
    private array $rows;
    private bool $isQuery;
    private int $count;
    private $id;
    private array $query_;
    private bool $isComplete = false;
    private $data = null;
    private int $at = -1;
    public function __construct(?array $rows, int $count, $id, array $query = [])
    {
        [$this->rows, $this->isQuery, $this->count, $this->id] = [$rows ?? [], $rows !== null, $count, $id];
        $this->query_ = $query;
    }
    private function fetch() { return $this->rows === [] ? false : array_shift($this->rows); }
    public function isBuffered() { return false; }
    public function isQueryResult() { return $this->isQuery; }
    public function getAffectedRows() { return $this->count; }
    public function getGeneratedValue() { return (string) $this->id; }
    public function getFieldCount() { return $this->query_ === [] ? 0 : count(\TlaPhp\Php\Db::columnsOf(...$this->query_)); }
    public function count(): int { return $this->count; }
    public function current(): mixed
    {
        if (!$this->isComplete) {
            [$this->data, $this->isComplete] = [$this->fetch(), true];
        }
        return $this->data;
    }
    public function next(): void { [$this->data, $this->isComplete] = [$this->fetch(), true]; $this->at++; }
    public function key(): mixed { return $this->at; }
    public function rewind(): void
    {
        if ($this->at > 0) {
            throw new \Laminas\Db\Adapter\Exception\RuntimeException('This result is a forward only result set, calling rewind() after moving forward is not supported');
        }
        if (!$this->isComplete) {
            [$this->data, $this->isComplete] = [$this->fetch(), true];
        }
        $this->at = 0;
    }
    public function valid(): bool { return $this->data !== false; }
}
}

namespace Laminas\Db\ResultSet {
interface ResultSetInterface extends \Traversable, \Countable {}
/** As in laminas-db, down to when a result can be read again: only a buffered one, or one that nobody has moved. */
abstract class AbstractResultSet implements \Iterator, ResultSetInterface
{
    protected $buffer;
    protected $count;
    protected $dataSource;
    protected $fieldCount;
    protected $position = 0;
    public function initialize($dataSource)
    {
        if (is_array($this->buffer)) {
            $this->buffer = [];
        }
        if ($dataSource instanceof \Laminas\Db\Adapter\Driver\ResultInterface) {
            $this->fieldCount = null;
            $this->dataSource = $dataSource;
            if ($dataSource->isBuffered()) {
                $this->buffer = -1;
            }
            if (is_array($this->buffer)) {
                $this->dataSource->rewind();
            }
            return $this;
        }
        if (is_array($dataSource)) {
            $first = current($dataSource);
            reset($dataSource);
            $this->fieldCount = $first === false ? 0 : count($first);
            $this->dataSource = new \ArrayIterator($dataSource);
            $this->buffer = -1;
        } elseif ($dataSource instanceof \IteratorAggregate) {
            $this->dataSource = $dataSource->getIterator();
        } elseif ($dataSource instanceof \Iterator) {
            $this->dataSource = $dataSource;
        } else {
            throw new Exception\InvalidArgumentException('DataSource provided is not an array, nor does it implement Iterator or IteratorAggregate');
        }
        return $this;
    }
    public function buffer()
    {
        if ($this->buffer === -2) {
            throw new Exception\RuntimeException('Buffering must be enabled before iteration is started');
        } elseif ($this->buffer === null) {
            $this->buffer = [];
            if ($this->dataSource instanceof \Laminas\Db\Adapter\Driver\ResultInterface) {
                $this->dataSource->rewind();
            }
        }
        return $this;
    }
    public function isBuffered() { return $this->buffer === -1 || is_array($this->buffer); }
    public function getDataSource() { return $this->dataSource; }
    /** The columns of the result: as the first row has them, when the result is read. */
    public function getFieldCount()
    {
        if ($this->fieldCount !== null) {
            return $this->fieldCount;
        }
        if ($this->dataSource === null) {
            return 0;
        }
        return $this->fieldCount = $this->dataSource instanceof \Laminas\Db\Adapter\Driver\ResultInterface ? $this->dataSource->getFieldCount() : 0;
    }
    public function next(): void
    {
        if ($this->buffer === null) {
            $this->buffer = -2;
        }
        if (!is_array($this->buffer) || $this->position === $this->dataSource->key()) {
            $this->dataSource->next();
        }
        $this->position++;
    }
    public function key(): mixed { return $this->position; }
    public function current(): mixed
    {
        if ($this->buffer === -1) {
            return $this->dataSource->current();
        }
        if ($this->buffer === null) {
            $this->buffer = -2;
        } elseif (is_array($this->buffer) && isset($this->buffer[$this->position])) {
            return $this->buffer[$this->position];
        }
        $data = $this->dataSource->current();
        if (is_array($this->buffer)) {
            $this->buffer[$this->position] = $data;
        }
        return is_array($data) ? $data : null;
    }
    public function valid(): bool
    {
        if (is_array($this->buffer) && isset($this->buffer[$this->position])) {
            return true;
        }
        return $this->dataSource->valid();
    }
    public function rewind(): void
    {
        if (!is_array($this->buffer)) {
            $this->dataSource->rewind();
        }
        $this->position = 0;
    }
    public function count(): int
    {
        if ($this->count === null && $this->dataSource instanceof \Countable) {
            $this->count = count($this->dataSource);
        }
        return $this->count ?? 0;
    }
    public function toArray()
    {
        $return = [];
        foreach ($this as $row) {
            if (is_array($row)) {
                $return[] = $row;
                continue;
            }
            if (!is_object($row) || (!method_exists($row, 'toArray') && !method_exists($row, 'getArrayCopy'))) {
                throw new Exception\RuntimeException('Rows as part of this DataSource, with type ' . gettype($row) . ' cannot be cast to an array');
            }
            $return[] = method_exists($row, 'toArray') ? $row->toArray() : $row->getArrayCopy();
        }
        return $return;
    }
}
class ResultSet extends AbstractResultSet
{
    const TYPE_ARRAYOBJECT = 'arrayobject';
    const TYPE_ARRAY = 'array';
    private string $returnType = self::TYPE_ARRAYOBJECT;
    private $prototype = null;
    public function __construct($returnType = self::TYPE_ARRAYOBJECT, $arrayObjectPrototype = null)
    {
        $this->returnType = in_array($returnType, [self::TYPE_ARRAY, self::TYPE_ARRAYOBJECT], true) ? $returnType : self::TYPE_ARRAYOBJECT;
        if ($this->returnType === self::TYPE_ARRAYOBJECT && $arrayObjectPrototype) {
            $this->setArrayObjectPrototype($arrayObjectPrototype);
        }
    }
    public function setArrayObjectPrototype($arrayObjectPrototype)
    {
        if (!is_object($arrayObjectPrototype) || (!$arrayObjectPrototype instanceof \ArrayObject && !method_exists($arrayObjectPrototype, 'exchangeArray'))) {
            throw new Exception\InvalidArgumentException('Object must be of type ArrayObject, or at least implement exchangeArray');
        }
        $this->prototype = $arrayObjectPrototype;
        return $this;
    }
    public function getArrayObjectPrototype() { return $this->prototype ?? new ModelledRow([]); }
    public function getReturnType() { return $this->returnType; }
    public function current(): mixed
    {
        $data = parent::current();
        if ($this->returnType === self::TYPE_ARRAYOBJECT && is_array($data)) {
            if ($this->prototype === null) {
                return new ModelledRow($data);
            }
            $row = clone $this->prototype;
            $row->exchangeArray($data);
            return $row;
        }
        return $data;
    }
}
/** An ArrayObject whose items are properties too. */
class ModelledRow extends \ArrayObject { public function __get(string $name) { return $this->offsetExists($name) ? $this[$name] : (array_key_exists($name, $this->getArrayCopy()) ? null : \TlaPhp\halt("PHP only warns here: Undefined array key \"{$name}\"")); } public function __isset(string $name): bool { return $this->offsetExists($name); } public function __set(string $name, $value): void { $this[$name] = $value; } }
class HydratingResultSet extends AbstractResultSet
{
    protected $hydrator;
    protected $objectPrototype;
    public function __construct($hydrator = null, $objectPrototype = null) { [$this->hydrator, $this->objectPrototype] = [$hydrator ?? new \Laminas\Hydrator\ArraySerializableHydrator(), $objectPrototype ?? new ModelledRow([])]; }
    public function setObjectPrototype($objectPrototype)
    {
        if (!is_object($objectPrototype)) {
            throw new Exception\InvalidArgumentException('An object must be set as the object prototype, a ' . gettype($objectPrototype) . ' was provided.');
        }
        $this->objectPrototype = $objectPrototype;
        return $this;
    }
    public function getObjectPrototype() { return $this->objectPrototype; }
    public function setHydrator($hydrator) { $this->hydrator = $hydrator; return $this; }
    public function getHydrator() { return $this->hydrator; }
    public function current(): mixed
    {
        if ($this->buffer === null) {
            $this->buffer = -2;
        } elseif (is_array($this->buffer) && isset($this->buffer[$this->position])) {
            return $this->buffer[$this->position];
        }
        $data = $this->dataSource->current();
        $current = is_array($data) ? $this->hydrator->hydrate($data, clone $this->objectPrototype) : null;
        if (is_array($this->buffer)) {
            $this->buffer[$this->position] = $current;
        }
        return $current;
    }
    public function toArray()
    {
        $rows = [];
        foreach ($this as $row) {
            $rows[] = $this->hydrator->extract($row);
        }
        return $rows;
    }
}
}

namespace Laminas\Hydrator {
interface HydratorInterface {}
/** Reads and writes the properties themselves, private ones too. */
class ReflectionHydrator implements HydratorInterface
{
    public function hydrate(array $data, object $object) { foreach (array_keys(\TlaPhp\properties($object::class)) as $name) { if (array_key_exists($name, $data)) { \TlaPhp\write_property($object, $name, $data[$name]); } } return $object; }
    public function extract(object $object): array { $data = []; foreach (array_keys(\TlaPhp\properties($object::class)) as $name) { $data[$name] = \TlaPhp\read_property($object, $name); } return $data; }
}
class ObjectPropertyHydrator implements HydratorInterface { public function hydrate(array $data, object $object) { foreach ($data as $name => $value) { $object->{$name} = $value; } return $object; } public function extract(object $object): array { return get_object_vars($object); } }
class ArraySerializableHydrator implements HydratorInterface { public function hydrate(array $data, object $object) { if ($object instanceof \Laminas\Db\ResultSet\ModelledRow) { foreach ($data as $name => $value) { $object[$name] = $value; } return $object; } $object->exchangeArray($data); return $object; } public function extract(object $object): array { return $object->getArrayCopy(); } }
class ClassMethodsHydrator implements HydratorInterface
{
    private bool $underscores;
    public function __construct(bool $underscoreSeparatedKeys = true, bool $methodExistsCheck = false) { $this->underscores = $underscoreSeparatedKeys; }
    public function hydrate(array $data, object $object) { foreach ($data as $name => $value) { $method = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $name))); if (method_exists($object, $method)) { $object->{$method}($value); } } return $object; }
    public function extract(object $object): array
    {
        $data = [];
        foreach (get_class_methods($object) as $method) {
            if (preg_match('/^(get|is|has)([A-Z]\w*)$/', $method, $match) === 1 && \TlaPhp\method_info($object::class, $method)['params'] === 0) {
                $name = lcfirst($match[1] === 'get' ? $match[2] : $method);
                $data[$this->underscores ? strtolower(preg_replace('/(?<=[a-z\d])([A-Z])/', '_$1', $name)) : $name] = $object->{$method}();
            }
        }
        return $data;
    }
}
}

namespace Laminas\Db\Sql {

interface ExpressionInterface {}
interface SqlInterface {}

class ModelledValue
{
    public static function plain(mixed $value): mixed { return match (true) { is_bool($value) => (int) $value, $value instanceof \BackedEnum => $value->value, is_object($value) => (string) $value, default => $value }; }
    public static function node(mixed $value): array { return match (true) { $value instanceof Expression, $value instanceof Literal => $value->node_(), $value instanceof Select => ['sub', $value->statement_()], default => ['val', self::plain($value)] }; }
}
class Expression implements ExpressionInterface
{
    const TYPE_VALUE = 'value';
    const TYPE_IDENTIFIER = 'identifier';
    private string $expression;
    private array $parameters;
    public function __construct($expression = '', $parameters = null, array $types = []) { [$this->expression, $this->parameters] = [$expression, $parameters === null ? [] : (is_array($parameters) ? $parameters : [$parameters])]; }
    public function getExpression() { return $this->expression; }
    public function node_(): array { return \TlaPhp\Php\Db::parse($this->expression, array_map(ModelledValue::plain(...), $this->parameters)); }
}
class Literal implements ExpressionInterface { private string $literal; public function __construct($literal = '') { $this->literal = $literal; } public function node_(): array { return \TlaPhp\Php\Db::parse($this->literal); } }
class TableIdentifier { private string $table; public function __construct($table, $schema = null) { $this->table = $table; } public function getTable() { return $this->table; } }

/** Conditions: `$where->greaterThan('stock', 0)->nest()->...->unnest()`. */
class Where
{
    const OP_AND = 'AND';
    const OP_OR = 'OR';
    private array $tests = [];
    private string $next = 'and';
    private ?Where $parent = null;
    public function __construct(?array $predicates = null, $defaultCombination = 'AND') { $this->next = strtolower($defaultCombination); if ($predicates !== null) { $this->addPredicates($predicates); } }
    public function __get(string $name) { if (!in_array(strtolower($name), ['or', 'and', 'nest', 'unnest'], true)) { \TlaPhp\unsupported("The property {$name} of Where does not exist"); } if (strtolower($name) === 'nest') { return $this->nest(); } if (strtolower($name) === 'unnest') { return $this->unnest(); } $this->next = strtolower($name); return $this; }
    private function push(array $test): static { $this->tests[] = [$this->next, $test]; $this->next = 'and'; return $this; }
    /** `and` binds tighter than `or`, as in the SQL that is written. */
    public function node_(): ?array
    {
        $any = [];
        $all = null;
        foreach ($this->tests as [$operator, $test]) {
            $test = $test instanceof Where ? $test->node_() : $test;
            if ($operator === 'or' && $all !== null) {
                $any[] = $all;
                $all = $test;
            } else {
                $all = $all === null ? $test : ['and', $all, $test];
            }
        }
        return \TlaPhp\Php\Db::join('or', [...$any, $all]);
    }
    private static function side(mixed $value, bool $isColumn): array { return $isColumn && is_string($value) ? \TlaPhp\Php\Db::parse($value) : ModelledValue::node($value); }
    private function compare(string $operator, $left, $right, $leftType, $rightType): static { return $this->push(['op', $operator, self::side($left, $leftType === 'identifier'), self::side($right, $rightType === 'identifier')]); }
    public function equalTo($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('=', $left, $right, $leftType, $rightType); }
    public function notEqualTo($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('<>', $left, $right, $leftType, $rightType); }
    public function lessThan($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('<', $left, $right, $leftType, $rightType); }
    public function greaterThan($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('>', $left, $right, $leftType, $rightType); }
    public function lessThanOrEqualTo($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('<=', $left, $right, $leftType, $rightType); }
    public function greaterThanOrEqualTo($left, $right, $leftType = 'identifier', $rightType = 'value') { return $this->compare('>=', $left, $right, $leftType, $rightType); }
    public function like($identifier, $like) { return $this->push(['like', self::side($identifier, true), ModelledValue::node($like)]); }
    public function notLike($identifier, $notLike) { return $this->push(['not', ['like', self::side($identifier, true), ModelledValue::node($notLike)]]); }
    public function isNull($identifier) { return $this->push(['null', self::side($identifier, true)]); }
    public function isNotNull($identifier) { return $this->push(['not', ['null', self::side($identifier, true)]]); }
    /** An empty list is written `IN (NULL)`, which is never true; so is `NOT IN (NULL)`. */
    private static function among($identifier, $values): array { return ['in', self::side($identifier, true), $values instanceof Select ? $values->statement_() : ($values === [] ? [['val', null]] : array_map(ModelledValue::node(...), $values))]; }
    public function in($identifier, $valueSet = null) { return $this->push(self::among($identifier, $valueSet)); }
    public function notIn($identifier, $valueSet = null) { return $this->push(['not', self::among($identifier, $valueSet)]); }
    public function between($identifier, $minValue, $maxValue) { return $this->push(['and', ['op', '>=', self::side($identifier, true), ModelledValue::node($minValue)], ['op', '<=', self::side($identifier, true), ModelledValue::node($maxValue)]]); }
    public function expression($expression, $parameters = null) { return $this->push((new Expression($expression, $parameters))->node_()); }
    public function literal($literal) { return $this->push((new Literal($literal))->node_()); }
    public function nest() { $inner = new Where(); $inner->parent = $this; $this->tests[] = [$this->next, $inner]; $this->next = 'and'; return $inner; }
    public function unnest() { $parent = $this->parent ?? throw new \RuntimeException('Not nested'); $this->parent = null; return $parent; }
    public function addPredicate($predicate, $combination = null) { $this->next = strtolower($combination ?? $this->next); return $this->push($predicate instanceof Where ? $predicate->node_() : ModelledValue::node($predicate)); }
    /** The array and other forms that where() takes. */
    public function addPredicates($predicates, $combination = 'AND')
    {
        if ($predicates instanceof \Closure) {
            $predicates($this);
            return $this;
        }
        if (is_string($predicates)) {
            return $this->addPredicate(new Expression($predicates), $combination);
        }
        foreach ($predicates instanceof Where || $predicates instanceof ExpressionInterface ? [$predicates] : $predicates as $key => $value) {
            $this->next = strtolower($combination);
            if ($value instanceof Where || (is_int($key) && $value instanceof ExpressionInterface)) {
                $this->addPredicate($value);
            } elseif (is_int($key)) {
                $this->expression($value);
            } elseif (str_contains($key, '?')) {
                $this->expression($key, $value);
            } elseif ($value === null) {
                $this->isNull($key);
            } elseif (is_array($value)) {
                $this->in($key, $value);
            } else {
                $this->equalTo($key, $value);
            }
        }
        return $this;
    }
    public function count(): int { return count($this->tests); }
}
class Having extends Where {}

abstract class ModelledStatementSql implements SqlInterface
{
    protected Where $where;
    public function __clone() { $this->where = clone $this->where; }
    public function where($predicate, $combination = 'AND') { if ($predicate instanceof Where) { $this->where = $predicate; } else { $this->where->addPredicates($predicate, $combination); } return $this; }
    protected static function name(mixed $table): array { return match (true) { $table instanceof TableIdentifier => [$table->getTable(), $table->getTable()], is_array($table) => [is_string(reset($table)) ? reset($table) : \TlaPhp\unsupported('Selecting from a select is not modelled'), key($table)], default => [$table, $table] }; }
    public function __get(string $name) { return $name === 'where' ? $this->where : \TlaPhp\unsupported("The property {$name} is not modelled"); }
}
class Select extends ModelledStatementSql
{
    const NOT_MODELLED = ['combine', 'quantifier_', 'reset', 'getRawState'];
    const JOIN_INNER = 'inner'; const JOIN_LEFT = 'left'; const JOIN_RIGHT = 'right'; const JOIN_OUTER = 'outer'; const JOIN_FULL_OUTER = 'full outer'; const JOIN_LEFT_OUTER = 'left outer'; const JOIN_RIGHT_OUTER = 'right outer';
    const SQL_STAR = '*';
    const ORDER_ASCENDING = 'ASC'; const ORDER_DESCENDING = 'DESC';
    const QUANTIFIER_DISTINCT = 'DISTINCT';
    private $table;
    private ?array $columns = null;
    private bool $isPrefixed = true;
    private array $joins = [];
    private array $group = [];
    private Having $having;
    private array $order = [];
    private $limit = null;
    private $offset = null;
    private bool $isDistinct = false;
    public function __construct($table = null) { $this->table = $table; $this->where = new Where(); $this->having = new Having(); }
    public function from($table) { $this->table = $table; return $this; }
    public function quantifier($quantifier) { $this->isDistinct = $quantifier === self::QUANTIFIER_DISTINCT ? true : \TlaPhp\unsupported('This quantifier is not modelled'); return $this; }
    public function columns(array $columns, $prefixColumnsWithTable = true) { [$this->columns, $this->isPrefixed] = [$columns, $prefixColumnsWithTable]; return $this; }
    public function join($name, $on, $columns = '*', $type = self::JOIN_INNER)
    {
        $type = match ($type) { 'inner', 'left', 'right' => $type, 'left outer' => 'left', 'right outer' => 'right', default => \TlaPhp\unsupported("A {$type} join is not modelled") };
        $this->joins[] = [$type, self::name($name), $on instanceof Where ? $on->node_() : ModelledValue::node(is_string($on) ? new Expression($on) : $on), (array) $columns];
        return $this;
    }
    public function group($group) { foreach ((array) $group as $one) { $this->group[] = is_string($one) ? ['col', $one] : ModelledValue::node($one); } return $this; }
    public function having($predicate, $combination = 'AND') { $this->having->addPredicates($predicate, $combination); return $this; }
    public function order($order)
    {
        foreach (is_string($order) ? explode(',', $order) : (is_array($order) ? $order : [$order]) as $key => $one) {
            $this->order = [...$this->order, ...($one instanceof Expression ? [[$one->node_(), 'asc']] : \TlaPhp\sql('order', is_int($key) ? trim($one) : "{$key} {$one}", []))];
        }
        return $this;
    }
    public function limit($limit)
    {
        is_numeric($limit) || throw new \Laminas\Db\Sql\Exception\InvalidArgumentException('Laminas\Db\Sql\Select::limit expects parameter to be numeric, "' . (is_object($limit) ? $limit::class : gettype($limit)) . '" given');
        $this->limit = $limit;
        return $this;
    }
    public function offset($offset)
    {
        is_numeric($offset) || throw new \Laminas\Db\Sql\Exception\InvalidArgumentException('Laminas\Db\Sql\Select::offset expects parameter to be numeric, "' . (is_object($offset) ? $offset::class : gettype($offset)) . '" given');
        $this->offset = $offset;
        return $this;
    }
    private static function listed(array $columns, string $alias, bool $isPrefixed): array
    {
        $made = [];
        foreach ($columns as $as => $column) {
            $made[] = match (true) {
                $column === '*' => [['*', $alias], null],
                is_string($column) => [['col', $isPrefixed ? "{$alias}.{$column}" : $column], is_string($as) ? $as : $column],
                default => [ModelledValue::node($column), is_string($as) ? $as : 'Expression' . (count($made) + 1)],
            };
        }
        return $made;
    }
    public function statement_(): array
    {
        [$table, $alias] = self::name($this->table);
        $columns = self::listed($this->columns ?? ['*'], $alias, $this->isPrefixed);
        foreach ($this->joins as [, $name, , $own]) {
            $columns = [...$columns, ...self::listed($own, $name[1], true)];
        }
        return \TlaPhp\Php\Db::select($table, $alias, [
            'distinct' => $this->isDistinct, 'columns' => $columns, 'joins' => array_map(fn ($join) => array_slice($join, 0, 3), $this->joins), 'where' => $this->where->node_(), 'group' => $this->group,
            'having' => $this->having->node_(), 'order' => $this->order, 'limit' => \TlaPhp\Php\Db::count($this->limit), 'offset' => \TlaPhp\Php\Db::count($this->offset),
        ]);
    }
}
class Insert implements SqlInterface
{
    const VALUES_MERGE = 'merge';
    const VALUES_SET = 'set';
    private $table;
    private array $values = [];
    public function __construct($table = null) { $this->table = $table; }
    public function into($table) { $this->table = $table; return $this; }
    public function columns(array $columns) { $this->values = array_fill_keys($columns, null); return $this; }
    public function values($values, $flag = self::VALUES_SET)
    {
        if ($values instanceof Select) {
            \TlaPhp\unsupported('insert ... select is not modelled');
        }
        $values = array_is_list($values) && $this->values !== [] ? array_combine(array_keys($this->values), $values) : $values;
        $this->values = $flag === self::VALUES_MERGE ? [...$this->values, ...$values] : $values;
        return $this;
    }
    public function statement_(): array { return \TlaPhp\Php\Db::insert($this->table instanceof TableIdentifier ? $this->table->getTable() : $this->table, [array_map(ModelledValue::node(...), $this->values)]); }
}
class Update extends ModelledStatementSql
{
    private $table;
    private array $set = [];
    public function __construct($table = null) { $this->table = $table; $this->where = new Where(); }
    public function table($table) { $this->table = $table; return $this; }
    public function set(array $values, $flag = 'set') { $this->set = $flag === 'merge' ? [...$this->set, ...$values] : $values; return $this; }
    public function statement_(): array { return \TlaPhp\Php\Db::update(self::name($this->table)[0], array_map(ModelledValue::node(...), $this->set), $this->where->node_()); }
}
class Delete extends ModelledStatementSql
{
    private $table;
    public function __construct($table = null) { $this->table = $table; $this->where = new Where(); }
    public function from($table) { $this->table = $table; return $this; }
    public function statement_(): array { return \TlaPhp\Php\Db::delete(self::name($this->table)[0], $this->where->node_()); }
}
class Sql
{
    private \Laminas\Db\Adapter\Adapter $adapter;
    private $table;
    public function __construct($adapter, $table = null) { [$this->adapter, $this->table] = [$adapter, $table]; }
    public function getAdapter() { return $this->adapter; }
    public function select($table = null) { return new Select($table ?? $this->table); }
    public function insert($table = null) { return new Insert($table ?? $this->table); }
    public function update($table = null) { return new Update($table ?? $this->table); }
    public function delete($table = null) { return new Delete($table ?? $this->table); }
    public function prepareStatementForSqlObject($sqlObject, $statement = null, $adapter = null) { return new \Laminas\Db\Adapter\Driver\ModelledStatement($this->adapter->getDriver(), '', [], $sqlObject->statement_()); }
    /** laminas-db has no FOR UPDATE, so applications build the text and add it. */
    public function buildSqlString($sqlObject, $adapter = null) { return new ModelledSqlString($sqlObject->statement_()); }
}
class ModelledSqlString { public function __construct(array $statement) { \TlaPhp\unsupported('buildSqlString() is not modelled: write the SQL, or use prepareStatementForSqlObject()'); } }
}
namespace Laminas\Db\Sql\Predicate {
class Predicate extends \Laminas\Db\Sql\Where {}
class PredicateSet extends \Laminas\Db\Sql\Where {}
class Expression extends \Laminas\Db\Sql\Expression {}
class Literal extends \Laminas\Db\Sql\Literal {}
}

namespace Laminas\Db\TableGateway {
interface TableGatewayInterface {}
abstract class AbstractTableGateway implements TableGatewayInterface
{
    protected $isInitialized = false;
    protected $adapter;
    protected $table;
    protected $columns = [];
    protected $featureSet;
    protected $resultSetPrototype;
    protected $sql;
    protected $lastInsertValue;
    public function initialize()
    {
        if ($this->isInitialized) {
            return;
        }
        if ($this->featureSet !== null) {
            \TlaPhp\unsupported('Features of table gateways are not modelled');
        }
        $this->resultSetPrototype ??= new \Laminas\Db\ResultSet\ResultSet();
        $this->sql ??= new \Laminas\Db\Sql\Sql($this->adapter, $this->table);
        $this->isInitialized = true;
    }
    public function isInitialized() { return $this->isInitialized; }
    public function getTable() { return $this->table; }
    public function getAdapter() { return $this->adapter; }
    public function getSql() { $this->initialize(); return $this->sql; }
    public function getResultSetPrototype() { return $this->resultSetPrototype; }
    private function execute($sqlObject) { return $this->sql->prepareStatementForSqlObject($sqlObject)->execute(); }
    public function select($where = null)
    {
        $this->initialize();
        $select = $this->sql->select();
        if ($where instanceof \Closure) {
            $where($select);
        } elseif ($where !== null) {
            $select->where($where);
        }
        return $this->selectWith($select);
    }
    public function selectWith($select) { $this->initialize(); return (clone $this->resultSetPrototype)->initialize($this->execute($select)); }
    public function insert($set) { $this->initialize(); return $this->insertWith($this->sql->insert()->values($set)); }
    public function insertWith($insert) { $this->initialize(); $result = $this->execute($insert); $this->lastInsertValue = $this->adapter->getDriver()->getConnection()->getLastGeneratedValue(); return $result->getAffectedRows(); }
    public function update($set, $where = null, ?array $joins = null) { $this->initialize(); $update = $this->sql->update()->set($set); if ($where !== null) { $update->where($where); } return $this->updateWith($update); }
    public function updateWith($update) { $this->initialize(); return $this->execute($update)->getAffectedRows(); }
    public function delete($where) { $this->initialize(); $delete = $this->sql->delete(); if ($where instanceof \Closure) { $where($delete); } else { $delete->where($where); } return $this->deleteWith($delete); }
    public function deleteWith($delete) { $this->initialize(); return $this->execute($delete)->getAffectedRows(); }
    public function getLastInsertValue() { return $this->lastInsertValue; }
    public function __get(string $property) { return match (strtolower($property)) { 'lastinsertvalue' => $this->lastInsertValue, 'adapter' => $this->adapter, 'table' => $this->table, default => throw new \Laminas\Db\Exception\InvalidArgumentException("Invalid magic property access in " . $this::class . '::__get()') }; }
}
class TableGateway extends AbstractTableGateway
{
    public function __construct($table, $adapter, $features = null, $resultSetPrototype = null, $sql = null)
    {
        if ($features !== null) {
            \TlaPhp\unsupported('Features of table gateways are not modelled');
        }
        [$this->table, $this->adapter, $this->resultSetPrototype, $this->sql] = [$table, $adapter, $resultSetPrototype, $sql];
        $this->initialize();
    }
}
}

namespace Laminas\ServiceManager\Factory {
interface FactoryInterface {}
class InvokableFactory implements FactoryInterface { public function __invoke($container, $requestedName, ?array $options = null) { return $options === null ? new $requestedName() : new $requestedName($options); } }
}
namespace Laminas\ServiceManager\AbstractFactory { class ReflectionBasedAbstractFactory { public function __invoke($container, $requestedName, ?array $options = null) { return \TlaPhp\Php\Container::get()->make($requestedName); } } }
namespace Laminas\ServiceManager {
interface ServiceLocatorInterface extends \Psr\Container\ContainerInterface { const MODELLED_BY = ServiceManager::class; }
/** The configuration of the modules is not read: scenarios give theirs, as in `new ServiceManager($config)`. Delegators, abstract factories, initializers and lazy services are not modelled. */
class ServiceManager implements ServiceLocatorInterface
{
    protected array $aliases = [];
    protected bool $allowOverride = false;
    protected $creationContext;
    protected array $factories = [];
    protected array $services = [];
    protected array $shared = [];
    protected bool $sharedByDefault = true;
    protected bool $configured = false;
    public function __construct(array $config = [], $creationContext = null) { $this->creationContext = $creationContext ?? $this; $this->configure($config); }
    public function get(string $id): mixed
    {
        if (isset($this->services[$id])) {
            return $this->services[$id];
        }
        $sharedService = $this->shared[$id] ?? $this->sharedByDefault;
        if (!$this->aliases) {
            $service = $this->doCreate($id);
            if ($sharedService) {
                $this->services[$id] = $service;
            }
            return $service;
        }
        $resolvedName = $this->aliases[$id] ?? $id;
        if ($resolvedName !== $id) {
            $sharedService = $this->shared[$resolvedName] ?? $sharedService;
        }
        if ($sharedService && isset($this->services[$resolvedName])) {
            $this->services[$id] = $this->services[$resolvedName];
            return $this->services[$resolvedName];
        }
        $service = $this->doCreate($resolvedName);
        if ($sharedService) {
            $this->services[$resolvedName] = $service;
            $this->services[$id] = $service;
        }
        return $service;
    }
    public function build(string $name, ?array $options = null): mixed { return $this->doCreate($this->aliases[$name] ?? $name, $options); }
    public function has(string $id): bool { return $this->staticServiceOrFactoryCanCreate($id); }
    public function setAllowOverride(bool $flag): void { $this->allowOverride = $flag; }
    public function getAllowOverride(): bool { return $this->allowOverride; }
    public function configure(array $config): static
    {
        $unknown = array_diff(array_keys($config), ['services', 'factories', 'aliases', 'invokables', 'shared', 'shared_by_default']);
        if ($unknown !== []) {
            \TlaPhp\unsupported('This part of a service manager configuration is not modelled: ' . implode(', ', $unknown));
        }
        $this->validateServiceNames($config);
        if (isset($config['services'])) {
            $this->services = $config['services'] + $this->services;
        }
        if (isset($config['invokables']) && $config['invokables'] !== []) {
            $config['aliases'] = $this->createAliasesAndFactoriesForInvokables($config['invokables']) + ($config['aliases'] ?? []);
        }
        if (isset($config['factories'])) {
            $this->factories = $config['factories'] + $this->factories;
        }
        if (isset($config['shared'])) {
            $this->shared = $config['shared'] + $this->shared;
        }
        if (isset($config['aliases']) && $config['aliases'] !== []) {
            $this->aliases = $config['aliases'] + $this->aliases;
            $this->mapAliasesToTargets();
        } elseif (!$this->configured && $this->aliases !== []) {
            $this->mapAliasesToTargets();
        }
        if (isset($config['shared_by_default'])) {
            $this->sharedByDefault = $config['shared_by_default'];
        }
        $this->configured = true;
        return $this;
    }
    public function setAlias(string $alias, string $target): void { $this->guard_($alias); $this->mapAliasToTarget($alias, $target); }
    public function setInvokableClass(string $name, ?string $class = null): void { $this->guard_($name); $this->createAliasesAndFactoriesForInvokables([$name => $class ?? $name]); }
    public function setFactory(string $name, $factory): void { $this->guard_($name); $this->factories[$name] = $factory; }
    public function setService(string $name, mixed $service): void { $this->guard_($name); $this->services[$name] = $service; }
    public function setShared(string $name, bool $flag): void { $this->guard_($name); $this->shared[$name] = $flag; }
    /** What exists as an instance is not replaced, unless overriding is allowed. */
    private function guard_(string $name): void
    {
        if (isset($this->services[$name]) && !$this->allowOverride) {
            throw Exception\ContainerModificationsNotAllowedException::fromExistingService($name);
        }
    }
    private function getFactory(string $name)
    {
        $factory = $this->factories[$name] ?? null;
        $isLoaded = false;
        if (is_string($factory) && class_exists($factory)) {
            $factory = new $factory();
            $isLoaded = true;
        }
        if (is_callable($factory)) {
            if ($isLoaded) {
                $this->factories[$name] = $factory;
            }
            return $factory;
        }
        // The adapter is the one of the scenario, when no module said how to make it.
        if (in_array($name, [\Laminas\Db\Adapter\Adapter::class, \Laminas\Db\Adapter\AdapterInterface::class], true)) {
            return fn ($container, $name) => \TlaPhp\Php\Container::get()->make($name);
        }
        throw new Exception\ServiceNotFoundException(sprintf('Unable to resolve service "%s" to a factory; are you certain you provided it during configuration?', $name));
    }
    /** Only what is an `Exception` is wrapped: errors of PHP and the exceptions of containers are not. */
    private function doCreate(string $resolvedName, ?array $options = null): mixed
    {
        try {
            $factory = $this->getFactory($resolvedName);
            return $factory($this->creationContext, $resolvedName, $options);
        } catch (\Psr\Container\ContainerExceptionInterface $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            throw new Exception\ServiceNotCreatedException(sprintf('Service with name "%s" could not be created. Reason: %s', $resolvedName, $exception->getMessage()), (int) $exception->getCode(), $exception);
        }
    }
    private function createAliasesAndFactoriesForInvokables(array $invokables): array
    {
        $newAliases = [];
        foreach ($invokables as $name => $class) {
            $this->factories[$class] = Factory\InvokableFactory::class;
            if ($name !== $class) {
                $this->aliases[$name] = $class;
                $newAliases[$name] = $class;
            }
        }
        return $newAliases;
    }
    private function validateServiceNames(array $config): void
    {
        if ($this->allowOverride || !$this->configured) {
            return;
        }
        foreach (['services', 'aliases', 'invokables', 'factories', 'shared'] as $part) {
            foreach (isset($config[$part]) && is_array($config[$part]) ? array_keys($config[$part]) : [] as $service) {
                if (isset($this->services[$service])) {
                    throw Exception\ContainerModificationsNotAllowedException::fromExistingService($service);
                }
            }
        }
    }
    private function mapAliasToTarget(string $alias, string $target): void
    {
        $this->aliases[$alias] = $this->aliases[$target] ?? $target;
        if ($alias === $this->aliases[$alias]) {
            throw Exception\CyclicAliasException::fromCyclicAlias($alias, $this->aliases);
        }
        if (in_array($alias, $this->aliases)) {
            foreach (array_intersect($this->aliases, [$alias]) as $name => $service) {
                $this->aliases[$name] = $target;
            }
        }
    }
    private function mapAliasesToTargets(): void
    {
        $tagged = [];
        foreach ($this->aliases as $alias => $target) {
            if (isset($tagged[$alias])) {
                continue;
            }
            $tCursor = $this->aliases[$alias];
            $aCursor = $alias;
            if ($aCursor === $tCursor) {
                throw Exception\CyclicAliasException::fromCyclicAlias($alias, $this->aliases);
            }
            if (!isset($this->aliases[$tCursor])) {
                continue;
            }
            $stack = [];
            while (isset($this->aliases[$tCursor])) {
                $stack[] = $aCursor;
                if ($aCursor === $this->aliases[$tCursor]) {
                    throw Exception\CyclicAliasException::fromCyclicAlias($alias, $this->aliases);
                }
                $aCursor = $tCursor;
                $tCursor = $this->aliases[$tCursor];
            }
            $tagged[$aCursor] = true;
            foreach ($stack as $alias) {
                if ($alias === $tCursor) {
                    throw Exception\CyclicAliasException::fromCyclicAlias($alias, $this->aliases);
                }
                $this->aliases[$alias] = $tCursor;
                $tagged[$alias] = true;
            }
        }
    }
    private function staticServiceOrFactoryCanCreate(string $name): bool
    {
        if (isset($this->services[$name]) || isset($this->factories[$name])) {
            return true;
        }
        $resolvedName = $this->aliases[$name] ?? $name;
        return $resolvedName !== $name && $this->staticServiceOrFactoryCanCreate($resolvedName);
    }
}
}
namespace Laminas\ServiceManager\Exception {
interface ExceptionInterface extends \Psr\Container\ContainerExceptionInterface {}
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface {}
class ServiceNotFoundException extends \InvalidArgumentException implements ExceptionInterface, \Psr\Container\NotFoundExceptionInterface {}
class ServiceNotCreatedException extends \RuntimeException implements ExceptionInterface {}
class InvalidServiceException extends \RuntimeException implements ExceptionInterface {}
class ContainerModificationsNotAllowedException extends \DomainException implements ExceptionInterface
{
    public static function fromExistingService(string $service): self { return new self('The container does not allow replacing or updating a service with existing instances; the following service already exists in the container: ' . $service); }
}
class CyclicAliasException extends InvalidArgumentException
{
    public static function fromCyclicAlias(string $alias, array $aliases): self
    {
        $cycle = $alias;
        $cursor = $alias;
        while (isset($aliases[$cursor]) && $aliases[$cursor] !== $alias) {
            $cursor = $aliases[$cursor];
            $cycle .= ' -> ' . $cursor;
        }
        return new self("A cycle was detected within the aliases definitions:\n" . $cycle . ' -> ' . $alias . "\n");
    }
}
}
