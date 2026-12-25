<?php

declare(strict_types=1);

// Doctrine DBAL and ORM, as the interpreter of `tla php` runs them: what they do to
// the database and when. Parts follow their code: see THIRD-PARTY.md.
// What is not here is an error, never ignored. This file is read, never executed.

namespace Doctrine\DBAL\Exception {
class DriverException extends \Doctrine\DBAL\Exception { public ?string $sqlState_ = null; public function getSQLState() { return $this->sqlState_; } }
class ConstraintViolationException extends DriverException {}
class UniqueConstraintViolationException extends ConstraintViolationException {}
class ForeignKeyConstraintViolationException extends ConstraintViolationException {}
class NotNullConstraintViolationException extends ConstraintViolationException {}
class TableNotFoundException extends DriverException {}
class InvalidFieldNameException extends DriverException {}
class NonUniqueFieldNameException extends DriverException {}
class SyntaxErrorException extends DriverException {}
interface RetryableException extends \Throwable {}
final class NoActiveTransaction extends \Doctrine\DBAL\ConnectionException { public function __construct() { parent::__construct('There is no active transaction.'); } }
final class CommitFailedRollbackOnly extends \Doctrine\DBAL\ConnectionException { public function __construct() { parent::__construct('Transaction commit failed because the transaction has been marked for rollback only.'); } }
class DeadlockException extends DriverException implements RetryableException {}
class LockWaitTimeoutException extends DriverException implements RetryableException {}
}

namespace Doctrine\DBAL {

class Exception extends \Exception {}

enum LockMode: int
{
    case NONE = 0;
    case OPTIMISTIC = 1;
    case PESSIMISTIC_READ = 2;
    case PESSIMISTIC_WRITE = 4;
}
class ParameterType { const NULL = 'null'; const INTEGER = 'int'; const STRING = 'string'; const BOOLEAN = 'bool'; const LARGE_OBJECT = 'lob'; const BINARY = 'binary'; const ASCII = 'string'; }
class ArrayParameterType { const INTEGER = 'ints'; const STRING = 'strings'; const ASCII = 'strings'; const BINARY = 'strings'; }
class TransactionIsolationLevel { const READ_UNCOMMITTED = 1; const READ_COMMITTED = 2; const REPEATABLE_READ = 3; const SERIALIZABLE = 4; }

class Result
{
    private array $rows;
    private int $count;
    public function __construct(array $rows, int $count) { [$this->rows, $this->count] = [$rows, $count]; }
    public function fetchAssociative(): array|false { return array_shift($this->rows) ?? false; }
    public function fetchNumeric(): array|false { $row = array_shift($this->rows); return $row === null ? false : array_values($row); }
    public function fetchOne(): mixed { $row = array_shift($this->rows); return $row === null ? false : reset($row); }
    public function fetchAllAssociative(): array { return $this->rest(); }
    public function fetchAllNumeric(): array { return array_map(array_values(...), $this->rest()); }
    public function fetchFirstColumn(): array { return array_map(fn ($row) => reset($row), $this->rest()); }
    public function fetchAllKeyValue(): array { $values = []; foreach ($this->rest() as $row) { [$key, $value] = array_values($row); $values[$key] = $value; } return $values; }
    public function fetchAllAssociativeIndexed(): array { $values = []; foreach ($this->rest() as $row) { $values[array_shift($row)] = $row; } return $values; }
    public function iterateAssociative(): \Traversable { yield from $this->rest(); }
    private function rest(): array { $rows = $this->rows; $this->rows = []; return $rows; }
    public function rowCount(): int { return $this->count; }
    public function free(): void { $this->rows = []; }
}

class Connection
{
    const IS_SHARED = true;
    private int $level = 0;
    private bool $isRollbackOnly = false;
    private $lastId = 0;

    /** Every operation goes through here, so that errors come as Doctrine gives them. */
    public static function perform(string $operation, mixed ...$arguments): mixed
    {
        try {
            return \TlaPhp\op($operation, ...$arguments);
        } catch (\TlaPhp\Php\DatabaseError $error) {
            if ($error->kind === 'table') {
                \Doctrine\ORM\ModelledSchema::explainMissing($error->getMessage());
            }
            $class = match ($error->kind) {
                'unique' => Exception\UniqueConstraintViolationException::class,
                'foreign' => Exception\ForeignKeyConstraintViolationException::class,
                'null' => Exception\NotNullConstraintViolationException::class,
                'deadlock', 'serialization' => Exception\DeadlockException::class,
                'lock' => \TlaPhp\Php\Db::isPostgres() ? Exception\DriverException::class : Exception\LockWaitTimeoutException::class,
                'table' => Exception\TableNotFoundException::class,
                'column' => $error->errno === 1052 || $error->sqlState === '42702' ? Exception\NonUniqueFieldNameException::class : Exception\InvalidFieldNameException::class,
                'syntax' => Exception\SyntaxErrorException::class,
                default => Exception\DriverException::class,
            };
            $exception = new $class(($error->kind === 'transaction' ? 'An exception occurred in the driver: ' : 'An exception occurred while executing a query: ') . $error->getMessage(), $error->errno, $error);
            $exception->sqlState_ = $error->sqlState;
            throw $exception;
        }
    }

    private static function plain(mixed $value, mixed $type = null): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => self::plain($item), $value);
        }
        return match (true) {
            $value instanceof \DateTimeInterface => in_array($type, ['date', 'date_immutable'], true) ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum => $value->value,
            is_object($value) => (string) $value,
            default => $value,
        };
    }
    private function sql(string $sql, array $params, array $types): mixed
    {
        $plain = [];
        foreach ($params as $key => $value) {
            $plain[$key] = self::plain($value, $types[$key] ?? null);
        }
        return self::perform('sql', $sql, $plain);
    }

    public function executeQuery(string $sql, array $params = [], array $types = []): Result
    {
        $rows = $this->sql($sql, $params, $types);
        if (is_array($rows) && isset($rows['ids'], $rows['rows'])) {
            // INSERT ... RETURNING
            $this->remember($rows['ids']);
            return new Result($rows['rows'], $rows['count']);
        }
        return is_array($rows) && !isset($rows['ids']) ? new Result($rows, count($rows)) : new Result([], is_array($rows) ? $rows['count'] : (int) $rows);
    }
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $result = $this->sql($sql, $params, $types);
        if (is_array($result) && isset($result['ids'])) {
            $this->remember($result['ids']);
            return $result['count'];
        }
        return is_int($result) ? $result : 0;
    }
    private function remember(array $ids): void { $this->lastId = \TlaPhp\Php\Db::lastId($ids, $this->lastId); }
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false { return $this->executeQuery($query, $params, $types)->fetchAssociative(); }
    public function fetchNumeric(string $query, array $params = [], array $types = []): array|false { return $this->executeQuery($query, $params, $types)->fetchNumeric(); }
    public function fetchOne(string $query, array $params = [], array $types = []): mixed { return $this->executeQuery($query, $params, $types)->fetchOne(); }
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array { return $this->executeQuery($query, $params, $types)->fetchAllAssociative(); }
    public function fetchAllNumeric(string $query, array $params = [], array $types = []): array { return $this->executeQuery($query, $params, $types)->fetchAllNumeric(); }
    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array { return $this->executeQuery($query, $params, $types)->fetchFirstColumn(); }
    public function fetchAllKeyValue(string $query, array $params = [], array $types = []): array { return $this->executeQuery($query, $params, $types)->fetchAllKeyValue(); }
    public function iterateAssociative(string $query, array $params = [], array $types = []): \Traversable { return $this->executeQuery($query, $params, $types)->iterateAssociative(); }

    private static function criteria(array $criteria): ?array
    {
        $where = null;
        foreach ($criteria as $column => $value) {
            $test = $value === null ? ['null', ['col', $column]] : ['op', '=', ['col', $column], ['val', self::plain($value)]];
            $where = $where === null ? $test : ['and', $where, $test];
        }
        return $where;
    }
    public function insert(string $table, array $data, array $types = []): int|string
    {
        $result = self::perform('statement', ['kind' => 'insert', 'table' => $table, 'rows' => [array_map(fn ($value) => ['val', self::plain($value)], $data)], 'conflict' => null, 'set' => []]);
        $this->remember($result['ids']);
        return $result['count'];
    }
    public function update(string $table, array $data, array $criteria = [], array $types = []): int|string { return self::perform('statement', ['kind' => 'update', 'table' => $table, 'alias' => $table, 'set' => array_map(fn ($value) => ['val', self::plain($value)], $data), 'where' => self::criteria($criteria)]); }
    public function delete(string $table, array $criteria = [], array $types = []): int|string { return self::perform('statement', ['kind' => 'delete', 'table' => $table, 'alias' => $table, 'where' => self::criteria($criteria)]); }
    public function lastInsertId(): int|string { return (string) $this->lastId; }
    public function createQueryBuilder(): Query\QueryBuilder { return new Query\QueryBuilder($this); }
    public function getDatabase(): ?string { return 'app'; }
    public function quote(string $value): string { return \TlaPhp\Php\Db::quote($value); }
    public function quoteSingleIdentifier(string $identifier): string { return \TlaPhp\Php\Db::quoteName($identifier); }
    public function getDatabasePlatform(): Platforms\AbstractPlatform { return \TlaPhp\Php\Db::isPostgres() ? new Platforms\PostgreSQLPlatform() : new Platforms\MySQL84Platform(); }
    public function quoteIdentifier(string $identifier): string { return implode('.', array_map($this->quoteSingleIdentifier(...), explode('.', $identifier))); }
    public function close(): void {}
    public function setTransactionIsolation($level): void { \TlaPhp\unsupported('setTransactionIsolation() is not modelled: set the isolation of the scenario'); }

    public function isTransactionActive(): bool { return $this->level > 0; }
    public function getTransactionNestingLevel(): int { return $this->level; }
    public function isAutoCommit(): bool { return true; }
    public function beginTransaction(): void
    {
        $this->level++;
        $this->level === 1 ? self::perform('begin') : self::perform('savepoint', $this->pointName());
    }
    private function pointName(): string { return "DOCTRINE_{$this->level}"; }
    public function commit(): void
    {
        if ($this->level === 0) {
            throw new Exception\NoActiveTransaction();
        }
        if ($this->isRollbackOnly) {
            throw new Exception\CommitFailedRollbackOnly();
        }
        try {
            $this->level === 1 ? self::perform('commit') : self::perform('release', $this->pointName());
        } finally {
            $this->level--;
        }
    }
    public function rollBack(): void
    {
        if ($this->level === 0) {
            throw new Exception\NoActiveTransaction();
        }
        if ($this->level > 1) {
            // When the savepoint is gone, as after a deadlock in MySQL, the level stays what it is.
            self::perform('rollback_to', $this->pointName());
            $this->level--;
            return;
        }
        $this->level = 0;
        try {
            self::perform('rollback');
        } finally {
            $this->isRollbackOnly = false;
        }
    }
    public function setRollbackOnly(): void
    {
        if ($this->level === 0) {
            throw new Exception\NoActiveTransaction();
        }
        $this->isRollbackOnly = true;
    }
    public function isRollbackOnly(): bool
    {
        if ($this->level === 0) {
            throw new Exception\NoActiveTransaction();
        }
        return $this->isRollbackOnly;
    }
    public function transactional(\Closure $func): mixed
    {
        $this->beginTransaction();
        $isDone = false;
        try {
            $result = $func($this);
            $isDone = true;
        } finally {
            if (!$isDone) {
                $this->rollBack();
            }
        }
        $mustRollBack = true;
        try {
            $this->commit();
            $mustRollBack = false;
        } catch (Exception\DriverException $error) {
            // These say that the database has done it.
            $mustRollBack = !($error instanceof Exception\UniqueConstraintViolationException || $error instanceof Exception\ForeignKeyConstraintViolationException || $error instanceof Exception\DeadlockException);
            throw $error;
        } finally {
            if ($mustRollBack) {
                $this->rollBack();
            }
        }
        return $result;
    }
}
class ConnectionException extends Exception {}
}

namespace Doctrine\DBAL\Platforms {
/** What an application asks a platform for most: which database it is, and names in quotes. */
abstract class AbstractPlatform
{
    const NOT_MODELLED = ['getTruncateTableSQL', 'getSequenceNextValSQL', 'modifyLimitQuery', 'createSchemaManager'];
    public function quoteSingleIdentifier(string $str): string { return \TlaPhp\Php\Db::quoteName($str); }
    public function quoteIdentifier(string $identifier): string { return implode('.', array_map($this->quoteSingleIdentifier(...), explode('.', $identifier))); }
    public function quoteStringLiteral(string $str): string { return "'" . str_replace("'", "''", $str) . "'"; }
    public function getDateFormatString(): string { return 'Y-m-d'; }
    public function getTimeFormatString(): string { return 'H:i:s'; }
    public function getDateTimeFormatString(): string { return 'Y-m-d H:i:s'; }
    public function getDateTimeTzFormatString(): string { return 'Y-m-d H:i:s'; }
    public function getCurrentDateSQL(): string { return 'CURRENT_DATE'; }
    public function getCurrentTimestampSQL(): string { return 'CURRENT_TIMESTAMP'; }
    public function getDoctrineTypeMapping(string $dbType): string { return $dbType; }
    public function convertBooleansToDatabaseValue(mixed $item): mixed { return $item === null ? null : (\TlaPhp\Php\Db::isPostgres() ? (bool) $item : (int) (bool) $item); }
    public function convertFromBoolean(mixed $item): ?bool { return $item === null ? null : (bool) $item; }
    // The kind of a column of an application's own type is known by these.
    public function getStringTypeDeclarationSQL(array $column): string { return 'VARCHAR'; }
    public function getClobTypeDeclarationSQL(array $column): string { return 'TEXT'; }
    public function getBinaryTypeDeclarationSQL(array $column): string { return 'BINARY'; }
    public function getBlobTypeDeclarationSQL(array $column): string { return 'BLOB'; }
    public function getGuidTypeDeclarationSQL(array $column): string { return 'UUID'; }
    public function getJsonTypeDeclarationSQL(array $column): string { return 'JSON'; }
    public function getJsonbTypeDeclarationSQL(array $column): string { return 'JSON'; }
    public function getIntegerTypeDeclarationSQL(array $column): string { return 'INT'; }
    public function getBigIntTypeDeclarationSQL(array $column): string { return 'BIGINT'; }
    public function getSmallIntTypeDeclarationSQL(array $column): string { return 'SMALLINT'; }
    public function getBooleanTypeDeclarationSQL(array $column): string { return 'BOOLEAN'; }
    public function getDecimalTypeDeclarationSQL(array $column): string { return 'NUMERIC'; }
    public function getFloatDeclarationSQL(array $column): string { return 'DOUBLE PRECISION'; }
    public function getDateTimeTypeDeclarationSQL(array $column): string { return 'TIMESTAMP'; }
    public function getDateTimeTzTypeDeclarationSQL(array $column): string { return 'TIMESTAMP'; }
    public function getDateTypeDeclarationSQL(array $column): string { return 'DATE'; }
    public function getTimeTypeDeclarationSQL(array $column): string { return 'TIME'; }
}
abstract class AbstractMySQLPlatform extends AbstractPlatform {}
class MySQLPlatform extends AbstractMySQLPlatform {}
class MySQL80Platform extends MySQLPlatform {}
class MySQL84Platform extends MySQL80Platform {}
class MariaDBPlatform extends AbstractMySQLPlatform {}
class PostgreSQLPlatform extends AbstractPlatform {}
class PostgreSQL120Platform extends PostgreSQLPlatform {}
class SQLitePlatform extends AbstractPlatform {}
class SqlitePlatform extends AbstractPlatform {}
}

namespace Doctrine\DBAL\Types {
class Types
{
    const ASCII_STRING = 'ascii_string'; const BIGINT = 'bigint'; const BINARY = 'binary'; const BLOB = 'blob'; const BOOLEAN = 'boolean'; const DATE_MUTABLE = 'date'; const DATE_IMMUTABLE = 'date_immutable'; const DATETIME_MUTABLE = 'datetime'; const DATETIME_IMMUTABLE = 'datetime_immutable'; const DATETIMETZ_MUTABLE = 'datetimetz'; const DATETIMETZ_IMMUTABLE = 'datetimetz_immutable'; const DECIMAL = 'decimal'; const FLOAT = 'float'; const GUID = 'guid'; const INTEGER = 'integer'; const JSON = 'json'; const SIMPLE_ARRAY = 'simple_array'; const SMALLINT = 'smallint'; const STRING = 'string'; const TEXT = 'text'; const ENUM = 'enum'; const SMALLFLOAT = 'smallfloat'; const TIME_MUTABLE = 'time'; const TIME_IMMUTABLE = 'time_immutable'; const DATEINTERVAL = 'dateinterval'; const JSONB = 'jsonb'; const JSON_OBJECT = 'json_object'; const JSONB_OBJECT = 'jsonb_object'; const NUMBER = 'number';
}

/** The types of the columns: those of DBAL, and those of the application in config/packages/doctrine.yaml. */
class ModelledTypes
{
    /** @var array<string, Type|null> the types that are not DBAL's own, by name */
    private static array $custom = [];
    /** For Type::addType() and overrideType(). */
    public static function set(string $name, Type|string $type): void { self::$custom[$name] = is_string($type) ? new $type() : $type; }
    public static function custom(string $name): ?Type
    {
        if (!array_key_exists($name, self::$custom)) {
            $given = \Doctrine\ORM\ModelledConfiguration::dbal()['types'][$name] ?? null;
            $class = is_array($given) ? $given['class'] ?? null : $given;
            self::$custom[$name] = $class === null ? null : new $class();
        }
        return self::$custom[$name];
    }
    private static function platform() { return \TlaPhp\Php\Db::isPostgres() ? new \Doctrine\DBAL\Platforms\PostgreSQLPlatform() : new \Doctrine\DBAL\Platforms\MySQL84Platform(); }
    public static function toStore(mixed $value, string $name): mixed { $type = self::custom($name); return $type === null ? self::toDatabase($value, $name) : $type->convertToDatabaseValue($value, self::platform()); }
    public static function fromStore(mixed $value, string $name): mixed { $type = self::custom($name); return $type === null ? self::toPhp($value, $name) : $type->convertToPHPValue($value, self::platform()); }

    /** Whether a column takes upper and lower case for the same. */
    public static function isCitext(string $name): bool { return strtolower((string) self::custom($name)?->getSQLDeclaration(['name' => 'c'], self::platform())) === 'citext'; }
    /** The type of DBAL that keeps a column the same way. */
    public static function kindOf(string $name): string
    {
        $type = self::custom($name);
        if ($type === null) {
            return $name === 'number' ? 'decimal' : $name;
        }
        if ($type::KIND_ !== null) {
            return $type::KIND_;
        }
        $sql = strtolower($type->getSQLDeclaration(['name' => 'c', 'length' => null, 'precision' => 10, 'scale' => 2], self::platform()));
        return match (1) {
            preg_match('/^(timestamp|datetime)/', $sql) => 'datetime',
            preg_match('/^date/', $sql) => 'date',
            preg_match('/^time/', $sql) => 'time',
            preg_match('/^(big|small|tiny)?(int|serial)/', $sql) => 'integer',
            preg_match('/^(numeric|decimal)/', $sql) => 'decimal',
            preg_match('/^bool/', $sql) => 'boolean',
            preg_match('/^(double|float|real)/', $sql) => 'float',
            default => 'text',
        };
    }

    public static function toDatabase(mixed $value, string $name): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        // Since DBAL 4 a column of DateTime takes no DateTimeImmutable, and the other way around.
        static $isStrict = null;
        $isStrict ??= version_compare(ltrim(\TlaPhp\version_of('doctrine/dbal') ?? '4', 'v'), '4', '>=');
        if (preg_match('/^(date|time|datetime|datetimetz)(_immutable)?$/', $name, $match) === 1) {
            $wanted = isset($match[2]) ? \DateTimeImmutable::class : \DateTime::class;
            if (!$value instanceof \DateTimeInterface || ($isStrict && !$value instanceof $wanted)) {
                throw Exception\InvalidType::new($value, 'Doctrine\\DBAL\\Types\\' . strtr(ucwords($name, '_'), ['_' => '', 'Datetime' => 'DateTime', 'time' => 'Time', 'tz' => 'Tz']) . 'Type', ['null', $wanted]);
            }
            return $value->format(match ($match[1]) { 'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s' });
        }
        if ($name === 'number' && !$value instanceof \BcMath\Number) {
            throw Exception\InvalidType::new($value, 'Doctrine\\DBAL\\Types\\NumberType', ['null', \BcMath\Number::class]);
        }
        return match ($name) {
            'json', 'jsonb', 'json_object', 'jsonb_object' => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'simple_array' => $value === [] ? null : implode(',', $value),
            'boolean' => \TlaPhp\Php\Db::isPostgres() ? (bool) $value : (int) (bool) $value,
            'dateinterval' => $value->format('%RP%YY%MM%DDT%HH%IM%SS'),
            'integer', 'bigint', 'smallint', 'float', 'smallfloat', 'decimal', 'string', 'text', 'ascii_string', 'guid', 'binary', 'blob', 'enum' => $value,
            'uuid', 'ulid', 'number' => (string) $value,
            default => \TlaPhp\unsupported("The column type {$name} is not modelled"),
        };
    }
    public static function toPhp(mixed $value, string $name): mixed
    {
        if ($value === null) {
            return $name === 'simple_array' ? [] : null;
        }
        return match ($name) {
            'datetime', 'date', 'datetimetz' => new \DateTime($value),
            'datetime_immutable', 'date_immutable', 'datetimetz_immutable' => new \DateTimeImmutable($value),
            // A time alone is on the first day.
            'time' => new \DateTime('1970-01-01 ' . $value),
            'time_immutable' => new \DateTimeImmutable('1970-01-01 ' . $value),
            'json', 'jsonb' => is_string($value) ? json_decode($value, true) : $value,
            'json_object', 'jsonb_object' => json_decode($value),
            'simple_array' => $value === '' ? [] : explode(',', $value),
            'boolean' => (bool) $value,
            'integer', 'bigint', 'smallint' => (int) $value,
            'float', 'smallfloat' => (float) $value,
            'dateinterval' => new \DateInterval(substr($value, 1)),
            'uuid' => \Symfony\Component\Uid\Uuid::fromString($value),
            'ulid' => \Symfony\Component\Uid\Ulid::fromString($value),
            'number' => new \BcMath\Number($value),
            default => (string) $value,
        };
    }
}

/** What an application's own types extend. */
abstract class Type
{
    const KIND_ = null;
    public function convertToDatabaseValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return static::KIND_ === null ? $value : ModelledTypes::toDatabase($value, static::KIND_); }
    public function convertToPHPValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return static::KIND_ === null ? $value : ModelledTypes::toPhp($value, static::KIND_); }
    public function getSQLDeclaration(array $column, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return 'VARCHAR'; }
    public function getBindingType() { return \Doctrine\DBAL\ParameterType::STRING; }
    public function getMappedDatabaseTypes(\Doctrine\DBAL\Platforms\AbstractPlatform $platform): array { return []; }
    public function requiresSQLCommentHint(\Doctrine\DBAL\Platforms\AbstractPlatform $platform): bool { return false; }
    public static function addType(string $name, Type|string $type): void { ModelledTypes::set($name, $type); }
    public static function overrideType(string $name, Type|string $type): void { ModelledTypes::set($name, $type); }
    public static function hasType(string $name): bool { return ModelledTypes::custom($name) !== null || isset(ModelledBuiltInType::NAMES[$name]) || in_array($name, ModelledBuiltInType::NAMES, true); }
    public static function getType(string $name): Type { return ModelledTypes::custom($name) ?? (self::hasType($name) ? new ModelledBuiltInType($name) : throw new \Doctrine\DBAL\Exception("Unknown column type \"{$name}\" requested. Any Doctrine type that you use has to be registered with \\Doctrine\\DBAL\\Types\\Type::addType().")); }
}
class ModelledBuiltInType extends Type
{
    const NAMES = ['ascii_string', 'bigint', 'binary', 'blob', 'boolean', 'date', 'date_immutable', 'datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable', 'decimal', 'float', 'guid', 'integer', 'json', 'jsonb', 'json_object', 'jsonb_object', 'number', 'simple_array', 'smallint', 'smallfloat', 'string', 'text', 'time', 'time_immutable', 'dateinterval', 'enum'];
    public function __construct(private string $name_) {}
    public function convertToDatabaseValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return ModelledTypes::toDatabase($value, $this->name_); }
    public function convertToPHPValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return ModelledTypes::toPhp($value, $this->name_); }
}
class StringType extends Type { const KIND_ = 'string'; }
class AsciiStringType extends StringType {}
class TextType extends Type { const KIND_ = 'text'; }
class GuidType extends StringType {}
class BinaryType extends Type { const KIND_ = 'binary'; }
class BlobType extends Type { const KIND_ = 'blob'; }
class IntegerType extends Type { const KIND_ = 'integer'; }
class SmallIntType extends Type { const KIND_ = 'smallint'; }
class BigIntType extends Type { const KIND_ = 'bigint'; }
class BooleanType extends Type { const KIND_ = 'boolean'; }
class DecimalType extends Type { const KIND_ = 'decimal'; }
class NumberType extends DecimalType
{
    public function convertToDatabaseValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return ModelledTypes::toDatabase($value, 'number'); }
    public function convertToPHPValue(mixed $value, \Doctrine\DBAL\Platforms\AbstractPlatform $platform) { return ModelledTypes::toPhp($value, 'number'); }
}
class FloatType extends Type { const KIND_ = 'float'; }
class SmallFloatType extends Type { const KIND_ = 'smallfloat'; }
class JsonType extends Type { const KIND_ = 'json'; }
class JsonbType extends JsonType { const KIND_ = 'jsonb'; }
class SimpleArrayType extends Type { const KIND_ = 'simple_array'; }
class EnumType extends Type { const KIND_ = 'enum'; }
class DateType extends Type { const KIND_ = 'date'; }
class DateImmutableType extends Type { const KIND_ = 'date_immutable'; }
class TimeType extends Type { const KIND_ = 'time'; }
class TimeImmutableType extends Type { const KIND_ = 'time_immutable'; }
class DateTimeType extends Type { const KIND_ = 'datetime'; }
class DateTimeImmutableType extends Type { const KIND_ = 'datetime_immutable'; }
class DateTimeTzType extends Type { const KIND_ = 'datetimetz'; }
class DateTimeTzImmutableType extends Type { const KIND_ = 'datetimetz_immutable'; }
class DateIntervalType extends Type { const KIND_ = 'dateinterval'; }
class ConversionException extends \Doctrine\DBAL\Exception {}}

namespace Doctrine\DBAL\Types\Exception {
class InvalidType extends \Doctrine\DBAL\Types\ConversionException
{
    public static function new(mixed $value, string $toType, array $possibleTypes, ?\Throwable $previous = null): self
    {
        $what = is_scalar($value) || $value === null ? 'PHP value ' . var_export($value, true) : 'PHP value of type ' . get_debug_type($value);
        return new self("Could not convert {$what} to type {$toType}. Expected one of the following types: " . implode(', ', $possibleTypes) . '.', 0, $previous);
    }
}
class ValueNotConvertible extends \Doctrine\DBAL\Types\ConversionException
{
    public static function new(mixed $value, string $toType, ?string $message = null, ?\Throwable $previous = null): self { return new self("Could not convert database value to \"{$toType}\" as an error was triggered by the unserialization" . ($message === null ? '.' : ": {$message}"), 0, $previous); }
}
class InvalidFormat extends \Doctrine\DBAL\Types\ConversionException
{
    public static function new(string $value, string $toType, ?string $expectedFormat, ?\Throwable $previous = null): self { return new self("Could not convert database value \"{$value}\" to Doctrine Type {$toType}. Expected format \"{$expectedFormat}\".", 0, $previous); }
}
}

namespace Doctrine\DBAL\Query {
class QueryBuilder
{
    private \Doctrine\DBAL\Connection $connection;
    private string $kind = 'select';
    private array $select = [];
    private string $table = '';
    private ?string $alias = null;
    private array $joins = [];
    private ?string $where = null;
    private array $groupBy = [];
    private ?string $having = null;
    private array $orderBy = [];
    private array $values = [];
    private array $parameters = [];
    private array $types = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private string $lock = '';

    public function __construct($connection) { $this->connection = $connection; }
    public function select(string ...$expressions): static { $this->select = $expressions; return $this; }
    public function addSelect(string ...$expressions): static { $this->select = [...$this->select, ...$expressions]; return $this; }
    public function from(string $table, ?string $alias = null): static { [$this->table, $this->alias] = [$table, $alias]; return $this; }
    public function insert(string $table): static { [$this->kind, $this->table] = ['insert', $table]; return $this; }
    public function update(string $table, ?string $alias = null): static { [$this->kind, $this->table, $this->alias] = ['update', $table, $alias]; return $this; }
    public function delete(string $table, ?string $alias = null): static { [$this->kind, $this->table, $this->alias] = ['delete', $table, $alias]; return $this; }
    public function set(string $key, string $value): static { $this->values[$key] = $value; return $this; }
    public function setValue(string $column, string $value): static { $this->values[$column] = $value; return $this; }
    public function values(array $values): static { $this->values = $values; return $this; }
    public function innerJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static { $this->joins[] = "inner join {$join} {$alias} on {$condition}"; return $this; }
    public function join(string $fromAlias, string $join, string $alias, ?string $condition = null): static { return $this->innerJoin($fromAlias, $join, $alias, $condition); }
    public function leftJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static { $this->joins[] = "left join {$join} {$alias} on {$condition}"; return $this; }
    public function where($predicate, ...$predicates): static { $this->where = implode(' and ', array_map(fn ($one) => "({$one})", func_get_args())); return $this; }
    public function andWhere($predicate, ...$predicates): static { $new = implode(' and ', array_map(fn ($one) => "({$one})", func_get_args())); $this->where = $this->where === null ? $new : "({$this->where}) and {$new}"; return $this; }
    public function orWhere($predicate, ...$predicates): static { $new = implode(' or ', array_map(fn ($one) => "({$one})", func_get_args())); $this->where = $this->where === null ? $new : "({$this->where}) or {$new}"; return $this; }
    public function groupBy(string ...$expressions): static { $this->groupBy = $expressions; return $this; }
    public function having(string $predicate): static { $this->having = $predicate; return $this; }
    public function orderBy(string $sort, ?string $order = null): static { $this->orderBy = [trim("{$sort} {$order}")]; return $this; }
    public function addOrderBy(string $sort, ?string $order = null): static { $this->orderBy[] = trim("{$sort} {$order}"); return $this; }
    public function setMaxResults(?int $maxResults): static { $this->limit = $maxResults; return $this; }
    public function setFirstResult(int $firstResult): static { $this->offset = $firstResult; return $this; }
    public function forUpdate($conflictResolutionMode = null): static { if ($conflictResolutionMode !== null) { \TlaPhp\unsupported('forUpdate() with a mode is not modelled: write the SQL'); } $this->lock = ' for update'; return $this; }
    public function setParameter(int|string $key, mixed $value, mixed $type = null): static { $this->parameters[$key] = $value; $this->types[$key] = $type; return $this; }
    public function setParameters(array $params, array $types = []): static { $this->parameters = $params; $this->types = $types; return $this; }
    public function createNamedParameter(mixed $value, mixed $type = null, ?string $placeHolder = null): string { $name = 'dcValue' . (count($this->parameters) + 1); $this->setParameter($name, $value, $type); return ":{$name}"; }
    public function expr(): ExpressionBuilder { return new ExpressionBuilder(); }
    public function getSQL(): string
    {
        $where = $this->where === null ? '' : " where {$this->where}";
        $table = $this->table . ($this->alias === null ? '' : " {$this->alias}");
        if ($this->kind === 'insert') {
            return "insert into {$this->table} (" . implode(', ', array_keys($this->values)) . ') values (' . implode(', ', $this->values) . ')';
        }
        if ($this->kind === 'update') {
            $set = [];
            foreach ($this->values as $column => $value) {
                $set[] = "{$column} = {$value}";
            }
            return "update {$table} set " . implode(', ', $set) . $where;
        }
        if ($this->kind === 'delete') {
            return "delete from {$table}{$where}";
        }
        return 'select ' . implode(', ', $this->select) . " from {$table}" . ($this->joins === [] ? '' : ' ' . implode(' ', $this->joins)) . $where
            . ($this->groupBy === [] ? '' : ' group by ' . implode(', ', $this->groupBy)) . ($this->having === null ? '' : " having {$this->having}")
            . ($this->orderBy === [] ? '' : ' order by ' . implode(', ', $this->orderBy)) . ($this->limit === null ? '' : " limit {$this->limit}") . ($this->offset === null || $this->offset === 0 ? '' : " offset {$this->offset}") . $this->lock;
    }
    public function executeQuery(): \Doctrine\DBAL\Result { return $this->connection->executeQuery($this->getSQL(), $this->parameters, $this->types); }
    public function executeStatement(): int|string { return $this->connection->executeStatement($this->getSQL(), $this->parameters, $this->types); }
    public function fetchAssociative(): array|false { return $this->executeQuery()->fetchAssociative(); }
    public function fetchOne(): mixed { return $this->executeQuery()->fetchOne(); }
    public function fetchAllAssociative(): array { return $this->executeQuery()->fetchAllAssociative(); }
    public function fetchFirstColumn(): array { return $this->executeQuery()->fetchFirstColumn(); }
    public function fetchAllKeyValue(): array { return $this->executeQuery()->fetchAllKeyValue(); }
}
/** Conditions as text, for the DBAL and for DQL. */
class ExpressionBuilder
{
    public function eq($x, $y) { return "{$x} = {$y}"; }
    public function neq($x, $y) { return "{$x} <> {$y}"; }
    public function lt($x, $y) { return "{$x} < {$y}"; }
    public function lte($x, $y) { return "{$x} <= {$y}"; }
    public function gt($x, $y) { return "{$x} > {$y}"; }
    public function gte($x, $y) { return "{$x} >= {$y}"; }
    public function isNull($x) { return "{$x} is null"; }
    public function isNotNull($x) { return "{$x} is not null"; }
    public function like($x, $y) { return "{$x} like {$y}"; }
    public function between($value, $x, $y) { return "{$value} between {$x} and {$y}"; }
    public function in($x, $y) { return "{$x} in (" . (is_array($y) ? implode(', ', array_map(fn ($value) => is_string($value) && $value[0] !== ':' ? "'{$value}'" : $value, $y)) : $y) . ')'; }
    public function notIn($x, $y) { return "{$x} not in (" . (is_array($y) ? implode(', ', array_map(fn ($value) => is_string($value) && $value[0] !== ':' ? "'{$value}'" : $value, $y)) : $y) . ')'; }
    public function and(...$parts) { return implode(' and ', array_map(fn ($one) => "({$one})", $parts)); }
    public function or(...$parts) { return implode(' or ', array_map(fn ($one) => "({$one})", $parts)); }
    public function andX(...$parts) { return $this->and(...$parts); }
    public function orX(...$parts) { return $this->or(...$parts); }
    public function not($x) { return "not ({$x})"; }
    public function count($x) { return "count({$x})"; }
    public function sum($x) { return "sum({$x})"; }
    public function max($x) { return "max({$x})"; }
    public function min($x) { return "min({$x})"; }
    public function literal($x) { return is_string($x) ? "'" . str_replace("'", "''", $x) . "'" : (string) $x; }
}
}

namespace Doctrine\Common\Collections {

interface ReadableCollection extends \Countable, \IteratorAggregate {}
interface Collection extends ReadableCollection, \ArrayAccess {}

abstract class ModelledCollection implements Collection
{
    protected array $elements = [];
    /** Reads it from the database the first time, if that is where it is. */
    protected function load(): void {}
    protected function derive(array $elements): Collection { return new ArrayCollection($elements); }

    public function toArray() { $this->load(); return $this->elements; }
    public function first() { $this->load(); return reset($this->elements); }
    public function last() { $this->load(); return end($this->elements); }
    public function count(): int { $this->load(); return count($this->elements); }
    public function isEmpty() { return $this->count() === 0; }
    public function getIterator(): \Traversable { $this->load(); return new \ArrayIterator($this->elements); }
    public function add(mixed $element) { $this->elements[] = $element; }
    public function set(string|int $key, mixed $value) { $this->load(); $this->elements[$key] = $value; }
    public function get(string|int $key) { $this->load(); return $this->elements[$key] ?? null; }
    public function contains(mixed $element) { $this->load(); return in_array($element, $this->elements, true); }
    public function containsKey(string|int $key) { $this->load(); return array_key_exists($key, $this->elements); }
    public function indexOf(mixed $element) { $this->load(); return array_search($element, $this->elements, true); }
    public function remove(string|int $key) { $this->load(); $removed = $this->elements[$key] ?? null; unset($this->elements[$key]); return $removed; }
    public function removeElement(mixed $element) { $key = $this->indexOf($element); if ($key === false) { return false; } $this->remove($key); return true; }
    public function clear() { $this->load(); $this->elements = []; }
    public function getKeys() { $this->load(); return array_keys($this->elements); }
    public function getValues() { $this->load(); return array_values($this->elements); }
    public function map(\Closure $func) { $this->load(); return $this->derive(array_map($func, $this->elements)); }
    public function filter(\Closure $p) { $this->load(); return $this->derive(array_filter($this->elements, $p, ARRAY_FILTER_USE_BOTH)); }
    public function exists(\Closure $p) { $this->load(); foreach ($this->elements as $key => $element) { if ($p($key, $element)) { return true; } } return false; }
    public function forAll(\Closure $p) { $this->load(); foreach ($this->elements as $key => $element) { if (!$p($key, $element)) { return false; } } return true; }
    public function findFirst(\Closure $p) { $this->load(); foreach ($this->elements as $key => $element) { if ($p($key, $element)) { return $element; } } return null; }
    public function reduce(\Closure $func, mixed $initial = null) { $this->load(); return array_reduce($this->elements, $func, $initial); }
    public function slice(int $offset, ?int $length = null) { $this->load(); return array_slice($this->elements, $offset, $length, true); }
    public function partition(\Closure $p) { $this->load(); $matches = $others = []; foreach ($this->elements as $key => $element) { if ($p($key, $element)) { $matches[$key] = $element; } else { $others[$key] = $element; } } return [$this->derive($matches), $this->derive($others)]; }
    /** Methods of the real class that are not here. */
    const LACKS = ['createResultSetMappingBuilder'];
    public function matching($criteria) { $this->load(); return $this->derive($criteria->filter_($this->elements)); }
    public function offsetExists($offset): bool { return $this->containsKey($offset); }
    public function offsetGet($offset): mixed { return $this->get($offset); }
    public function offsetSet($offset, $value): void { $offset === null ? $this->add($value) : $this->set($offset, $value); }
    public function offsetUnset($offset): void { $this->remove($offset); }
}
class ArrayCollection extends ModelledCollection { public function __construct(array $elements = []) { $this->elements = $elements; } }
}

namespace Doctrine\Persistence {
interface ObjectRepository {}
interface ObjectManager { const MODELLED_BY = \Doctrine\ORM\EntityManager::class; }
interface ManagerRegistry { const MODELLED_BY = ModelledRegistry::class; }
class ModelledRegistry implements ManagerRegistry
{
    const IS_SHARED = true;
    public function getManager(?string $name = null) { return \TlaPhp\Php\Container::get()->make(\Doctrine\ORM\EntityManager::class); }
    public function getManagerForClass(string $class) { return $this->getManager(); }
    public function getConnection(?string $name = null) { return \TlaPhp\Php\Container::get()->make(\Doctrine\DBAL\Connection::class); }
    public function getRepository(string $persistentObject, ?string $persistentManagerName = null) { return $this->getManager()->getRepository($persistentObject); }
    public function resetManager(?string $name = null) { $manager = $this->getManager(); $manager->reopen_(); return $manager; }
}
}
namespace Doctrine\Bundle\DoctrineBundle { class Registry extends \Doctrine\Persistence\ModelledRegistry {} }

namespace Doctrine\Bundle\DoctrineBundle\Repository {
class ServiceEntityRepository extends \Doctrine\ORM\EntityRepository
{
    public function __construct($registry, string $entityClass) { parent::__construct($registry->getManager(), $entityClass); }
}
}

namespace Doctrine\ORM\Mapping {
class UniqueConstraint { public $name; public $columns; public $fields; public $options; public function __construct($name = null, $columns = null, $fields = null, $options = null) { [$this->name, $this->columns, $this->fields, $this->options] = [$name, $columns, $fields, $options]; } }
class Index { public function __construct($name = null, $columns = null, $fields = null, $flags = null, $options = null) {} }
class JoinColumn { public $name; public $referencedColumnName; public $nullable; public $unique; public $onDelete; public function __construct($name = null, $referencedColumnName = null, $unique = false, $nullable = true, $onDelete = null, $columnDefinition = null, $fieldName = null, $options = []) { [$this->name, $this->referencedColumnName, $this->unique, $this->nullable, $this->onDelete] = [$name, $referencedColumnName, $unique, $nullable, $onDelete]; } }
class InverseJoinColumn extends JoinColumn {}
}

namespace Doctrine\ORM\Exception {
interface ORMException extends \Throwable {}
class EntityManagerClosed extends \RuntimeException implements ORMException {}
}

namespace Doctrine\ORM {

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;

class ORMInvalidArgumentException extends \InvalidArgumentException {}
class UnexpectedResultException extends \Exception {}
class NoResultException extends UnexpectedResultException { public function __construct() { parent::__construct('No result was found for query although at least one row was expected.'); } }
class NonUniqueResultException extends UnexpectedResultException { public function __construct(?string $message = null) { parent::__construct($message ?? 'More than one result was found for query although one row or none was expected.'); } }
class EntityNotFoundException extends \Exception {}
class OptimisticLockException extends \Exception implements Exception\ORMException { public $entity_ = null; public function getEntity() { return $this->entity_; } }
class PessimisticLockException extends \Exception implements Exception\ORMException {}
class TransactionRequiredException extends \Exception implements Exception\ORMException {}
class AbstractQuery { const HYDRATE_OBJECT = 1; const HYDRATE_ARRAY = 2; const HYDRATE_SCALAR = 3; const HYDRATE_SINGLE_SCALAR = 4; const HYDRATE_SIMPLEOBJECT = 5; const HYDRATE_SCALAR_COLUMN = 6; }

/** How a class is stored, from its attributes. */
class ModelledMapping
{
    private static array $known = [];
    public string $class;
    public string $table;
    public ?string $repository = null;
    public string $id = '';
    public bool $isGenerated = false;
    public ?string $version = null;
    /** @var array<string, array{column: string, type: string, enum: ?string, nullable: bool, unique: bool, default: mixed, scale: int, path: list<string>, embedded: ?string}> columns by field; fields of embeddables as `price.amount` */
    public array $fields = [];
    /** @var array<string, array> to-one relations with a column, by property */
    public array $owning = [];
    /** @var array<string, array> relations stored elsewhere, by property */
    public array $inverse = [];
    /** @var array<string, list<string>> methods by event */
    public array $callbacks = [];
    public array $unique = [];
    /** @var list<string> the classes of #[ORM\EntityListeners] */
    public array $listeners = [];
    public bool $isReadonlyId = false;
    /** A sequence gives the key when the entity is persisted; otherwise the insertion does. */
    private ?string $strategy = null;
    private ?string $generator = null;

    /** @return array<string, string> the tables of the entities used so far that are not among these classes */
    public static function getUndeclared(array $classes): array { return array_map(fn ($mapping) => $mapping->table, array_diff_key(self::$known, array_flip($classes))); }
    public static function isEntity(string $class): bool { return in_array('Doctrine\\ORM\\Mapping\\Entity', array_column(\TlaPhp\attributes($class), 0), true); }
    public static function of(string|object $class): self
    {
        $class = ltrim(is_object($class) ? $class::class : $class, '\\');
        return self::$known[$class] ??= new self($class);
    }

    private static function columnName(string $name): string
    {
        return match (self::$naming ??= self::readNaming()) {
            'underscore', 'underscore_number_aware' => strtolower(preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name)),
            default => $name,
        };
    }

    private static ?string $naming = null;

    /** The naming strategy: without one in the configuration, the bundle for Symfony leaves the names as the classes have them. */
    private static function readNaming(): string
    {
        if (!\TlaPhp\is_used('symfony.php')) {
            return 'default';
        }
        $strategy = null;
        foreach (['config/packages/doctrine.yaml', 'config/packages/prod/doctrine.yaml'] as $file) {
            $read = \TlaPhp\yaml($file);
            foreach ([$read['doctrine']['orm'] ?? null, $read['when@prod']['doctrine']['orm'] ?? null] as $orm) {
                if ($orm === null) {
                    continue;
                }
                $managers = $orm['entity_managers'] ?? [];
                $manager = $managers[$orm['default_entity_manager'] ?? 'default'] ?? (reset($managers) ?: []);
                $strategy = $manager['naming_strategy'] ?? $orm['naming_strategy'] ?? $strategy ?? 'doctrine.orm.naming_strategy.default';
            }
        }
        if ($strategy === null && \TlaPhp\file_has('config/packages/doctrine.php', '/\borm\b/')) {
            $strategy = \TlaPhp\file_has('config/packages/doctrine.php', '/naming_strategy\.underscore/') ? 'underscore' : 'default';
        }
        // Without a configuration to read, the names are those of the one that Symfony Flex writes.
        $name = str_replace('doctrine.orm.naming_strategy.', '', $strategy ?? 'underscore');
        return in_array($name, ['default', 'underscore', 'underscore_number_aware'], true) ? $name : \TlaPhp\unsupported("The naming strategy {$strategy} of config/packages/doctrine.yaml is not modelled");
    }

    private function __construct(string $class)
    {
        if (!class_exists($class) || !self::isEntity($class)) {
            throw new \Doctrine\ORM\Mapping\MappingException("Class \"{$class}\" is not a valid entity or mapped super class.");
        }
        $this->class = $class;
        $short = substr($class, (strrpos($class, '\\') ?: -1) + 1);
        $this->table = self::columnName($short);
        foreach (\TlaPhp\attributes($class) as [$name, $arguments]) {
            $kind = str_starts_with($name, 'Doctrine\\ORM\\Mapping\\') ? substr($name, 21) : null;
            switch ($kind) {
                case 'Entity':
                    $this->repository = $arguments['repositoryClass'] ?? $arguments[0] ?? null;
                    break;
                case 'Table':
                    $this->table = trim($arguments['name'] ?? $arguments[0] ?? $this->table, '`"');
                    foreach ($arguments['uniqueConstraints'] ?? [] as $constraint) {
                        $this->unique[] = [$constraint->columns, $constraint->fields, $constraint->options, $constraint->name];
                    }
                    break;
                case 'UniqueConstraint':
                    $this->unique[] = [$arguments['columns'] ?? $arguments[1] ?? null, $arguments['fields'] ?? $arguments[2] ?? null, $arguments['options'] ?? $arguments[3] ?? null, $arguments['name'] ?? $arguments[0] ?? null];
                    break;
                case 'EntityListeners':
                    $this->listeners = $arguments['value'] ?? $arguments[0] ?? [];
                    break;
                case 'Index':
                case 'HasLifecycleCallbacks':
                case 'ChangeTrackingPolicy':
                case 'Cache':
                case null:
                    break;
                default:
                    \TlaPhp\unsupported("The mapping #[{$kind}] of {$class} is not modelled");
            }
        }
        $this->read($class, '', null, []);
        // The methods are called only when the class that has them says so.
        for ($at = $class; $at !== false; $at = get_parent_class($at)) {
            if (in_array('Doctrine\\ORM\\Mapping\\HasLifecycleCallbacks', array_column(\TlaPhp\attributes($at), 0), true)) {
                foreach ($this->callbacksOf($at) as [$event, $method]) {
                    $this->callbacks[$event] = array_values(array_unique([...$this->callbacks[$event] ?? [], $method]));
                }
            }
        }
        if ($this->id === '') {
            throw new \Doctrine\ORM\Mapping\MappingException("No identifier/primary key specified for Entity \"{$class}\". Every Entity must have an identifier/primary key.");
        }
    }

    private function callbacksOf(string $class): array
    {
        $found = [];
        foreach (get_class_methods($class) as $method) {
            foreach (\TlaPhp\attributes($class, $method) as [$name, $arguments]) {
                if (str_starts_with($name, 'Doctrine\\ORM\\Mapping\\')) {
                    $found[] = [substr($name, 21), $method];
                }
            }
        }
        return $found;
    }

    private function read(string $class, string $prefix, ?string $columnPrefix, array $path): void
    {
        foreach (\TlaPhp\properties($class) as $property => $info) {
            $marks = [];
            foreach ($info['attributes'] as [$name, $arguments]) {
                if (str_starts_with($name, 'Doctrine\\ORM\\Mapping\\')) {
                    $marks[substr($name, 21)][] = $arguments;
                }
            }
            $field = $prefix . $property;
            if (isset($marks['Embedded'])) {
                $embedded = $marks['Embedded'][0];
                $given = $embedded['columnPrefix'] ?? null;
                $this->read($embedded['class'] ?? $info['type'], "{$field}.", $given === false ? '' : ($given ?? self::columnName($property) . '_'), [...$path, $property]);
                foreach ($this->fields as $name => $_) {
                    if (str_starts_with($name, "{$field}.")) {
                        $this->fields[$name]['embedded'] = $embedded['class'] ?? $info['type'];
                    }
                }
                continue;
            }
            if (isset($marks['Id'])) {
                if ($this->id !== '') {
                    \TlaPhp\unsupported("A key of several columns ({$this->class}) is not modelled");
                }
                $this->id = $field;
                $this->isGenerated = isset($marks['GeneratedValue']) && ($marks['GeneratedValue'][0]['strategy'] ?? $marks['GeneratedValue'][0][0] ?? 'AUTO') !== 'NONE';
                $this->strategy = $marks['GeneratedValue'][0]['strategy'] ?? $marks['GeneratedValue'][0][0] ?? 'AUTO';
                if (isset($marks['CustomIdGenerator']) || $this->strategy === 'CUSTOM') {
                    $this->isGenerated = false;
                    $this->makesToken = true;
                    $this->generator = $marks['CustomIdGenerator'][0]['class'] ?? $marks['CustomIdGenerator'][0][0] ?? null;
                }
            }
            if (isset($marks['Version'])) {
                $this->version = $field;
                $given = $marks['Column'][0]['type'] ?? $marks['Column'][0][1] ?? null;
                if ($given === null) {
                    \TlaPhp\invalid("Doctrine ORM does not map {$class}::\${$property}: the type of a #[ORM\\Version] column has to be in #[ORM\\Column(type: 'integer')], as it is read before the type of the property is (a TypeError in ClassMetadata::setVersionMapping())");
                }
                if (!in_array($given, ['integer', 'bigint', 'smallint', 'datetime'], true)) {
                    throw new \Doctrine\ORM\Mapping\MappingException("Locking type \"{$given}\" (specified in \"{$class}\", field \"{$property}\") is not supported by Doctrine.");
                }
            }
            if (isset($marks['Column'])) {
                $column = $marks['Column'][0];
                $type = $column['type'] ?? $column[1] ?? self::typeOf($info['type'], $column);
                $this->fields[$field] = [
                    'column' => ($columnPrefix ?? '') . trim($column['name'] ?? $column[0] ?? self::columnName($property), '`"'),
                    'type' => $type, 'enum' => $column['enumType'] ?? ($info['type'] !== null && enum_exists($info['type']) ? $info['type'] : null),
                    'nullable' => $column['nullable'] ?? false, 'unique' => $column['unique'] ?? false,
                    'default' => self::default_($column['options']['default'] ?? null, $type), 'scale' => $column['scale'] ?? 0, 'length' => $column['length'] ?? null, 'collation' => $column['options']['collation'] ?? null, 'precision' => $column['precision'] ?? null, 'unsigned' => $column['options']['unsigned'] ?? false, 'insertable' => $column['insertable'] ?? true, 'updatable' => $column['updatable'] ?? true, 'path' => [...$path, $property], 'embedded' => null,
                ];
                continue;
            }
            foreach (['ManyToOne', 'OneToOne', 'OneToMany', 'ManyToMany'] as $kind) {
                if (!isset($marks[$kind])) {
                    continue;
                }
                $relation = $marks[$kind][0];
                $target = $relation['targetEntity'] ?? $relation[0] ?? $info['type'];
                if (is_string($target) && !str_contains($target, '\\') && !class_exists($target)) {
                    $target = substr($class, 0, (int) strrpos($class, '\\')) . '\\' . $target;
                }
                $made = ['kind' => $kind, 'target' => $target, 'cascade' => $relation['cascade'] ?? [], 'mappedBy' => $relation['mappedBy'] ?? null, 'orphanRemoval' => $relation['orphanRemoval'] ?? false, 'orderBy' => array_map(fn ($order) => ModelledMapping::direction_($order), $marks['OrderBy'][0][0] ?? $marks['OrderBy'][0]['value'] ?? [])];
                if ($kind === 'ManyToMany' || $made['mappedBy'] !== null) {
                    $made['joinTable'] = $marks['JoinTable'][0]['name'] ?? $marks['JoinTable'][0][0] ?? null;
                    $made['joinColumn'] = ($marks['JoinTable'][0]['joinColumns'][0] ?? null)?->name;
                    $made['inverseColumn'] = ($marks['JoinTable'][0]['inverseJoinColumns'][0] ?? null)?->name;
                    $this->inverse[$field] = $made;
                } else {
                    $join = $marks['JoinColumn'][0] ?? [];
                    $made['column'] = $join['name'] ?? $join[0] ?? self::columnName($property) . '_id';
                    $made['nullable'] = $join['nullable'] ?? true;
                    $made['unique'] = $kind === 'OneToOne' || ($join['unique'] ?? false);
                    $made['onDelete'] = strtolower($join['onDelete'] ?? 'restrict');
                    $this->owning[$field] = $made;
                }
                continue 2;
            }
            if ($marks !== []) {
                \TlaPhp\unsupported('The mapping #[' . array_key_first($marks) . "] of {$class}::\${$property} is not modelled");
            }
        }
    }
    public bool $makesToken = false;

    /** Whether the database numbers the row when it is inserted. */
    public function usesIdentity(): bool { return $this->isGenerated && !$this->usesSequence(); }
    /** Whether the key is a number that a sequence gives before that, as Doctrine decides for PostgreSQL. */
    public function usesSequence(): bool
    {
        static $isDefault = null;
        if (!$this->isGenerated || $this->strategy === 'IDENTITY' || !\TlaPhp\Php\Db::isPostgres()) {
            return false;
        }
        if ($this->strategy === 'SEQUENCE') {
            return true;
        }
        if ($isDefault === null) {
            $preferences = ModelledConfiguration::orm()['identity_generation_preferences'] ?? [];
            $given = $preferences['Doctrine\\DBAL\\Platforms\\PostgreSQLPlatform'] ?? null;
            // DBAL 3 took sequences when nothing said otherwise.
            $isDefault = $given === null ? version_compare(ltrim(\TlaPhp\version_of('doctrine/dbal') ?? '4', 'v'), '4', '<') : in_array($given, ['sequence', 'SEQUENCE', 2], true);
        }
        return $isDefault;
    }
    /** What a generator of the application or of Symfony gives. */
    public function makeId(EntityManager $manager, object $entity): mixed
    {
        $generator = ltrim((string) $this->generator, '\\');
        if ($generator !== '' && class_exists($generator) && !str_starts_with($generator, 'Symfony\\') && !str_starts_with($generator, 'Ramsey\\')) {
            return \TlaPhp\Php\Container::get()->make($generator)->generateId($manager, $entity);
        }
        if ($generator === '' && $this->get($entity, $this->id) !== null) {
            return $this->get($entity, $this->id);
        }
        $isUlid = str_contains(strtolower($generator), 'ulid') || $this->fields[$this->id]['type'] === 'ulid';
        return self::fromStore($isUlid ? (string) new \Symfony\Component\Uid\Ulid() : (string) \Symfony\Component\Uid\Uuid::v7(), $this->fields[$this->id]);
    }

    private static function typeOf(?string $type, array $column): string
    {
        if ($type !== null && enum_exists($type)) {
            return is_int($type::cases()[0]->value) ? 'integer' : 'string';
        }
        return match (strtolower(ltrim((string) $type, '\\'))) {
            'int' => 'integer', 'bool' => 'boolean', 'float' => 'float', 'array' => 'json',
            'datetimeimmutable', 'datetimeinterface' => 'datetime_immutable', 'datetime' => 'datetime',
            // DBAL 4.3 has a type for it. Before that it was kept as a text, and could not be read into the property.
            'bcmath\number' => version_compare(ltrim(\TlaPhp\version_of('doctrine/dbal') ?? '4.3', 'v'), '4.3', '>=') ? 'number' : 'string',
            default => 'string',
        };
    }

    /** The room of the column that Doctrine makes for MySQL. */
    private static function measure(array $field): array
    {
        $kind = \Doctrine\DBAL\Types\ModelledTypes::kindOf($field['type']);
        if (\Doctrine\DBAL\Types\ModelledTypes::isCitext($field['type'])) {
            return \TlaPhp\column_size('citext');
        }
        return match ($kind) {
            'text' => $field['length'] === null ? [] : \TlaPhp\column_size(match (true) { $field['length'] <= 255 => 'tinytext', $field['length'] <= 65535 => 'text', $field['length'] <= 16777215 => 'mediumtext', default => 'longtext' }),
            'string', 'ascii_string' => \TlaPhp\column_size('varchar', $field['length'], $field['collation'] ?? null),
            'guid' => \TlaPhp\column_size('char', 36),
            'decimal' => \TlaPhp\column_size('decimal', $field['precision']),
            'integer', 'smallint', 'bigint', 'boolean' => \TlaPhp\column_size($kind),
            default => [],
        };
    }
    /** ASC or DESC, which may be given as an enum. */
    public static function direction_(mixed $order): string { return is_string($order) ? $order : ($order->name === 'Descending' ? 'DESC' : 'ASC'); }
    /** The time of the insert, when that is what the column says. */
    private static function default_(mixed $default, string $type): mixed
    {
        $isNow = is_object($default) ? str_starts_with($default::class, 'Doctrine\DBAL\Schema\DefaultExpression\Current') : is_string($default) && preg_match('/^(date|time)/', $type) === 1 && preg_match('/^(CURRENT_(TIMESTAMP|DATE|TIME)|now)(\(\d*\))?$/i', $default) === 1;
        return $isNow ? ['now'] : ($default instanceof \BackedEnum ? $default->value : (is_object($default) ? \TlaPhp\unsupported('A default of the class ' . $default::class . ' is not modelled') : $default));
    }
    /** @return array{string, array<string, mixed>, array<string, mixed>} for Rows::add(): the table, the values by column, and those that the properties start with */
    public function rowOf_(array $values): array
    {
        $row = $defaults = [];
        $plain = fn (mixed $value) => is_object($value) && ModelledMapping::isEntity($value::class) ? self::of($value)->idOf($value) : $value;
        foreach ($values as $name => $value) {
            if (isset($this->fields[$name])) {
                $row[$this->fields[$name]['column']] = $this->toColumn_($name, $value);
            } elseif (isset($this->owning[$name])) {
                $row[$this->owning[$name]['column']] = $plain($value);
            } elseif (isset($this->storeTypes()[$name])) {
                $row[$name] = $plain($value);
            } else {
                \TlaPhp\invalid("Rows::add() got {$name}, which is no property with a column, nor a column, of {$this->class}");
            }
        }
        $new = \TlaPhp\construct($this->class, null);
        foreach ($this->fields as $name => $field) {
            $value = $field['embedded'] !== null || $name === $this->id || \TlaPhp\uninitialized($new, $name) ? null : \TlaPhp\read_property($new, $name);
            if ($value === null && !$field['nullable'] && $field['enum'] !== null) {
                $value = $field['enum']::cases()[0];
            }
            if ($value !== null) {
                $defaults[$field['column']] = $this->toColumn_($name, $value);
            }
        }
        return [$this->table, $row, $defaults];
    }
    private function toColumn_(string $name, mixed $value): mixed { return $value === null ? null : self::toStore($value, $this->fields[$name]['type']); }
    public function storeTypes(): array
    {
        $columns = [];
        foreach ($this->fields as $name => $field) {
            $type = match (\Doctrine\DBAL\Types\ModelledTypes::kindOf($field['type'])) {
                'integer', 'smallint', 'bigint', 'boolean' => 'int',
                'decimal' => 'decimal', 'float', 'smallfloat' => 'float',
                'datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable' => 'datetime',
                'date', 'date_immutable' => 'date',
                default => 'string',
            };
            $columns[$field['column']] = ['type' => $type, 'nullable' => $field['nullable'], 'default' => $field['default'], 'unsigned' => $field['unsigned'], 'scale' => $field['scale']] + self::measure($field);
        }
        foreach ($this->owning as $relation) {
            $target = self::of($relation['target']);
            $columns[$relation['column']] = ['type' => in_array($target->fields[$target->id]['type'], ['integer', 'bigint', 'smallint'], true) ? 'int' : 'string', 'nullable' => $relation['nullable'], 'default' => null, 'unsigned' => false, 'scale' => 0] + self::measure($target->fields[$target->id]);
        }
        return $columns;
    }

    /** The unique indexes that the mapping names, in lower case. */
    public static array $indexes = [];
    public function declare(): void
    {
        $unique = $foreign = [];
        foreach ($this->fields as $field) {
            if ($field['unique']) {
                $unique[] = [$field['column']];
            }
        }
        foreach ($this->owning as $relation) {
            if ($relation['unique']) {
                $unique[] = [$relation['column']];
            }
            $target = self::of($relation['target']);
            $foreign[] = ['column' => $relation['column'], 'table' => $target->table, 'on' => $target->idColumn(), 'delete' => $relation['onDelete']];
        }
        foreach ($this->unique as [$columns, $fields, $options, $name]) {
            $columns ??= array_map($this->columnOf(...), $fields);
            if ($name !== null) {
                self::$indexes[] = strtolower($name);
            }
            // Doctrine leaves the condition out where the database has no such indexes, as MySQL.
            if ((isset($options['where']) && \TlaPhp\Php\Db::isPostgres()) || array_filter($options['lengths'] ?? []) !== []) {
                \TlaPhp\note('The unique index ' . ($name ?? implode(', ', $columns)) . " of {$this->table} is of a part of the rows or of the text, which is not modelled: rows that it refuses are accepted");
                continue;
            }
            $unique[] = $columns;
        }
        foreach ($unique as $columns) {
            // The name that Doctrine makes up, which it cuts where the database does.
            $name = 'uniq_' . implode('', array_map(fn ($part) => dechex(crc32($part)), [$this->table, ...$columns]));
            array_push(self::$indexes, substr($name, 0, 30), substr($name, 0, 63), substr($name, 0, 64));
        }
        \TlaPhp\op('declare', $this->table, $this->storeTypes(), $this->idColumn(), $unique, $foreign);
        foreach ($this->inverse as $name => $relation) {
            if ($relation['kind'] === 'ManyToMany' && $relation['mappedBy'] === null) {
                [$table, $own, $other] = $this->joinTable($name);
                $column = ['type' => 'string', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0];
                $target = self::of($relation['target']);
                $isInt = fn (self $mapping) => $mapping->fields[$mapping->id]['type'] === 'integer' ? ['type' => 'int'] + $column : $column;
                \TlaPhp\op('declare', $table, [$own => $isInt($this), $other => $isInt($target)], null, [[$own, $other]], [['column' => $own, 'table' => $this->table, 'on' => $this->idColumn(), 'delete' => 'cascade'], ['column' => $other, 'table' => $target->table, 'on' => $target->idColumn(), 'delete' => 'cascade']]);
            }
        }
    }

    /** @return array{string, string, string} the table of a many to many relation, the column of this side and that of the other */
    public function joinTable(string $property): array
    {
        $relation = $this->inverse[$property];
        $target = self::of($relation['target']);
        if ($relation['mappedBy'] !== null) {
            [$table, $own, $other] = $target->joinTable($relation['mappedBy']);
            return [$table, $other, $own];
        }
        $name = fn (self $mapping) => strtolower(self::columnName(substr($mapping->class, (strrpos($mapping->class, '\\') ?: -1) + 1)));
        return [$relation['joinTable'] ?? $name($this) . '_' . $name($target), $relation['joinColumn'] ?? $name($this) . '_id', $relation['inverseColumn'] ?? $name($target) . '_id'];
    }

    public function idColumn(): string { return $this->fields[$this->id]['column']; }
    /** The column of a field or relation. */
    public function columnOf(string $name): string
    {
        return $this->fields[$name]['column'] ?? $this->owning[$name]['column'] ?? throw new \Doctrine\ORM\Persisters\Exception\UnrecognizedField("Unrecognized field: {$this->class}::\${$name}");
    }

    // Values

    public static function toStore(mixed $value, string $type): mixed { return $value instanceof \BackedEnum ? $value->value : \Doctrine\DBAL\Types\ModelledTypes::toStore($value, $type); }
    public static function fromStore(mixed $value, array $field): mixed
    {
        if ($field['enum'] !== null && $value !== null) {
            $made = fn ($one) => $one instanceof \BackedEnum ? $one : $field['enum']::from($one);
            $value = in_array($field['type'], ['json', 'jsonb', 'simple_array'], true) ? \Doctrine\DBAL\Types\ModelledTypes::fromStore($value, $field['type']) : $value;
            return is_array($value) ? array_map($made, $value) : $made($value);
        }
        return \Doctrine\DBAL\Types\ModelledTypes::fromStore($value, $field['type']);
    }
    public function get(object $entity, string $field): mixed
    {
        foreach (isset($this->fields[$field]) ? $this->fields[$field]['path'] : [$field] as $property) {
            if ($entity === null) {
                return null;
            }
            $entity = \TlaPhp\read_property($entity, $property);
        }
        return $entity;
    }
    /** As change sets have it: the value of an enum, not its case. */
    public function plain(object $entity, string $field): mixed
    {
        $value = $this->get($entity, $field);
        $plain = fn ($one) => $one instanceof \BackedEnum ? $one->value : $one;
        return $this->fields[$field]['enum'] === null ? $value : (is_array($value) ? array_map($plain, $value) : $plain($value));
    }
    public function set(object $entity, string $field, mixed $value): void
    {
        $path = $this->fields[$field]['path'] ?? [$field];
        while (count($path) > 1) {
            $property = array_shift($path);
            $inner = \TlaPhp\read_property($entity, $property);
            if ($inner === null) {
                $inner = \TlaPhp\construct($this->fields[$field]['embedded'], null);
                \TlaPhp\write_property($entity, $property, $inner);
            }
            $entity = $inner;
        }
        \TlaPhp\write_property($entity, $path[0], $value);
    }
    public function idOf(object $entity): mixed { $value = $this->get($entity, $this->id); return $value === null ? null : self::toStore($value, $this->fields[$this->id]['type']); }
}

/** A collection of a managed entity: it is read when something needs its elements. */
class PersistentCollection extends \Doctrine\Common\Collections\ModelledCollection
{
    private EntityManager $manager;
    private object $owner;
    private string $property;
    private bool $isLoaded = false;
    private array $snapshot = [];

    public function __construct($manager, $owner, $property) { [$this->manager, $this->owner, $this->property] = [$manager, $owner, $property]; }
    public function isInitialized(): bool { return $this->isLoaded; }
    public function initialize(): void { $this->load(); }
    /** In a message or a cache it has no manager any more: what was not read by then is empty. */
    public function __sleep(): array { return ['elements', 'isLoaded']; }
    protected function load(): void
    {
        if (!$this->isLoaded && isset($this->manager)) {
            $this->isLoaded = true;
            $added = $this->elements;
            $this->elements = $this->snapshot = $this->manager->readCollection_($this->owner, $this->property);
            foreach ($added as $element) {
                if (!in_array($element, $this->elements, true)) {
                    $this->elements[] = $element;
                }
            }
        }
    }
    /** On the side that owns the relation every row of it goes, whatever is added afterwards. */
    public function clear()
    {
        $relation = ModelledMapping::of($this->owner)->inverse[$this->property];
        if ($this->isLoaded && $this->elements === []) {
            return;
        }
        if ($relation['orphanRemoval']) {
            $this->load();
        }
        $this->elements = [];
        $this->isLoaded = true;
        if ($relation['kind'] === 'ManyToMany' && $relation['mappedBy'] === null) {
            $this->manager->getUnitOfWork()->scheduleCollectionDeletion($this);
            $this->snapshot = [];
        }
    }
    public function getOwner(): ?object { return $this->owner; }
    public function getMapping() { return \Doctrine\ORM\Mapping\ClassMetadata::of_(ModelledMapping::of($this->owner))->getAssociationMapping($this->property); }
    public function getTypeClass() { return \Doctrine\ORM\Mapping\ClassMetadata::of_(ModelledMapping::of(ModelledMapping::of($this->owner)->inverse[$this->property]['target'])); }
    public function isDirty(): bool { return $this->elements !== $this->snapshot; }
    public function getSnapshot(): array { return $this->snapshot; }
    public function takeSnapshot(): void { $this->snapshot = $this->elements; if (!$this->isLoaded) { $this->elements = []; } }
    public function getDeleteDiff(): array { return array_values(array_filter($this->snapshot, fn ($one) => !in_array($one, $this->elements, true))); }
    public function getInsertDiff(): array { return array_values(array_filter($this->elements, fn ($one) => !in_array($one, $this->snapshot, true))); }
    public function unwrap() { return new \Doctrine\Common\Collections\ArrayCollection($this->elements); }
    public function property_(): string { return $this->property; }
    /** For a query that brought the elements with it. */
    public function fill_(array $elements): void { $this->isLoaded = true; $this->elements = $this->snapshot = $elements; }
    /** What it has now, without reading the database. */
    public function current_(): array { return $this->elements; }
    public function forget_(int|string $key): void { unset($this->elements[$key]); }
}

/** As Internal\TopologicalSort: what an edge leads to comes first, and an optional edge gives way to a cycle. */
class ModelledOrder
{
    private array $nodes = [];
    private array $edges = [];
    private array $states = [];
    private array $sorted = [];
    public function __construct(array $entities) { foreach ($entities as $entity) { $this->nodes[\TlaPhp\oid($entity)] = $entity; $this->edges[\TlaPhp\oid($entity)] = []; } }
    public function has(object $entity): bool { return isset($this->nodes[\TlaPhp\oid($entity)]); }
    public function add(object $from, object $to, bool $isOptional): void
    {
        [$from, $to] = [\TlaPhp\oid($from), \TlaPhp\oid($to)];
        if (($this->edges[$from][$to] ?? null) !== false) {
            $this->edges[$from][$to] = $isOptional;
        }
    }
    /** @return list<object> */
    public function sort(): array
    {
        foreach ($this->nodes as $id => $_) {
            if ($this->visit($id) !== null) {
                throw new \RuntimeException('A cycle was detected while computing a topological sort for a graph.');
            }
        }
        return $this->sorted;
    }
    /** @return array{int, bool}|null the node that closes a cycle and whether the whole of it was seen, or null */
    private function visit(int $id): ?array
    {
        if (($this->states[$id] ?? null) === 'visiting') {
            return [$id, false];
        }
        if (($this->states[$id] ?? null) === 'visited') {
            return null;
        }
        $this->states[$id] = 'visiting';
        foreach ($this->edges[$id] as $next => $isOptional) {
            $cycle = $this->visit($next);
            if ($cycle === null || (!$cycle[1] && $isOptional)) {
                continue;
            }
            if (!$cycle[1]) {
                $this->states[$id] = null;
                $cycle[1] = $cycle[0] === $id;
            }
            return $cycle;
        }
        $this->states[$id] = 'visited';
        $this->sorted[] = $this->nodes[$id];
        return null;
    }
}

/** Who hears the events: the methods of the entity, then its listeners, then those of the event manager. */
class ModelledListeners
{
    /** @var array<string, array<string, list<array{string, string}>>> class and method of the listeners of an entity, by its class and event */
    private array $ofEntities = [];
    /** @var list<array{?string, string, ?string, ?string}>|null entity, listener, event and method, in order */
    private ?array $attached = null;
    /** @var array<string, object> */
    private array $made = [];
    public function __construct(private \Doctrine\Common\EventManager $events) {}

    public function has(string $event, ModelledMapping $mapping): bool
    {
        return isset($mapping->callbacks[ucfirst($event)]) || isset($this->of($mapping)[$event]) || $this->events->hasListeners($event);
    }
    public function tell(string $event, ModelledMapping $mapping, object $entity, object $args, bool $toAll = true): void
    {
        foreach ($mapping->callbacks[ucfirst($event)] ?? [] as $method) {
            \TlaPhp\call($entity, $method, [$args]);
        }
        foreach ($this->of($mapping)[$event] ?? [] as [$class, $method]) {
            $this->made[$class] ??= isset(self::services()[$class]) ? \TlaPhp\Php\Container::get()->make($class) : new $class();
            $this->made[$class]->$method($entity, $args);
        }
        if ($toAll) {
            $this->events->dispatchEvent($event, $args);
        }
    }
    /** The classes that are services, with what services.yaml says of them; none without Symfony. */
    public static function services(): array { return \TlaPhp\is_used('symfony.php') ? \Symfony\Component\DependencyInjection\ModelledServices::registered() : []; }

    private function of(ModelledMapping $mapping): array
    {
        if (isset($this->ofEntities[$mapping->class])) {
            return $this->ofEntities[$mapping->class];
        }
        $found = [];
        foreach ($mapping->listeners as $class) {
            $hasMarks = false;
            foreach (get_class_methods($class) as $method) {
                foreach (\TlaPhp\attributes($class, $method) as [$name]) {
                    if (str_starts_with($name, 'Doctrine\\ORM\\Mapping\\') && in_array(lcfirst(substr($name, 21)), Events::ALL_, true)) {
                        $hasMarks = true;
                        $found[lcfirst(substr($name, 21))][] = [$class, $method];
                    }
                }
            }
            foreach ($hasMarks ? [] : array_intersect(get_class_methods($class), Events::ALL_) as $method) {
                $found[$method][] = [$class, $method];
            }
        }
        foreach ($this->attached() as [$entity, $class, $event, $method]) {
            if (ltrim((string) $entity, '\\') !== $mapping->class) {
                continue;
            }
            foreach ($event === null ? array_intersect(get_class_methods($class), Events::ALL_) : [$event] as $one) {
                $called = $event === null ? $one : $method ?? (!method_exists($class, $one) && method_exists($class, '__invoke') ? '__invoke' : $one);
                $found[$one] = array_values(array_filter($found[$one] ?? [], fn ($other) => $other !== [$class, $called]));
                $found[$one][] = [$class, $called];
            }
        }
        return $this->ofEntities[$mapping->class] = $found;
    }
    private function attached(): array
    {
        if ($this->attached !== null) {
            return $this->attached;
        }
        $byPriority = [];
        foreach (self::tagged('doctrine.orm.entity_listener', 'Doctrine\\Bundle\\DoctrineBundle\\Attribute\\AsEntityListener', ['event', 'method', 'lazy', 'entityManager', 'entity', 'priority']) as [$class, $tag]) {
            $byPriority[$tag['priority'] ?? 0][] = [$tag['entity'] ?? null, $class, $tag['event'] ?? null, $tag['method'] ?? null];
        }
        krsort($byPriority);
        return $this->attached = array_merge([], ...$byPriority);
    }
    /** @return list<array{string, array<string, mixed>}> the services with a tag, given in services.yaml or by an attribute whose parameters these are */
    public static function tagged(string $tag, string $attribute, array $names): array
    {
        if (!\TlaPhp\is_used('symfony.php')) {
            return [];
        }
        $marked = \TlaPhp\classes_with($attribute);
        if ($marked === [] && !\TlaPhp\file_has('config/services.yaml', '/' . preg_quote($tag, '/') . '/')) {
            return [];
        }
        $found = [];
        foreach (self::services() as $class => ['autoconfigure' => $isAutomatic, 'tags' => $tags]) {
            foreach ($tags as $one) {
                if (($one['name'] ?? null) === $tag) {
                    $found[] = [$class, $one];
                }
            }
            foreach ($isAutomatic && in_array($class, $marked, true) ? \TlaPhp\attributes($class) : [] as [$name, $arguments]) {
                if ($name === $attribute) {
                    $given = [];
                    foreach ($arguments as $key => $value) {
                        $given[is_int($key) ? $names[$key] : $key] = $value;
                    }
                    if (isset($given['before']) || isset($given['after'])) {
                        \TlaPhp\unsupported("The listener {$class} is ordered with `before` or `after`, which is not modelled: use priorities");
                    }
                    $found[] = [$class, $given];
                }
            }
        }
        return $found;
    }
}

/** What changed and has to be written, in the order in which ORM 3 goes about it. */
class UnitOfWork
{
    const STATE_MANAGED = 1;
    const STATE_NEW = 2;
    const STATE_DETACHED = 3;
    const STATE_REMOVED = 4;

    /** @var array<string, array<string, object>> entities by class and key */
    public array $identities_ = [];
    /** @var array<int, array{object, ?array<string, mixed>}> managed entities by object id, with what they had when read or last looked at; null before that */
    public array $managed_ = [];
    /** @var array<int, object> */
    private array $inserts = [];
    /** @var array<int, object> */
    private array $updates = [];
    /** @var array<int, object> */
    private array $deletes = [];
    /** @var array<int, array{object, array}> */
    private array $extra = [];
    /** @var array<int, PersistentCollection> */
    private array $collections = [];
    /** @var array<int, PersistentCollection> collections that others took the place of */
    private array $replaced = [];
    /** @var array<int, object> */
    private array $orphans = [];
    /** @var array<int, array<string, mixed>> */
    private array $changeSets = [];
    /** @var array<int, array{string, string, object}> new entities behind relations that do not cascade */
    private array $unsaved = [];
    /** @var array<int, PersistentCollection> */
    private array $visited = [];
    /** @var array<int, array<int|string, true>> elements that were deleted, by collection */
    private array $gone = [];

    public function __construct(private EntityManager $manager, private ModelledListeners $listeners, private \Doctrine\Common\EventManager $events) {}

    // What listeners ask

    public function &getEntityChangeSet(object $entity): array
    {
        $none = [];
        $id = \TlaPhp\oid($entity);
        if (!isset($this->changeSets[$id])) {
            return $none;
        }
        return $this->changeSets[$id];
    }
    public function getEntityState(object $entity, ?int $assume = null): int
    {
        $id = \TlaPhp\oid($entity);
        return match (true) {
            isset($this->deletes[$id]) => self::STATE_REMOVED,
            isset($this->managed_[$id]) => self::STATE_MANAGED,
            $assume !== null => $assume,
            ModelledMapping::of($entity)->idOf($entity) === null => self::STATE_NEW,
            ModelledMapping::of($entity)->isGenerated => self::STATE_DETACHED,
            default => \TlaPhp\unsupported('getEntityState() of an entity with a key of its own is not modelled'),
        };
    }
    public function getOriginalEntityData(object $entity): array { return $this->managed_[\TlaPhp\oid($entity)][1] ?? []; }
    public function setOriginalEntityData(object $entity, array $data): void { $this->managed_[\TlaPhp\oid($entity)] = [$entity, $data]; }
    public function setOriginalEntityProperty(int $oid, string $property, mixed $value): void { $this->managed_[$oid][1][$property] = $value; }
    public function getScheduledEntityInsertions(): array { return $this->inserts; }
    public function getScheduledEntityUpdates(): array { return $this->updates; }
    public function getScheduledEntityDeletions(): array { return $this->deletes; }
    public function getScheduledCollectionUpdates(): array { return $this->collections; }
    public function getScheduledCollectionDeletions(): array { return $this->replaced; }
    public function isScheduledForInsert(object $entity): bool { return isset($this->inserts[\TlaPhp\oid($entity)]); }
    public function isScheduledForUpdate(object $entity): bool { return isset($this->updates[\TlaPhp\oid($entity)]); }
    public function isScheduledForDelete(object $entity): bool { return isset($this->deletes[\TlaPhp\oid($entity)]); }
    public function isEntityScheduled(object $entity): bool { return $this->isScheduledForInsert($entity) || $this->isScheduledForUpdate($entity) || $this->isScheduledForDelete($entity); }
    public function isInIdentityMap(object $entity): bool { return in_array($entity, $this->identities_[$entity::class] ?? [], true); }
    public function getIdentityMap(): array { return $this->identities_; }
    public function size(): int { return array_sum(array_map(count(...), $this->identities_)); }
    public function tryGetById(mixed $id, string $rootClassName): object|false { return $this->identities_[$rootClassName][(string) (is_array($id) ? reset($id) : $id)] ?? false; }
    public function getEntityIdentifier(object $entity): array { $mapping = ModelledMapping::of($entity); return [$mapping->id => $mapping->get($entity, $mapping->id)]; }
    public function getSingleIdentifierValue(object $entity): mixed { $mapping = ModelledMapping::of($entity); return $mapping->get($entity, $mapping->id); }
    public function isUninitializedObject(mixed $obj): bool { return $obj instanceof PersistentCollection ? !$obj->isInitialized() : is_object($obj) && \TlaPhp\is_lazy($obj); }
    public function initializeObject(object $obj): void { $this->manager->initializeObject($obj); }
    public function markReadOnly(object $object): void { \TlaPhp\unsupported('markReadOnly() is not modelled'); }
    public function propertyChanged(object $sender, string $propertyName, mixed $oldValue, mixed $newValue): void
    {
        if (isset($this->managed_[\TlaPhp\oid($sender)])) {
            $this->changeSets[\TlaPhp\oid($sender)][$propertyName] = [$oldValue, $newValue];
        }
    }

    // Scheduling

    public function scheduleForUpdate(object $entity): void
    {
        $id = \TlaPhp\oid($entity);
        if (isset($this->deletes[$id])) {
            throw new ORMInvalidArgumentException('Removed entity ' . $entity::class . ' cannot be scheduled for update');
        }
        if (!isset($this->inserts[$id])) {
            $this->updates[$id] = $entity;
        }
    }
    public function scheduleExtraUpdate(object $entity, array $changeset): void
    {
        $id = \TlaPhp\oid($entity);
        $this->extra[$id] = [$entity, $changeset + ($this->extra[$id][1] ?? [])];
    }
    public function scheduleCollectionDeletion(PersistentCollection $coll): void { unset($this->collections[\TlaPhp\oid($coll)]); $this->replaced[\TlaPhp\oid($coll)] = $coll; }
    public function scheduleOrphanRemoval(object $entity): void { $this->orphans[\TlaPhp\oid($entity)] = $entity; }
    public function cancelOrphanRemoval(object $entity): void { unset($this->orphans[\TlaPhp\oid($entity)]); }
    public function scheduleForDelete(object $entity): void { $this->deletes[\TlaPhp\oid($entity)] = $entity; }
    public function clear(): void { $this->identities_ = $this->managed_ = $this->inserts = $this->deletes = []; $this->cleanUp(); }
    public function detach(object $entity): void
    {
        $mapping = ModelledMapping::of($entity);
        $id = \TlaPhp\oid($entity);
        unset($this->identities_[$mapping->class][(string) $mapping->idOf($entity)], $this->managed_[$id], $this->inserts[$id], $this->deletes[$id], $this->updates[$id]);
    }

    public function persist(object $entity): void { $visited = []; $this->doPersist($entity, $visited); }
    private function doPersist(object $entity, array &$visited): void
    {
        $id = \TlaPhp\oid($entity);
        if (isset($visited[$id])) {
            return;
        }
        $visited[$id] = true;
        if (isset($this->deletes[$id])) {
            unset($this->deletes[$id]);
        } elseif (!isset($this->managed_[$id])) {
            $this->persistNew($entity);
        }
        if (\TlaPhp\is_lazy($entity)) {
            return;
        }
        $mapping = ModelledMapping::of($entity);
        foreach ([...$mapping->owning, ...$mapping->inverse] as $name => $relation) {
            if (array_intersect(['persist', 'all'], $relation['cascade']) !== []) {
                foreach (self::related($entity, $name) as $other) {
                    $this->doPersist($other, $visited);
                }
            }
        }
    }
    private function persistNew(object $entity): void
    {
        $mapping = ModelledMapping::of($entity);
        $id = \TlaPhp\oid($entity);
        if ($this->listeners->has('prePersist', $mapping)) {
            $this->listeners->tell('prePersist', $mapping, $entity, new Event\PrePersistEventArgs($entity, $this->manager));
        }
        if ($mapping->makesToken) {
            $mapping->set($entity, $mapping->id, $mapping->makeId($this->manager, $entity));
        } elseif ($mapping->isGenerated && $mapping->usesSequence()) {
            $mapping->set($entity, $mapping->id, ModelledMapping::fromStore(\TlaPhp\op('next_number', "{$mapping->table}_{$mapping->idColumn()}_seq"), $mapping->fields[$mapping->id]));
        }
        $this->managed_[$id] = [$entity, null];
        $this->inserts[$id] = $entity;
        if (!$mapping->usesIdentity() && $mapping->idOf($entity) !== null) {
            $this->identities_[$mapping->class][(string) $mapping->idOf($entity)] ??= $entity;
        }
    }
    /** @return list<object> what a relation has now, without reading the database */
    private static function related(object $entity, string $name): array
    {
        $value = \TlaPhp\read_property($entity, $name);
        return match (true) {
            $value === null => [],
            $value instanceof PersistentCollection => array_values($value->current_()),
            $value instanceof \Doctrine\Common\Collections\Collection => $value->toArray(),
            default => [$value],
        };
    }

    public function remove(object $entity): void { $visited = []; $this->doRemove($entity, $visited); }
    /** What cascades first, then the entity: preRemove, and a removal that is scheduled or, for a new one, forgotten. */
    private function doRemove(object $entity, array &$visited): void
    {
        $id = \TlaPhp\oid($entity);
        if (isset($visited[$id])) {
            return;
        }
        $visited[$id] = true;
        $mapping = ModelledMapping::of($entity);
        if (!isset($this->inserts[$id])) {
            if (!isset($this->managed_[$id]) && $mapping->isGenerated && $mapping->get($entity, $mapping->id) === null) {
                return;
            }
            $this->manager->needManaged_($entity);
            \TlaPhp\wake($entity);
        }
        foreach ([...$mapping->owning, ...$mapping->inverse] as $name => $relation) {
            if (array_intersect(['remove', 'all'], $relation['cascade']) !== [] || $relation['orphanRemoval']) {
                $value = \TlaPhp\read_property($entity, $name);
                foreach ($value instanceof \Doctrine\Common\Collections\Collection ? $value->toArray() : ($value === null ? [] : [$value]) as $other) {
                    $this->doRemove($other, $visited);
                }
            }
        }
        if (isset($this->deletes[$id])) {
            return;
        }
        if ($this->listeners->has('preRemove', $mapping)) {
            $this->listeners->tell('preRemove', $mapping, $entity, new Event\PreRemoveEventArgs($entity, $this->manager));
        }
        if (isset($this->inserts[$id])) {
            unset($this->inserts[$id], $this->managed_[$id]);
            return;
        }
        $this->deletes[$id] = $entity;
    }

    // Changes

    /** @return array<string, mixed> what an entity has, as Doctrine compares it: neither a key the database gives nor the version */
    public function values_(ModelledMapping $mapping, object $entity, bool $wraps = true): array
    {
        $values = [];
        foreach ($mapping->fields as $name => $_) {
            if ($name !== $mapping->version && ($name !== $mapping->id || !$mapping->usesIdentity())) {
                $values[$name] = $mapping->plain($entity, $name);
            }
        }
        foreach ($mapping->owning as $name => $_) {
            $values[$name] = \TlaPhp\read_property($entity, $name);
        }
        foreach ($wraps ? $mapping->inverse : [] as $name => $relation) {
            $value = \TlaPhp\read_property($entity, $name);
            if ($relation['kind'] !== 'OneToOne' && $value !== null && !($value instanceof PersistentCollection && $value->getOwner() === $entity)) {
                $collection = new PersistentCollection($this->manager, $entity, $name);
                $collection->fill_([]);
                foreach ($value instanceof \Doctrine\Common\Collections\Collection ? $value->toArray() : $value as $element) {
                    $collection->add($element);
                }
                \TlaPhp\write_property($entity, $name, $collection);
                $value = $collection;
            }
            $values[$name] = $value;
        }
        return $values;
    }
    /** Since ORM 3.8 an object that is stored the same is not a change. */
    private static function isSame(array $field, mixed $before, mixed $now): bool
    {
        static $compares = null;
        $compares ??= !\TlaPhp\file_has('vendor/doctrine/orm/src/UnitOfWork.php', '/./') || \TlaPhp\file_has('vendor/doctrine/orm/src/UnitOfWork.php', '/isSameConvertedDatabaseValue/');
        return $compares && is_object($before) && is_object($now) && ModelledMapping::toStore($before, $field['type']) === ModelledMapping::toStore($now, $field['type']);
    }

    public function computeChangeSets(): void
    {
        foreach ($this->inserts as $entity) {
            $this->computeChangeSet(null, $entity);
        }
        foreach ($this->managed_ as $id => [$entity]) {
            if (!\TlaPhp\is_lazy($entity) && !isset($this->inserts[$id]) && !isset($this->deletes[$id]) && isset($this->managed_[$id])) {
                $this->computeChangeSet(null, $entity);
            }
        }
    }
    public function computeChangeSet($class, object $entity): void
    {
        $mapping = ModelledMapping::of($entity);
        $id = \TlaPhp\oid($entity);
        if ($this->listeners->has('preFlush', $mapping)) {
            $this->listeners->tell('preFlush', $mapping, $entity, new Event\PreFlushEventArgs($this->manager), false);
        }
        $now = $this->values_($mapping, $entity);
        $before = $this->managed_[$id][1] ?? null;
        $changes = [];
        if ($before === null) {
            foreach ($now as $name => $value) {
                if (!isset($mapping->inverse[$name])) {
                    $changes[$name] = [null, $value];
                }
            }
            $this->managed_[$id] = [$entity, $now];
            $this->changeSets[$id] = $changes;
        } else {
            foreach ($now as $name => $value) {
                $old = $before[$name] ?? null;
                if ($old === $value) {
                    continue;
                }
                if (isset($mapping->fields[$name])) {
                    if (!self::isSame($mapping->fields[$name], $old, $value)) {
                        $changes[$name] = [$old, $value];
                    }
                    continue;
                }
                if ($old instanceof PersistentCollection) {
                    $this->replaced[\TlaPhp\oid($old)] = $old;
                    $changes[$name] = $old;
                    continue;
                }
                if (isset($mapping->owning[$name])) {
                    $changes[$name] = [$old, $value];
                }
                if ($old !== null && ($mapping->owning[$name] ?? $mapping->inverse[$name])['orphanRemoval']) {
                    $this->scheduleOrphanRemoval($old);
                }
            }
            if ($changes !== []) {
                $this->changeSets[$id] = $changes;
                $this->managed_[$id][1] = $now;
                $this->updates[$id] = $entity;
            }
        }
        foreach ([...$mapping->owning, ...$mapping->inverse] as $name => $relation) {
            $value = \TlaPhp\read_property($entity, $name);
            if ($value === null) {
                continue;
            }
            $this->computeRelation($mapping, $name, $relation, $value);
            if (!isset($this->changeSets[$id]) && $relation['kind'] === 'ManyToMany' && $relation['mappedBy'] === null && $value->isDirty()) {
                $this->changeSets[$id] = [];
                $this->managed_[$id][1] = $now;
                $this->updates[$id] = $entity;
            }
        }
    }
    private function computeRelation(ModelledMapping $mapping, string $name, array $relation, object $value): void
    {
        $isCollection = $value instanceof PersistentCollection;
        if (!$isCollection && \TlaPhp\is_lazy($value)) {
            return;
        }
        if ($isCollection && $value->isDirty()) {
            $this->collections[\TlaPhp\oid($value)] = $this->visited[\TlaPhp\oid($value)] = $value;
            if ($relation['orphanRemoval']) {
                foreach ($value->getDeleteDiff() as $old) {
                    if (isset($this->managed_[\TlaPhp\oid($old)]) && !isset($this->deletes[\TlaPhp\oid($old)])) {
                        $this->scheduleOrphanRemoval($old);
                    }
                }
            }
        }
        foreach ($isCollection ? $value->current_() : [$value] as $key => $other) {
            $id = \TlaPhp\oid($other);
            if (isset($this->deletes[$id])) {
                if ($isCollection) {
                    $this->visited[\TlaPhp\oid($value)] = $value;
                    $this->gone[\TlaPhp\oid($value)][$key] = true;
                }
            } elseif (!isset($this->managed_[$id])) {
                if (array_intersect(['persist', 'all'], $relation['cascade']) === []) {
                    $this->unsaved[$id] = [$mapping->class, $name, $other];
                } else {
                    $this->persistNew($other);
                    $this->computeChangeSet(null, $other);
                }
            }
        }
    }
    public function recomputeSingleEntityChangeSet($class, object $entity): void
    {
        $id = \TlaPhp\oid($entity);
        if (!isset($this->managed_[$id]) || isset($this->deletes[$id])) {
            throw new ORMInvalidArgumentException('Entity ' . $entity::class . ' is not managed. An entity is managed if its fetched from the database or registered as new through EntityManager#persist');
        }
        if ($this->managed_[$id][1] === null) {
            throw new \RuntimeException('Cannot call recomputeSingleEntityChangeSet before computeChangeSet on an entity.');
        }
        $mapping = ModelledMapping::of($entity);
        $now = $this->values_($mapping, $entity, false);
        $changes = [];
        foreach ($now as $name => $value) {
            $old = $this->managed_[$id][1][$name] ?? null;
            if ($old !== $value && !(isset($mapping->fields[$name]) && self::isSame($mapping->fields[$name], $old, $value))) {
                $changes[$name] = [$old, $value];
            }
        }
        if ($changes === []) {
            return;
        }
        if (isset($this->changeSets[$id])) {
            foreach ($changes as $name => $change) {
                $this->changeSets[$id][$name] = $change;
            }
        } elseif (!isset($this->inserts[$id])) {
            $this->changeSets[$id] = $changes;
            $this->updates[$id] = $entity;
        }
        $this->managed_[$id][1] = $now + $this->managed_[$id][1];
    }

    // Writing

    /** Writes every change in one transaction. An error closes the entity manager. */
    public function commit(): void
    {
        $this->events->dispatchEvent('preFlush', new Event\PreFlushEventArgs($this->manager));
        $this->computeChangeSets();
        if ($this->inserts === [] && $this->deletes === [] && $this->updates === [] && $this->collections === [] && $this->replaced === [] && $this->orphans === []) {
            $this->events->dispatchEvent('onFlush', new Event\OnFlushEventArgs($this->manager));
            $this->events->dispatchEvent('postFlush', new Event\PostFlushEventArgs($this->manager));
            $this->cleanUp();
            return;
        }
        $unsaved = array_diff_key($this->unsaved, $this->inserts);
        $this->unsaved = [];
        if ($unsaved !== []) {
            [$class, $name, $other] = reset($unsaved);
            $target = [...ModelledMapping::of($class)->owning, ...ModelledMapping::of($class)->inverse][$name]['target'];
            throw new ORMInvalidArgumentException("A new entity was found through the relationship '{$class}#{$name}' that was not configured to cascade persist operations for entity: " . ($other instanceof \Stringable ? (string) $other : $other::class) . ". To solve this issue: Either explicitly call EntityManager#persist() on this unknown entity or configure cascade persist this association in the mapping for example #[ORM\ManyToOne(..., cascade: ['persist'])]." . ($other instanceof \Stringable ? '' : " If you cannot find out which entity causes the problem implement '{$target}#__toString()' to get a clue."));
        }
        foreach ($this->orphans as $orphan) {
            $this->remove($orphan);
        }
        $this->events->dispatchEvent('onFlush', new Event\OnFlushEventArgs($this->manager));
        $connection = $this->manager->getConnection();
        $connection->beginTransaction();
        $isDone = false;
        try {
            foreach ($this->replaced as $collection) {
                $this->deleteCollection($collection);
            }
            $this->executeInserts();
            $this->executeUpdates();
            foreach ($this->extra as $id => [$entity, $changes]) {
                $this->changeSets[$id] = $changes;
                $this->updateOne(ModelledMapping::of($entity), $entity);
            }
            $this->extra = [];
            foreach ($this->collections as $collection) {
                $this->updateCollection($collection);
            }
            $this->executeDeletions();
            $connection->commit();
            $isDone = true;
        } finally {
            if (!$isDone) {
                $this->manager->close();
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            }
        }
        foreach ($this->visited as $id => $collection) {
            foreach ($this->gone[$id] ?? [] as $key => $_) {
                $collection->forget_($key);
            }
            $collection->takeSnapshot();
        }
        $this->events->dispatchEvent('postFlush', new Event\PostFlushEventArgs($this->manager));
        $this->cleanUp();
    }
    private function cleanUp(): void
    {
        $this->inserts = $this->updates = $this->deletes = $this->extra = $this->collections = $this->replaced = $this->orphans = $this->changeSets = $this->unsaved = $this->visited = $this->gone = [];
    }
    private function executeInserts(): void
    {
        $order = new ModelledOrder($this->inserts);
        foreach ($this->inserts as $entity) {
            foreach (ModelledMapping::of($entity)->owning as $name => $relation) {
                $other = \TlaPhp\read_property($entity, $name);
                if ($other !== null && $order->has($other) && !($other === $entity && !ModelledMapping::of($entity)->isGenerated && !ModelledMapping::of($entity)->makesToken)) {
                    $order->add($entity, $other, $relation['nullable']);
                }
            }
        }
        $written = [];
        foreach ($order->sort() as $entity) {
            $mapping = ModelledMapping::of($entity);
            unset($this->inserts[\TlaPhp\oid($entity)]);
            $this->insertOne($mapping, $entity);
            if ($this->listeners->has('postPersist', $mapping)) {
                $written[] = [$mapping, $entity];
            }
        }
        // Once all have their rows and keys.
        foreach ($written as [$mapping, $entity]) {
            $this->listeners->tell('postPersist', $mapping, $entity, new Event\PostPersistEventArgs($entity, $this->manager));
        }
    }
    /** By class name, then by key as text. */
    private function executeUpdates(): void
    {
        $updates = array_values($this->updates);
        usort($updates, fn ($a, $b) => strcmp($a::class, $b::class) ?: strcmp((string) ModelledMapping::of($a)->idOf($a), (string) ModelledMapping::of($b)->idOf($b)));
        foreach ($updates as $entity) {
            $mapping = ModelledMapping::of($entity);
            $id = \TlaPhp\oid($entity);
            if ($this->listeners->has('preUpdate', $mapping)) {
                $changes = [];
                if (isset($this->changeSets[$id])) {
                    $changes = &$this->changeSets[$id];
                }
                $this->listeners->tell('preUpdate', $mapping, $entity, new Event\PreUpdateEventArgs($entity, $this->manager, $changes));
                unset($changes);
                $this->recomputeSingleEntityChangeSet(null, $entity);
            }
            if (($this->changeSets[$id] ?? []) !== []) {
                $this->updateOne($mapping, $entity);
            }
            unset($this->updates[$id]);
            if ($this->listeners->has('postUpdate', $mapping)) {
                $this->listeners->tell('postUpdate', $mapping, $entity, new Event\PostUpdateEventArgs($entity, $this->manager));
            }
        }
    }
    private function executeDeletions(): void
    {
        $order = new ModelledOrder($this->deletes);
        foreach ($this->deletes as $entity) {
            foreach (ModelledMapping::of($entity)->owning as $name => $relation) {
                $other = \TlaPhp\read_property($entity, $name);
                if ($other !== null && $other !== $entity && $relation['onDelete'] !== 'set null' && $order->has($other)) {
                    $order->add($other, $entity, $relation['onDelete'] === 'cascade');
                }
            }
        }
        $deleted = [];
        // The row goes by its key alone, as BasicEntityPersister::delete() does: a changed version does not stop it.
        foreach ($order->sort() as $entity) {
            $mapping = ModelledMapping::of($entity);
            $id = \TlaPhp\oid($entity);
            unset($this->identities_[$mapping->class][(string) $mapping->idOf($entity)]);
            Connection::perform('statement', ['kind' => 'delete', 'table' => $mapping->table, 'alias' => $mapping->table, 'where' => ['op', '=', ['col', $mapping->idColumn()], ['val', $mapping->idOf($entity)]]]);
            unset($this->deletes[$id], $this->managed_[$id]);
            if (($mapping->isGenerated || $mapping->makesToken) && !$mapping->isReadonlyId) {
                $mapping->set($entity, $mapping->id, null);
            }
            if ($this->listeners->has('postRemove', $mapping)) {
                $deleted[] = [$mapping, $entity];
            }
        }
        foreach ($deleted as [$mapping, $entity]) {
            $this->listeners->tell('postRemove', $mapping, $entity, new Event\PostRemoveEventArgs($entity, $this->manager));
        }
    }

    /** @return array<string, mixed> the columns that a change set writes */
    private function row(ModelledMapping $mapping, object $entity, bool $isNew): array
    {
        $row = [];
        foreach ($this->changeSets[\TlaPhp\oid($entity)] ?? [] as $name => $change) {
            if (isset($mapping->fields[$name])) {
                $field = $mapping->fields[$name];
                if ($field[$isNew ? 'insertable' : 'updatable'] && $name !== $mapping->version) {
                    $row[$field['column']] = ModelledMapping::toStore($change[1], $field['type']);
                }
            } elseif (isset($mapping->owning[$name])) {
                $other = $change[1];
                if ($other !== null && isset($this->inserts[\TlaPhp\oid($other)])) {
                    // It has no row yet: the column is written after all of them have.
                    $this->scheduleExtraUpdate($entity, [$name => [null, $other]]);
                    $other = null;
                }
                $row[$mapping->owning[$name]['column']] = $other === null ? null : ModelledMapping::of($other)->idOf($other);
            }
        }
        return $row;
    }
    private function insertOne(ModelledMapping $mapping, object $entity): void
    {
        $row = $this->row($mapping, $entity, true);
        if ($mapping->version !== null) {
            // The database gives the first version.
            $isTime = str_starts_with($mapping->fields[$mapping->version]['type'], 'datetime');
            $row[$mapping->fields[$mapping->version]['column']] = $isTime ? now_() : 1;
            $mapping->set($entity, $mapping->version, $isTime ? new \DateTime('now') : 1);
        }
        $this->manager->getConnection()->insert($mapping->table, $row);
        if ($mapping->usesIdentity()) {
            $mapping->set($entity, $mapping->id, ModelledMapping::fromStore($this->manager->getConnection()->lastInsertId(), $mapping->fields[$mapping->id]));
        }
        $this->identities_[$mapping->class][(string) $mapping->idOf($entity)] = $entity;
    }
    private function updateOne(ModelledMapping $mapping, object $entity): void
    {
        $row = $this->row($mapping, $entity, false);
        if ($row === []) {
            return;
        }
        $set = array_map(fn ($value) => ['val', $value], $row);
        $where = ['op', '=', ['col', $mapping->idColumn()], ['val', $mapping->idOf($entity)]];
        if ($mapping->version !== null) {
            $column = $mapping->fields[$mapping->version]['column'];
            $before = $mapping->get($entity, $mapping->version);
            $isTime = str_starts_with($mapping->fields[$mapping->version]['type'], 'datetime');
            $where = ['and', $where, ['op', '=', ['col', $column], ['val', ModelledMapping::toStore($before, $mapping->fields[$mapping->version]['type'])]]];
            $set[$column] = $isTime ? ['val', now_()] : ['op', '+', ['col', $column], ['val', 1]];
        }
        $count = Connection::perform('statement', ['kind' => 'update', 'table' => $mapping->table, 'alias' => $mapping->table, 'set' => $set, 'where' => $where]);
        if ($mapping->version !== null) {
            if ($count === 0) {
                $exception = new OptimisticLockException('The optimistic lock on an entity failed.');
                $exception->entity_ = $entity;
                throw $exception;
            }
            $mapping->set($entity, $mapping->version, $isTime ? new \DateTime('now') : $before + 1);
        }
    }
    /** The rows of a many to many table that were added to a collection or taken from it. */
    private function updateCollection(PersistentCollection $collection): void
    {
        $owner = $collection->getOwner();
        $mapping = ModelledMapping::of($owner);
        $relation = $mapping->inverse[$collection->property_()];
        if ($relation['kind'] !== 'ManyToMany' || $relation['mappedBy'] !== null) {
            return;
        }
        [$table, $own, $other] = $mapping->joinTable($collection->property_());
        $row = fn ($element) => [$own => $mapping->idOf($owner), $other => ModelledMapping::of($element)->idOf($element)];
        foreach ($collection->getDeleteDiff() as $element) {
            $this->manager->getConnection()->delete($table, $row($element));
        }
        foreach ($collection->getInsertDiff() as $element) {
            $this->manager->getConnection()->insert($table, $row($element));
        }
    }
    /** What becomes of the rows of a collection when another one takes its place. */
    private function deleteCollection(PersistentCollection $collection): void
    {
        $owner = $collection->getOwner();
        $mapping = ModelledMapping::of($owner);
        $relation = $mapping->inverse[$collection->property_()];
        if ($relation['kind'] === 'ManyToMany' && $relation['mappedBy'] === null) {
            [$table, $own] = $mapping->joinTable($collection->property_());
            $this->manager->getConnection()->delete($table, [$own => $mapping->idOf($owner)]);
        } elseif ($relation['kind'] === 'OneToMany' && $relation['orphanRemoval']) {
            $target = ModelledMapping::of($relation['target']);
            $this->manager->getConnection()->delete($target->table, [$target->owning[$relation['mappedBy']]['column'] => $mapping->idOf($owner)]);
        }
    }
}

interface EntityManagerInterface extends \Doctrine\Persistence\ObjectManager { const MODELLED_BY = EntityManager::class; }

/** The entity manager. */
class EntityManager implements EntityManagerInterface
{
    const IS_SHARED = true;
    private Connection $connection;
    private bool $isOpen = true;
    private UnitOfWork $work;
    private \Doctrine\Common\EventManager $events;
    private ModelledListeners $listeners;
    private ?Query\FilterCollection $filters = null;
    private array $repositories = [];
    /** How deep in reading rows it is, and the entities that listeners hear about when it is over. */
    private int $depth = 0;
    /** @var list<array{ModelledMapping, object}> */
    private array $loaded = [];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->events = new \Doctrine\Common\EventManager(true);
        $this->listeners = new ModelledListeners($this->events);
        $this->work = new UnitOfWork($this, $this->listeners, $this->events);
    }

    public function getConnection() { return $this->connection; }
    public function isOpen() { return $this->isOpen; }
    public function close() { $this->clear(); $this->isOpen = false; }
    public function reopen_(): void { $this->clear(); $this->isOpen = true; }
    private function needOpen(): void { if (!$this->isOpen) { throw new Exception\EntityManagerClosed('The EntityManager is closed.'); } }
    public function getRepository(string $className): EntityRepository
    {
        $mapping = ModelledMapping::of($className);
        $class = $mapping->repository ?? EntityRepository::class;
        return $this->repositories[$mapping->class] ??= is_subclass_of($class, \Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository::class) ? \TlaPhp\Php\Container::get()->make($class) : new $class($this, $mapping->class);
    }
    public function getClassMetadata(string $className) { return Mapping\ClassMetadata::of_(ModelledMapping::of($className)); }
    public function getMetadataFactory() { return new Mapping\ClassMetadataFactory(); }
    public function getUnitOfWork() { return $this->work; }
    public function getEventManager() { return $this->events; }
    public function getFilters() { return $this->filters ??= new Query\FilterCollection($this); }
    public function isFiltersStateClean(): bool { return true; }
    public function hasFilters(): bool { return $this->filters !== null; }
    public function getConfiguration() { \TlaPhp\unsupported('getConfiguration() of the entity manager is not modelled'); }
    public function getExpressionBuilder() { return new Query\Expr(); }
    public function createQueryBuilder(): QueryBuilder { return new QueryBuilder($this); }
    public function createQuery(string $dql = ''): Query { return new Query($this, $dql); }
    public function createNativeQuery(string $sql, $rsm) { \TlaPhp\unsupported('createNativeQuery() is not modelled: use the connection'); }
    /** The condition that the enabled filters add to an entity, with the one that is there. */
    public function filter_(ModelledMapping $mapping, string $alias, ?array $where): ?array
    {
        foreach ($this->getFilters()->getEnabledFilters() as $filter) {
            $sql = $filter->addFilterConstraint(Mapping\ClassMetadata::of_($mapping), $alias);
            if ($sql !== '') {
                $test = \TlaPhp\sql('expression', $sql, []);
                $where = $where === null ? $test : ['and', $where, $test];
            }
        }
        return $where;
    }

    // Transactions

    public function beginTransaction(): void { $this->connection->beginTransaction(); }
    public function commit(): void { $this->connection->commit(); }
    public function rollback(): void { $this->connection->rollBack(); }
    public function transactional($func)
    {
        // ORM 3 has it no more.
        return version_compare(ltrim(\TlaPhp\version_of('doctrine/orm') ?? '3', 'v'), '3', '<') ? $this->wrapInTransaction($func) : \TlaPhp\unsupported('transactional() is not modelled: ORM 3 does not have it, wrapInTransaction() took its place');
    }
    public function wrapInTransaction(callable $func): mixed
    {
        $this->connection->beginTransaction();
        $isDone = false;
        try {
            $result = $func($this);
            $this->flush();
            $this->connection->commit();
            $isDone = true;
            return $result;
        } finally {
            if (!$isDone) {
                $this->close();
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
            }
        }
    }

    // Reading

    public function find($className, mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?object
    {
        $mapping = ModelledMapping::of($className);
        $id = is_array($id) ? reset($id) : $id;
        $id = ModelledMapping::toStore($id instanceof \DateTimeInterface ? $id : (is_object($id) && ModelledMapping::isEntity($id::class) ? ModelledMapping::of($id)->idOf($id) : $id), is_object($id) && !ModelledMapping::isEntity($id::class) ? 'uuid' : 'string');
        $lock = self::lockName($lockMode);
        if ($lock !== null) {
            $this->needTransaction();
        }
        $entity = $this->work->identities_[$mapping->class][(string) $id] ?? null;
        if ($entity !== null) {
            if ($lock !== null) {
                // The row is read again with its lock, over what the entity had.
                $this->reload($mapping, $entity, $lock);
            } elseif (self::isOptimistic($lockMode)) {
                $this->lock($entity, LockMode::OPTIMISTIC, $lockVersion);
            }
            return $entity;
        }
        $rows = $this->select($mapping, ['op', '=', ['col', "t.{$mapping->idColumn()}"], ['val', $id]], [], null, null, $lock);
        $entity = $rows[0] ?? null;
        if ($entity !== null && self::isOptimistic($lockMode)) {
            $this->lock($entity, LockMode::OPTIMISTIC, $lockVersion);
        }
        return $entity;
    }
    private static function isOptimistic($mode): bool { return $mode === LockMode::OPTIMISTIC || $mode === 1; }
    public static function lockName($mode): ?string { $mode = $mode instanceof LockMode ? $mode->value : $mode; return match ($mode) { null, 0, 1 => null, 2 => 'share', 4 => 'update' }; }
    public function needTransaction(): void { if (!$this->connection->isTransactionActive()) { throw new TransactionRequiredException('An open transaction is required for this operation.'); } }

    /** @return list<object> */
    public function select(ModelledMapping $mapping, ?array $where, array $order, ?int $limit, ?int $offset, ?string $lock): array
    {
        $rows = Connection::perform('statement', [
            'kind' => 'select', 'distinct' => false, 'columns' => [[['*'], null]], 'from' => [$mapping->table, 't'], 'joins' => [], 'where' => $this->filter_($mapping, 't', $where), 'group' => [], 'having' => null, 'order' => $order,
            'limit' => $limit === null ? null : ['val', $limit], 'offset' => $offset === null ? null : ['val', $offset], 'lock' => $lock,
        ]);
        return $this->reading_(fn () => array_map(fn ($row) => $this->hydrate($mapping, $row), $rows));
    }

    /** Runs what makes entities of rows. Listeners hear of them when all are there. */
    public function reading_(callable $make): mixed
    {
        $this->depth++;
        try {
            $result = $make();
        } finally {
            $this->depth--;
        }
        if ($this->depth === 0) {
            [$loaded, $this->loaded] = [$this->loaded, []];
            foreach ($loaded as [$mapping, $entity]) {
                $this->listeners->tell('postLoad', $mapping, $entity, new Event\PostLoadEventArgs($entity, $this));
            }
        }
        return $result;
    }

    /** The entity of a row: the one already managed, as it is, or a new one. */
    public function hydrate(ModelledMapping $mapping, array $row): object
    {
        $id = (string) $row[$mapping->idColumn()];
        $entity = $this->work->identities_[$mapping->class][$id] ?? null;
        if ($entity !== null && !\TlaPhp\is_lazy($entity)) {
            return $entity;
        }
        if ($entity === null) {
            $entity = \TlaPhp\construct($mapping->class, null);
            $this->work->identities_[$mapping->class][$id] = $entity;
        } else {
            \TlaPhp\lazy($entity, null);
        }
        $this->fill($mapping, $entity, $row);
        return $entity;
    }
    private function fill(ModelledMapping $mapping, object $entity, array $row): void
    {
        \TlaPhp\fill_defaults($entity);
        foreach ($mapping->fields as $name => $field) {
            $mapping->set($entity, $name, ModelledMapping::fromStore($row[$field['column']], $field));
        }
        foreach ($mapping->owning as $name => $relation) {
            $id = $row[$relation['column']];
            \TlaPhp\write_property($entity, $name, $id === null ? null : $this->getReference($relation['target'], $id));
        }
        foreach ($mapping->inverse as $name => $relation) {
            if ($relation['kind'] === 'OneToOne') {
                $other = ModelledMapping::of($relation['target']);
                $found = $this->select($other, ['op', '=', ['col', "t.{$other->owning[$relation['mappedBy']]['column']}"], ['val', $row[$mapping->idColumn()]]], [], null, null, null);
                \TlaPhp\write_property($entity, $name, $found[0] ?? null);
            } else {
                \TlaPhp\write_property($entity, $name, new PersistentCollection($this, $entity, $name));
            }
        }
        $this->work->managed_[\TlaPhp\oid($entity)] = [$entity, $this->work->values_($mapping, $entity)];
        if ($this->listeners->has('postLoad', $mapping)) {
            $this->loaded[] = [$mapping, $entity];
        }
    }
    public function refreshFrom_(ModelledMapping $mapping, object $entity, array $row): void { $this->fill($mapping, $entity, $row); }
    public function readCollection_(object $owner, string $property): array
    {
        $mapping = ModelledMapping::of($owner);
        $relation = $mapping->inverse[$property];
        $target = ModelledMapping::of($relation['target']);
        $order = [];
        foreach ($relation['orderBy'] as $field => $direction) {
            $order[] = [['col', "t.{$target->columnOf($field)}"], strtolower($direction)];
        }
        if ($relation['kind'] === 'OneToMany') {
            return $this->select($target, ['op', '=', ['col', "t.{$target->owning[$relation['mappedBy']]['column']}"], ['val', $mapping->idOf($owner)]], $order, null, null, null);
        }
        [$table, $own, $other] = $mapping->joinTable($property);
        $rows = Connection::perform('statement', [
            'kind' => 'select', 'distinct' => false, 'columns' => [[['*', 't'], null]], 'from' => [$target->table, 't'], 'joins' => [['inner', [$table, 'j'], ['op', '=', ['col', "j.{$other}"], ['col', "t.{$target->idColumn()}"]]]],
            'where' => $this->filter_($target, 't', ['op', '=', ['col', "j.{$own}"], ['val', $mapping->idOf($owner)]]), 'group' => [], 'having' => null, 'order' => $order, 'limit' => null, 'offset' => null, 'lock' => null,
        ]);
        return $this->reading_(fn () => array_map(fn ($row) => $this->hydrate($target, $row), $rows));
    }

    public function getReference(string $entityName, mixed $id): ?object
    {
        $mapping = ModelledMapping::of($entityName);
        $key = (string) $id;
        if (!isset($this->work->identities_[$mapping->class][$key])) {
            $entity = \TlaPhp\blank($mapping->class);
            $mapping->set($entity, $mapping->id, ModelledMapping::fromStore(is_object($id) ? (string) $id : $id, $mapping->fields[$mapping->id]));
            $this->work->identities_[$mapping->class][$key] = $entity;
            $this->work->managed_[\TlaPhp\oid($entity)] = [$entity, null];
            \TlaPhp\lazy($entity, function ($entity) use ($mapping, $id): void {
                $rows = Connection::perform('statement', $this->byId($mapping, $id));
                if ($rows === []) {
                    throw new EntityNotFoundException("Entity of type '{$mapping->class}' for IDs {$mapping->id}({$id}) was not found");
                }
                $this->reading_(fn () => $this->fill($mapping, $entity, $rows[0]));
            });
        }
        return $this->work->identities_[$mapping->class][$key];
    }
    public function getPartialReference(string $entityName, mixed $identifier): ?object { \TlaPhp\unsupported('getPartialReference() is not modelled'); }
    private function byId(ModelledMapping $mapping, mixed $id, ?string $lock = null, ?array $columns = null): array
    {
        $where = ['op', '=', ['col', "t.{$mapping->idColumn()}"], ['val', is_object($id) ? (string) $id : $id]];
        return ['kind' => 'select', 'distinct' => false, 'columns' => $columns ?? [[['*'], null]], 'from' => [$mapping->table, 't'], 'joins' => [], 'where' => $columns === null ? $this->filter_($mapping, 't', $where) : $where, 'group' => [], 'having' => null, 'order' => [], 'limit' => null, 'offset' => null, 'lock' => $lock];
    }
    private function reload(ModelledMapping $mapping, object $entity, ?string $lock): void
    {
        $rows = Connection::perform('statement', $this->byId($mapping, $mapping->idOf($entity), $lock));
        if ($rows === []) {
            // The persister has nothing to hydrate: the entity stays as it is.
            return;
        }
        \TlaPhp\lazy($entity, null);
        $this->reading_(fn () => $this->fill($mapping, $entity, $rows[0]));
    }
    public function refresh(object $object, LockMode|int|null $lockMode = null): void
    {
        $this->needOpen();
        $this->needManaged_($object);
        $lock = self::lockName($lockMode);
        if ($lock !== null) {
            $this->needTransaction();
        }
        $this->reload(ModelledMapping::of($object), $object, $lock);
    }
    public function needManaged_(object $entity): void
    {
        if (!isset($this->work->managed_[\TlaPhp\oid($entity)]) || $this->work->isScheduledForInsert($entity)) {
            throw new ORMInvalidArgumentException('Entity ' . $entity::class . ' is not managed. An entity is managed if its fetched from the database or registered as new through EntityManager#persist');
        }
    }
    /** A pessimistic lock takes the row's lock and does not read the row again: the entity keeps what it had. */
    public function lock(object $entity, LockMode|int $lockMode, \DateTimeInterface|int|null $lockVersion = null): void
    {
        $this->needManaged_($entity);
        $mapping = ModelledMapping::of($entity);
        if (self::isOptimistic($lockMode)) {
            if ($mapping->version === null) {
                throw new OptimisticLockException("Cannot obtain optimistic lock on unversioned entity {$mapping->class}");
            }
            if ($lockVersion !== null) {
                \TlaPhp\wake($entity);
                $version = $mapping->get($entity, $mapping->version);
                if ($version != $lockVersion) {
                    throw new OptimisticLockException("The optimistic lock failed, version {$lockVersion} was expected, but is actually {$version}");
                }
            }
            return;
        }
        $this->needTransaction();
        $lock = self::lockName($lockMode);
        if ($lock !== null) {
            Connection::perform('statement', $this->byId($mapping, $mapping->idOf($entity), $lock, [[['val', 1], 'one']]));
        }
    }

    // Unit of work

    public function contains(object $object): bool { return isset($this->work->managed_[\TlaPhp\oid($object)]) && !$this->work->isScheduledForDelete($object); }
    public function clear(): void
    {
        $this->work->clear();
        if ($this->events->hasListeners('onClear')) {
            $this->events->dispatchEvent('onClear', new Event\OnClearEventArgs($this));
        }
    }
    public function detach(object $object): void { $this->work->detach($object); }
    public function initializeObject(object $obj): void { $obj instanceof PersistentCollection ? $obj->initialize() : \TlaPhp\wake($obj); }
    public function isUninitializedObject(mixed $value): bool { return $this->work->isUninitializedObject($value); }
    public function persist(object $object): void { $this->needOpen(); $this->work->persist($object); }
    public function remove(object $object): void { $this->needOpen(); $this->work->remove($object); }
    public function flush(): void { $this->needOpen(); $this->work->commit(); }
}
function now_(): string { return (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'); }

/** Declares the tables of the application's entities. */
class ModelledSchema
{
    private static function classes(): array
    {
        $names = \TlaPhp\classes_in('');
        foreach (['src/Entity', 'src/Domain', 'src/Model', 'app/Entity', 'module', 'src'] as $directory) {
            $names = [...$names, ...\TlaPhp\classes_in($directory)];
            if (array_filter($names, ModelledMapping::isEntity(...)) !== [] && $directory !== 'src') {
                break;
            }
        }
        return array_values(array_unique($names));
    }
    public static function declare(): void
    {
        foreach (self::classes() as $class) {
            if (class_exists($class) && ModelledMapping::isEntity($class)) {
                try {
                    ModelledMapping::of($class)->declare();
                } catch (Mapping\MappingException $error) {
                    // That of a bundle has its mapping in XML. It is an error when the scenario uses it.
                    \TlaPhp\note("There is no table for {$class}: {$error->getMessage()}");
                }
            }
        }
        foreach (\TlaPhp\only_migrated(ModelledMapping::$indexes) as $note) {
            \TlaPhp\note($note);
        }
    }
    /** @return list<string> */
    public static function entities(): array { return array_values(array_filter(self::classes(), fn ($class) => class_exists($class) && ModelledMapping::isEntity($class) && self::isMapped($class))); }
    private static function isMapped(string $class): bool
    {
        try {
            ModelledMapping::of($class);
            return true;
        } catch (Mapping\MappingException) {
            return false;
        }
    }
    /** A table may be missing only because its entity is not where entities are looked for. */
    public static function explainMissing(string $message): void
    {
        foreach (ModelledMapping::getUndeclared(self::classes()) as $class => $table) {
            if (str_contains($message, "'{$table}'")) {
                \TlaPhp\unsupported("The table {$table} was not created, because {$class} was not found among the entities: they are looked for in src/ and in the file of the scenario. Move the entity to one of them");
            }
        }
    }
}

class EntityRepository implements \Doctrine\Persistence\ObjectRepository
{
    private EntityManager $manager_;
    private string $class_;
    public function __construct($em, $class) { [$this->manager_, $this->class_] = [$em, $class]; }
    protected function getEntityManager(): EntityManagerInterface { return $this->manager_; }
    protected function getEntityName(): string { return $this->class_; }
    protected function getClassName_(): string { return $this->class_; }
    public function getClassName(): string { return $this->class_; }
    public function createQueryBuilder(string $alias, ?string $indexBy = null): QueryBuilder { return (new QueryBuilder($this->manager_))->select($alias)->from($this->class_, $alias, $indexBy); }
    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?object { return $this->manager_->find($this->class_, $id, $lockMode, $lockVersion); }
    public function findAll(): array { return $this->findBy([]); }
    private function criteria(ModelledMapping $mapping, array $criteria): ?array
    {
        $where = null;
        foreach ($criteria as $field => $value) {
            $column = ['col', "t.{$mapping->columnOf($field)}"];
            $type = $mapping->fields[$field]['type'] ?? 'string';
            $plain = fn ($value) => is_object($value) && ModelledMapping::isEntity($value::class) ? ModelledMapping::of($value)->idOf($value) : (is_object($value) && $type === 'string' ? ($value instanceof \BackedEnum ? $value->value : (string) $value) : ModelledMapping::toStore($value, $type));
            $test = match (true) {
                $value === null => ['null', $column],
                is_array($value) => ['in', $column, array_map(fn ($one) => ['val', $plain($one)], array_values($value))],
                default => ['op', '=', $column, ['val', $plain($value)]],
            };
            $where = $where === null ? $test : ['and', $where, $test];
        }
        return $where;
    }
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
    {
        $mapping = ModelledMapping::of($this->class_);
        $order = [];
        foreach ($orderBy ?? [] as $field => $direction) {
            $order[] = [['col', "t.{$mapping->columnOf($field)}"], strtolower(ModelledMapping::direction_($direction))];
        }
        return $this->manager_->select($mapping, $this->criteria($mapping, $criteria), $order, $limit, $offset, null);
    }
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object { return $this->findBy($criteria, $orderBy, 1)[0] ?? null; }
    public function count(array $criteria = []): int
    {
        $mapping = ModelledMapping::of($this->class_);
        return Connection::perform('statement', ['kind' => 'select', 'distinct' => false, 'columns' => [[['fn', 'count', [['*']], false], 'total']], 'from' => [$mapping->table, 't'], 'joins' => [], 'where' => $this->manager_->filter_($mapping, 't', $this->criteria($mapping, $criteria)), 'group' => [], 'having' => null, 'order' => [], 'limit' => null, 'offset' => null, 'lock' => null])[0]['total'];
    }
    public function matching($criteria) { return new \Doctrine\Common\Collections\ArrayCollection($this->createQueryBuilder('t')->addCriteria($criteria)->getQuery()->getResult()); }
    public function __call(string $method, array $arguments): mixed
    {
        if (preg_match('/^(findBy|findOneBy|countBy)([A-Z]\w*)$/', $method, $match) === 1) {
            return $this->{$match[1] === 'countBy' ? 'count' : $match[1]}([lcfirst($match[2]) => $arguments[0]], ...array_slice($arguments, 1));
        }
        throw new \BadMethodCallException("Undefined method \"{$method}\".");
    }
}

class QueryBuilder
{
    private EntityManager $manager;
    private string $kind = 'select';
    private array $select = [];
    /** @var list<array{string, string, ?string}> class, alias and the field that gives the keys of the result */
    private array $from = [];
    /** @var list<array{string, string}> the alias it hangs from and the text */
    private array $joins = [];
    private array $aliases = [];
    private array $set = [];
    private ?string $where = null;
    private array $groupBy = [];
    private ?string $having = null;
    private array $orderBy = [];
    private array $parameters = [];
    private array $types = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private bool $isDistinct = false;

    public function __construct($em) { $this->manager = $em; }
    public function __toString(): string { return $this->getDQL(); }
    public function getEntityManager() { return $this->manager; }
    public function getRootAliases(): array { return array_column($this->from, 1); }
    public function getRootAlias(): string { return $this->from[0][1]; }
    public function getRootEntities(): array { return array_column($this->from, 0); }
    public function getAllAliases(): array { return [...$this->getRootAliases(), ...$this->aliases]; }
    public function getType(): int { return ['select' => 0, 'delete' => 1, 'update' => 2][$this->kind]; }
    public function expr() { return new Query\Expr(); }
    private static function flat(array $items): array { return is_array($items[0] ?? null) ? $items[0] : $items; }
    public function select(mixed ...$select): static { $this->kind = 'select'; $this->select = array_map(strval(...), self::flat($select)); return $this; }
    public function addSelect(mixed ...$select): static { $this->select = [...$this->select, ...array_map(strval(...), self::flat($select))]; return $this; }
    public function distinct(bool $flag = true): static { $this->isDistinct = $flag; return $this; }
    public function from(string $from, string $alias, ?string $indexBy = null): static { $this->from[] = [$from, $alias, $indexBy]; return $this; }
    public function indexBy(string $alias, string $indexBy): static { foreach ($this->from as $i => $one) { if ($one[1] === $alias) { $this->from[$i][2] = $indexBy; } } return $this; }
    public function update(?string $update = null, ?string $alias = null): static { $this->kind = 'update'; if ($update !== null) { $this->from = [[$update, $alias, null]]; } return $this; }
    public function delete(?string $delete = null, ?string $alias = null): static { $this->kind = 'delete'; if ($delete !== null) { $this->from = [[$delete, $alias, null]]; } return $this; }
    public function set(string $key, mixed $value): static { $this->set[] = "{$key} = {$value}"; return $this; }
    private function addJoin(string $type, string $join, string $alias, ?string $conditionType, $condition, ?string $indexBy): static
    {
        if ($indexBy !== null) {
            \TlaPhp\unsupported('A join with its own index is not modelled');
        }
        $this->aliases[] = $alias;
        $condition = (string) $condition;
        $this->joins[] = "{$type} JOIN {$join} {$alias}" . ($condition === '' ? '' : " {$conditionType} {$condition}");
        return $this;
    }
    public function innerJoin(string $join, string $alias, ?string $conditionType = null, $condition = null, ?string $indexBy = null): static { return $this->addJoin('INNER', $join, $alias, $conditionType, $condition, $indexBy); }
    public function join(string $join, string $alias, ?string $conditionType = null, $condition = null, ?string $indexBy = null): static { return $this->addJoin('INNER', $join, $alias, $conditionType, $condition, $indexBy); }
    public function leftJoin(string $join, string $alias, ?string $conditionType = null, $condition = null, ?string $indexBy = null): static { return $this->addJoin('LEFT', $join, $alias, $conditionType, $condition, $indexBy); }
    /** Empty ones do not count, as those of andX() without parts; when there is no other the statement has a WHERE without a condition, which is an error. */
    private static function both(array $predicates, string $how): string { $all = array_filter(array_map(strval(...), self::flat($predicates)), fn ($one) => $one !== ''); return implode(" {$how} ", array_map(fn ($one) => "({$one})", $all)); }
    private static function join_(?string $old, string $new, string $how): string { return $old === null || $old === '' ? $new : ($new === '' ? $old : "({$old}) {$how} {$new}"); }
    public function where(mixed ...$predicates): static { $this->where = self::both($predicates, 'AND'); return $this; }
    public function andWhere(mixed ...$where): static { $this->where = self::join_($this->where, self::both($where, 'AND'), 'AND'); return $this; }
    public function orWhere(mixed ...$where): static { $this->where = self::join_($this->where, self::both($where, 'OR'), 'OR'); return $this; }
    public function groupBy(string ...$groupBy): static { $this->groupBy = $groupBy; return $this; }
    public function addGroupBy(string ...$groupBy): static { $this->groupBy = [...$this->groupBy, ...$groupBy]; return $this; }
    public function having(mixed ...$having): static { $this->having = self::both($having, 'AND'); return $this; }
    public function andHaving(mixed ...$having): static { $this->having = self::join_($this->having, self::both($having, 'AND'), 'AND'); return $this; }
    public function orHaving(mixed ...$having): static { $this->having = self::join_($this->having, self::both($having, 'OR'), 'OR'); return $this; }
    public function orderBy(string|\Stringable $sort, \SortDirection|string|null $order = null): static { $this->orderBy = []; return $this->addOrderBy($sort, $order); }
    public function addOrderBy(string|\Stringable $sort, \SortDirection|string|null $order = null): static { $this->orderBy[] = trim("{$sort} " . ($order === null ? '' : ModelledMapping::direction_($order))); return $this; }
    public function addCriteria(\Doctrine\Common\Collections\Criteria $criteria): static
    {
        $alias = $this->getRootAlias();
        if ($criteria->getWhereExpression() !== null) {
            [$text, $values] = $criteria->toDql_($alias, count($this->parameters));
            $this->andWhere($text);
            $this->parameters += $values;
        }
        foreach ($criteria->orderings() as $field => $order) {
            $this->addOrderBy(str_contains($field, '.') ? $field : "{$alias}.{$field}", ModelledMapping::direction_($order));
        }
        $this->offset = $criteria->getFirstResult() ?? $this->offset;
        $this->limit = $criteria->getMaxResults() ?? $this->limit;
        return $this;
    }
    public function setMaxResults(?int $maxResults): static { $this->limit = $maxResults; return $this; }
    public function getMaxResults(): ?int { return $this->limit; }
    public function setFirstResult(?int $firstResult): static { $this->offset = $firstResult; return $this; }
    public function getFirstResult(): int { return $this->offset ?? 0; }
    public function setParameter(string|int $key, mixed $value, $type = null): static { $this->parameters[ltrim((string) $key, ':')] = $value; $this->types[ltrim((string) $key, ':')] = $type; return $this; }
    public function setParameters($parameters): static { [$this->parameters, $this->types] = Query\Parameter::read_($parameters); return $this; }
    public function getParameters() { return Query\Parameter::list_($this->parameters, $this->types); }
    public function getParameter(string|int $key) { $key = ltrim((string) $key, ':'); return array_key_exists($key, $this->parameters) ? new Query\Parameter($key, $this->parameters[$key], $this->types[$key] ?? null) : null; }
    public function resetDQLPart(string $part): static { $this->$part = in_array($part, ['where', 'having'], true) ? null : ($part === 'distinct' ? false : []); return $this; }
    public function resetDQLParts(?array $parts = null): static { foreach ($parts ?? ['distinct', 'select', 'from', 'joins', 'set', 'where', 'groupBy', 'having', 'orderBy'] as $part) { $this->resetDQLPart($part === 'join' ? 'joins' : $part); } return $this; }
    public function getDQLPart(string $queryPartName): mixed { \TlaPhp\unsupported('getDQLPart() is not modelled'); }
    public function getDQL(): string
    {
        $where = $this->where === null ? '' : " WHERE {$this->where}";
        $joins = $this->joins === [] ? '' : ' ' . implode(' ', $this->joins);
        $from = implode(', ', array_map(fn ($one) => "{$one[0]} {$one[1]}" . ($one[2] === null ? '' : " INDEX BY {$one[2]}"), $this->from));
        if ($this->kind === 'update') {
            return "UPDATE {$from} SET " . implode(', ', $this->set) . $where;
        }
        if ($this->kind === 'delete') {
            return "DELETE {$from}{$where}";
        }
        return 'SELECT ' . ($this->isDistinct ? 'DISTINCT ' : '') . implode(', ', $this->select) . " FROM {$from}{$joins}{$where}"
            . ($this->groupBy === [] ? '' : ' GROUP BY ' . implode(', ', $this->groupBy)) . ($this->having === null ? '' : " HAVING {$this->having}") . ($this->orderBy === [] ? '' : ' ORDER BY ' . implode(', ', $this->orderBy));
    }
    public function getQuery(): Query { return (new Query($this->manager, $this->getDQL()))->setTyped_($this->parameters, $this->types)->setMaxResults($this->limit)->setFirstResult($this->offset); }
}

/** A DQL statement. */
class Query extends AbstractQuery
{
    const HINT_REFRESH = 'doctrine.refresh';
    const HINT_READ_ONLY = 'doctrine.readOnly';
    private EntityManager $manager;
    private string $dql;
    private array $parameters = [];
    private array $types = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private ?string $lock = null;
    private bool $refreshes = false;
    /** @var array<string, ModelledMapping> by alias */
    private array $aliases = [];
    /** @var list<array> the queries inside of parentheses, which its text names by number */
    private array $inner = [];

    public function __construct($em, string $dql) { $this->manager = $em; $this->setDQL($dql); }
    public function __clone() {}
    public function getEntityManager() { return $this->manager; }
    public function getDQL() { return $this->dql; }
    public function setDQL(string $dql) { $this->dql = trim(preg_replace('/\s+/', ' ', $dql)); return $this; }
    public function setParameter(string|int $key, mixed $value, $type = null): static { $this->parameters[ltrim((string) $key, ':')] = $value; $this->types[ltrim((string) $key, ':')] = $type; return $this; }
    public function setParameters($parameters): static { [$this->parameters, $this->types] = Query\Parameter::read_($parameters); return $this; }
    public function setTyped_(array $parameters, array $types): static { [$this->parameters, $this->types] = [$parameters, $types]; return $this; }
    public function getParameters() { return Query\Parameter::list_($this->parameters, $this->types); }
    public function setMaxResults(?int $maxResults): static { $this->limit = $maxResults; return $this; }
    public function getMaxResults(): ?int { return $this->limit; }
    public function setFirstResult(?int $firstResult): static { $this->offset = $firstResult; return $this; }
    public function getFirstResult(): int { return $this->offset ?? 0; }
    public function setLockMode(LockMode|int $lockMode): static { $this->manager->needTransaction(); $this->lock = EntityManager::lockName($lockMode); return $this; }
    public function setHint(string $name, mixed $value): static
    {
        if ($name === self::HINT_REFRESH) {
            $this->refreshes = (bool) $value;
        } elseif ($name !== 'knp_paginator.count') {
            \TlaPhp\unsupported("The query hint {$name} is not modelled");
        }
        return $this;
    }
    public function enableResultCache(...$arguments) { \TlaPhp\unsupported("Doctrine's result cache is not modelled"); }
    public function disableResultCache() { return $this; }
    public function useQueryCache(bool $bool) { return $this; }
    public function getSQL() { \TlaPhp\unsupported('getSQL() of a query is not modelled'); }

    private function values(): array
    {
        $values = [];
        foreach ($this->parameters as $key => $value) {
            $type = $this->types[$key] ?? null;
            $plain = function (mixed $one) use (&$plain, $type): mixed {
                return match (true) {
                    is_array($one) => array_map($plain, $one),
                    $one instanceof \Doctrine\Common\Collections\Collection => array_map($plain, $one->toArray()),
                    $one instanceof \DateTimeInterface => is_string($type) && preg_match('/^(date|time)(_immutable)?$/', $type) === 1 ? \Doctrine\DBAL\Types\ModelledTypes::toStore($one, $type) : $one->format('Y-m-d H:i:s'),
                    $one instanceof \BackedEnum => $one->value,
                    is_object($one) && ModelledMapping::isEntity($one::class) => ModelledMapping::of($one)->idOf($one),
                    is_object($one) => (string) $one,
                    is_bool($one) => \TlaPhp\Php\Db::isPostgres() ? $one : (int) $one,
                    default => $one,
                };
            };
            $values[$key] = $plain($value);
        }
        return $values;
    }
    /** Names of properties become columns, in a parsed expression, and the numbers of inner queries those queries. */
    private function translate(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (($node[0] ?? null) === 'val' || ($node[0] ?? null) === 'list') {
            return $node;
        }
        if (is_array($node['from'] ?? null) && preg_match('/^tlaphp_inner_(\d+)$/', $node['from'][0], $match) === 1) {
            return $this->inner[(int) $match[1]];
        }
        if (($node[0] ?? null) === 'col' && is_string($node[1] ?? null)) {
            [$alias, $field] = explode('.', $node[1], 2) + [1 => null];
            if (!isset($this->aliases[$alias])) {
                return $node;
            }
            return ['col', "{$alias}." . ($field === null ? $this->aliases[$alias]->idColumn() : $this->aliases[$alias]->columnOf($field))];
        }
        return array_map($this->translate(...), $node);
    }
    /** What only DQL has, as SQL. */
    private function plain(string $text): string
    {
        $text = preg_replace_callback('/(\S+) (NOT )?MEMBER OF (\w+)\.(\w+)/i', fn ($match) => ($match[2] === '' ? '' : 'NOT ') . 'EXISTS ' . $this->keep($this->members($match[3], $match[4], $match[1])), $text);
        $text = preg_replace_callback('/\bSIZE\((\w+)\.(\w+)\)/i', fn ($match) => $this->keep($this->members($match[1], $match[2], null)), $text);
        $text = preg_replace_callback('/(\S+) IS (NOT )?EMPTY\b/i', function ($match): string { [$alias, $property] = explode('.', $match[1]); return (($match[2] ?? '') === '' ? 'NOT ' : '') . 'EXISTS ' . $this->keep(['columns' => [[['val', 1], 'one']]] + $this->members($alias, $property, null)); }, $text);
        $text = preg_replace('/\bIDENTITY\(\s*([\w.]+)\s*(,[^)]*)?\)/i', '$1', $text);
        $text = preg_replace_callback('/\bDATE_(ADD|SUB)\(([^(),]+(?:\(\))?),\s*(\d+),\s*\'(\w+)\'\)/i', fn ($match) => \TlaPhp\Php\Db::isPostgres() ? "({$match[2]} " . (strtoupper($match[1]) === 'ADD' ? '+' : '-') . " INTERVAL '{$match[3]} {$match[4]}')" : "DATE_{$match[1]}({$match[2]}, INTERVAL {$match[3]} " . strtoupper($match[4]) . ')', $text);
        $text = preg_replace('/\bCURRENT_(TIMESTAMP|DATE|TIME)\(\)/i', 'CURRENT_$1', $text);
        if (preg_match('/\bINSTANCE OF\b/i', $text) === 1) {
            \TlaPhp\unsupported('INSTANCE OF in DQL is not modelled');
        }
        return preg_replace_callback('/(?<![\w\\\\\'])\\\\?((?:\w+\\\\)+\w+)::(\w+)/', function ($match): string {
            $value = constant("{$match[1]}::{$match[2]}");
            $value = $value instanceof \BackedEnum ? $value->value : $value;
            return is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : var_export($value, true);
        }, $text);
    }
    private function keep(array $query): string { $this->inner[] = $query; return '(SELECT 1 FROM tlaphp_inner_' . (count($this->inner) - 1) . ')'; }
    /** The rows of a collection, or only the one of an element. */
    private function members(string $alias, string $property, ?string $element): array
    {
        $mapping = $this->aliases[$alias];
        $relation = $mapping->inverse[$property] ?? throw new Query\QueryException("[Semantical Error] Class {$mapping->class} has no collection named {$property}");
        $target = ModelledMapping::of($relation['target']);
        $name = 'members_' . count($this->inner);
        if ($relation['kind'] === 'ManyToMany') {
            [$table, $own, $other] = $mapping->joinTable($property);
        } else {
            [$table, $own, $other] = [$target->table, $target->owning[$relation['mappedBy']]['column'], $target->idColumn()];
        }
        $where = ['op', '=', ['col', "{$name}.{$own}"], ['col', "{$alias}.{$mapping->idColumn()}"]];
        if ($element !== null) {
            $where = ['and', $where, ['op', '=', ['col', "{$name}.{$other}"], $this->expression($element)]];
        }
        return ['kind' => 'select', 'distinct' => false, 'columns' => [$element === null ? [['fn', 'count', [['*']], false], 'total'] : [['val', 1], 'one']], 'from' => [$table, $name], 'joins' => [], 'where' => $where, 'group' => [], 'having' => null, 'order' => [], 'limit' => null, 'offset' => null, 'lock' => null];
    }
    private function expression(string $text): array { return $this->translate(\TlaPhp\sql('expression', $this->plain($text), $this->values())); }

    /** The text with a number in the place of each query inside of parentheses. */
    private function takeOut(string $dql): string
    {
        while (preg_match('/\(\s*SELECT\b/i', $dql, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1];
            $depth = 0;
            for ($end = $start; $end < strlen($dql); $end++) {
                $depth += $dql[$end] === '(' ? 1 : ($dql[$end] === ')' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            $number = count($this->inner);
            // It may name the aliases around it, which are known by then.
            $this->inner[] = trim(substr($dql, $start + 1, $end - $start - 1));
            $dql = substr($dql, 0, $start) . "(TLAPHP_QUERY FROM_{$number})" . substr($dql, $end + 1);
        }
        return $dql;
    }
    private function putBack(string $text): string
    {
        return preg_replace_callback('/\(TLAPHP_QUERY FROM_(\d+)\)/', function ($match): string {
            $number = (int) $match[1];
            if (is_string($this->inner[$number])) {
                $around = $this->aliases;
                $this->inner[$number] = $this->compile($this->inner[$number])[0];
                $this->aliases = $around;
            }
            return "(SELECT 1 FROM tlaphp_inner_{$number})";
        }, $text);
    }
    /** @return array<string, string> the clauses of the statement, by their first word */
    private function clauses(string $dql): array
    {
        $parts = preg_split('/\b(SELECT|UPDATE|DELETE(?: FROM)?|FROM|SET|WHERE|GROUP BY|HAVING|ORDER BY)\b(?=(?:[^\']*\'[^\']*\')*[^\']*$)/i', $dql, -1, PREG_SPLIT_DELIM_CAPTURE);
        $clauses = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $clauses[strtoupper($parts[$i]) === 'DELETE FROM' ? 'DELETE' : strtoupper($parts[$i])] = trim($parts[$i + 1]);
        }
        foreach ($clauses as $name => $text) {
            if ($text === '') {
                throw new Query\QueryException("[Syntax Error] Error: nothing after {$name}");
            }
        }
        return $clauses;
    }
    private function source(string $text): array
    {
        if (preg_match('/^\\\\?([\w\\\\]+)(?: AS)? (\w+)$/i', $text, $match) !== 1) {
            \TlaPhp\unsupported("This part of a DQL query is not modelled: {$text}");
        }
        $this->aliases[$match[2]] = ModelledMapping::of($match[1]);
        return [$this->aliases[$match[2]]->table, $match[2]];
    }

    /** Only these rows of what it is from, by their numbers. */
    private ?array $only = null;
    /** @return list<int|string> the numbers of what it is from, without a page */
    public function roots_(): array
    {
        [$rows, [, , $root]] = $this->run();
        $column = "{$root}\${$this->aliases[$root]->idColumn()}";
        return array_values(array_unique(array_column($rows, $column)));
    }
    public function only_(array $ids): static { $this->only = $ids; return $this; }
    /** @return array{list<array>, array} the rows and the selected items: alias or scalar, with its name */
    private function run(): array
    {
        $this->inner = $this->aliases = [];
        [$statement, $about] = $this->compile($this->dql);
        if ($statement['kind'] === 'select') {
            $statement['limit'] = $this->limit === null ? null : ['val', $this->limit];
            $statement['offset'] = $this->offset === null || $this->offset === 0 ? null : ['val', $this->offset];
            $statement['lock'] = $this->lock;
        }
        $rows = Connection::perform('statement', $statement);
        if ($this->only !== null) {
            $column = "{$about[2]}\${$this->aliases[$about[2]]->idColumn()}";
            $rows = array_values(array_filter($rows, fn ($row) => in_array($row[$column], $this->only, true)));
        }
        return [$rows, $about];
    }
    /** @return array{array, array} the statement and the selected items */
    private function compile(string $dql): array
    {
        $clauses = $this->clauses($this->takeOut($dql));
        if (!isset($clauses['SELECT'])) {
            $source = $this->source($clauses['UPDATE'] ?? $clauses['DELETE'] ?? \TlaPhp\unsupported("This DQL is not modelled: {$dql}"));
            $where = isset($clauses['WHERE']) ? $this->expression($this->putBack($clauses['WHERE'])) : null;
            $statement = ['kind' => isset($clauses['UPDATE']) ? 'update' : 'delete', 'table' => $source[0], 'alias' => $source[1], 'where' => $this->manager->filter_($this->aliases[$source[1]], $source[1], $where)];
            if (isset($clauses['UPDATE'])) {
                $statement['set'] = [];
                foreach (self::split($clauses['SET']) as $assignment) {
                    [$field, $value] = array_map(trim(...), explode('=', $assignment, 2));
                    $statement['set'][explode('.', $this->expression($field)[1])[1]] = $this->expression($this->putBack($value));
                }
            }
            return [$statement, []];
        }
        $indexBy = null;
        $clauses['FROM'] = preg_replace_callback('/ INDEX BY ([\w.]+)/i', function ($match) use (&$indexBy): string { $indexBy = $match[1]; return ''; }, $clauses['FROM'], 1);
        $pieces = preg_split('/\b((?:LEFT(?: OUTER)? |INNER )?JOIN)\b/i', $clauses['FROM'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $joins = $links = [];
        $roots = array_map(fn ($one) => $this->source($one), self::split(trim($pieces[0])));
        $from = array_shift($roots);
        $root = $from[1];
        foreach ($roots as $table) {
            $joins[] = ['cross', $table, null];
        }
        for ($i = 1; $i < count($pieces); $i += 2) {
            $type = stripos($pieces[$i], 'LEFT') === 0 ? 'left' : 'inner';
            if (preg_match('/^(\S+)(?: AS)? (\w+)(?: (WITH|ON) (.+))?$/i', trim($pieces[$i + 1]), $match) !== 1) {
                \TlaPhp\unsupported("This join is not modelled: {$pieces[$i + 1]}");
            }
            [, $path, $alias] = $match;
            $extra = isset($match[4]) ? $this->putBack($match[4]) : null;
            if (!str_contains($path, '.')) {
                $table = $this->source("{$path} {$alias}");
                $joins[] = [$type, $table, $this->manager->filter_($this->aliases[$alias], $alias, $extra === null ? null : $this->expression($extra))];
                continue;
            }
            [$parent, $property] = explode('.', $path);
            $mapping = $this->aliases[$parent] ?? throw new Query\QueryException("[Semantical Error] '{$parent}' is not defined.");
            $relation = $mapping->owning[$property] ?? $mapping->inverse[$property] ?? throw new Query\QueryException("[Semantical Error] Class {$mapping->class} has no association named {$property}");
            $target = $this->aliases[$alias] = ModelledMapping::of($relation['target']);
            $links[$alias] = [$parent, $property];
            if (isset($mapping->owning[$property])) {
                $on = ['op', '=', ['col', "{$alias}.{$target->idColumn()}"], ['col', "{$parent}.{$relation['column']}"]];
            } elseif ($relation['kind'] === 'ManyToMany') {
                [$table, $own, $other] = $mapping->joinTable($property);
                $joins[] = [$type, [$table, "{$alias}_link"], ['op', '=', ['col', "{$alias}_link.{$own}"], ['col', "{$parent}.{$mapping->idColumn()}"]]];
                $on = ['op', '=', ['col', "{$alias}.{$target->idColumn()}"], ['col', "{$alias}_link.{$other}"]];
            } else {
                $on = ['op', '=', ['col', "{$alias}.{$target->owning[$relation['mappedBy']]['column']}"], ['col', "{$parent}.{$mapping->idColumn()}"]];
            }
            $joins[] = [$type, [$target->table, $alias], $this->manager->filter_($target, $alias, $extra === null ? $on : ['and', $on, $this->expression($extra)])];
        }
        $isDistinct = preg_match('/^DISTINCT /i', $clauses['SELECT']) === 1;
        $items = $columns = [];
        $count = 0;
        foreach (self::split($isDistinct ? substr($clauses['SELECT'], 9) : $clauses['SELECT']) as $item) {
            // A partial object reads the rest when it is needed; here it has it at once.
            $item = preg_replace('/^PARTIAL (\w+)\.\{[^}]*\}$/i', '$1', $item);
            if (isset($this->aliases[$item])) {
                $items[] = ['entity', $item];
                foreach ([...$this->aliases[$item]->fields, ...$this->aliases[$item]->owning] as $field) {
                    $columns[] = [['col', "{$item}.{$field['column']}"], "{$item}\${$field['column']}"];
                }
                continue;
            }
            if (preg_match('/^NEW \\\\?([\w\\\\]+)\((.*)\)$/i', $item, $match) === 1) {
                $names = [];
                foreach (self::split($match[2]) as $argument) {
                    $names[] = ["new{$count}\$" . count($names), $this->fieldOf($argument)];
                    $columns[] = [$this->expression($this->putBack($argument)), $names[count($names) - 1][0]];
                }
                $items[] = ['new', $match[1], $names];
                $count++;
                continue;
            }
            [$text, $name] = preg_match('/^(.+?) AS (?:HIDDEN )?(\w+)$/i', $item, $match) === 1 ? [$match[1], $match[2]] : [$item, null];
            $isHidden = preg_match('/ AS HIDDEN /i', $item) === 1;
            $name ??= preg_match('/^\w+\.(\w+)$/', $text, $match) === 1 ? $match[1] : (string) (count(array_filter($items, fn ($one) => $one[0] === 'scalar' && ctype_digit($one[1]))) + 1);
            $columns[] = [$this->expression($this->putBack($text)), $name];
            if (!$isHidden) {
                $items[] = ['scalar', $name, $this->fieldOf($text)];
            }
        }
        $order = [];
        foreach (isset($clauses['ORDER BY']) ? \TlaPhp\sql('order', $this->plain($this->putBack($clauses['ORDER BY'])), $this->values()) : [] as $one) {
            $order[] = $this->translate($one);
        }
        $where = isset($clauses['WHERE']) ? $this->expression($this->putBack($clauses['WHERE'])) : null;
        foreach ([$from, ...$roots] as [, $alias]) {
            $where = $this->manager->filter_($this->aliases[$alias], $alias, $where);
        }
        return [[
            'kind' => 'select', 'distinct' => $isDistinct, 'columns' => $columns, 'from' => $from, 'joins' => $joins, 'where' => $where,
            'group' => isset($clauses['GROUP BY']) ? array_map(fn ($one) => $this->expression($one), self::split($clauses['GROUP BY'])) : [], 'having' => isset($clauses['HAVING']) ? $this->expression($this->putBack($clauses['HAVING'])) : null,
            'order' => $order, 'limit' => null, 'offset' => null, 'lock' => null,
        ], [$items, $links, $root, $indexBy]];
    }
    /** The field that an item is, whose type its value has. */
    private function fieldOf(string $text): ?array { return preg_match('/^(\w+)\.([\w.]+)$/', trim($text), $match) === 1 ? ($this->aliases[$match[1]]->fields[$match[2]] ?? null) : null; }
    /** Splits at the commas that are not inside parentheses, braces or texts. */
    private static function split(string $text): array
    {
        $parts = [''];
        $depth = 0;
        $isText = false;
        foreach (str_split($text) as $character) {
            $isText = $character === "'" ? !$isText : $isText;
            $depth += $isText ? 0 : (in_array($character, ['(', '{'], true) ? 1 : (in_array($character, [')', '}'], true) ? -1 : 0));
            if ($character === ',' && $depth === 0 && !$isText) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $character;
            }
        }
        return array_map(trim(...), $parts);
    }

    public function getResult(string|int $hydrationMode = 1): array
    {
        if ($hydrationMode !== 1) {
            return match ($hydrationMode) { 2 => $this->getArrayResult(), 3 => $this->getScalarResult(), 5 => $this->getResult(), 6 => $this->getSingleColumnResult(), default => \TlaPhp\unsupported('This hydration mode is not modelled') };
        }
        return $this->manager->reading_(fn () => $this->hydrate());
    }
    private function hydrate(): array
    {
        [$rows, [$items, $links, $root, $indexBy]] = $this->run();
        $scalars = array_values(array_filter($items, fn ($item) => $item[0] !== 'entity'));
        $entities = array_values(array_column(array_filter($items, fn ($item) => $item[0] === 'entity'), 1));
        $results = $children = [];
        foreach ($rows as $row) {
            $made = [];
            foreach ($entities as $alias) {
                $mapping = $this->aliases[$alias];
                $own = [];
                foreach ([...$mapping->fields, ...$mapping->owning] as $field) {
                    $own[$field['column']] = $row["{$alias}\${$field['column']}"];
                }
                if ($own[$mapping->idColumn()] === null) {
                    $made[$alias] = null;
                    continue;
                }
                $made[$alias] = $this->manager->hydrate($mapping, $own);
                if ($this->refreshes) {
                    $this->manager->refreshFrom_($mapping, $made[$alias], $own);
                }
            }
            foreach ($made as $alias => $entity) {
                [$parent, $property] = $links[$alias] ?? [null, null];
                if ($parent !== null && isset($made[$parent]) && isset($this->aliases[$parent]->inverse[$property])) {
                    $children[\TlaPhp\oid($made[$parent]) . $property] ??= [$made[$parent], $property, []];
                    if ($entity !== null && !in_array($entity, $children[\TlaPhp\oid($made[$parent]) . $property][2], true)) {
                        $children[\TlaPhp\oid($made[$parent]) . $property][2][] = $entity;
                    }
                }
            }
            $values = [];
            $objects = [];
            foreach ($scalars as [$kind, $name, $field]) {
                if ($kind === 'new') {
                    $objects[] = new $name(...array_map(fn ($one) => $one[1] === null ? $row[$one[0]] : ModelledMapping::fromStore($row[$one[0]], $one[1]), $field));
                } else {
                    $values[$name] = $field === null ? $row[$name] : ModelledMapping::fromStore($row[$name], $field);
                }
            }
            if ($entities === []) {
                $result = $objects === [] ? $values : ($values === [] && count($objects) === 1 ? $objects[0] : [...$objects, ...$values]);
            } else {
                $first = $made[$root] ?? reset($made);
                $result = $values === [] && $objects === [] ? $first : [$first, ...$objects] + $values;
                if ($values === [] && $objects === [] && in_array($result, $results, true)) {
                    continue;
                }
            }
            $field = $indexBy === null ? '' : explode('.', $indexBy)[1];
            if ($indexBy !== null && (isset($made[$root]) || array_key_exists($field, $values))) {
                $results[isset($made[$root]) ? $this->aliases[$root]->plain($made[$root], $field) : $values[$field]] = $result;
            } else {
                $results[] = $result;
            }
        }
        foreach ($children as [$parent, $property, $found]) {
            $collection = \TlaPhp\read_property($parent, $property);
            if ($collection instanceof PersistentCollection) {
                if (!$collection->isInitialized() || $this->refreshes) {
                    $collection->fill_($found);
                }
            } elseif ($collection === null && $found !== []) {
                \TlaPhp\write_property($parent, $property, $found[0]);
            }
        }
        return $results;
    }
    private static function modeOf(mixed $mode): int { return is_int($mode) ? $mode : (is_string($mode) ? \TlaPhp\unsupported("The hydration mode {$mode} is not modelled") : 1); }
    public function execute($parameters = null, $hydrationMode = null): mixed
    {
        if ($parameters !== null) {
            $this->setParameters($parameters);
        }
        return preg_match('/^\s*SELECT\b/i', $this->dql) === 1 ? $this->getResult(self::modeOf($hydrationMode)) : $this->run()[0];
    }
    public function getOneOrNullResult($hydrationMode = null): mixed
    {
        if ($hydrationMode === 4) {
            $values = $this->getSingleColumnResult();
            return count($values) > 1 ? throw new NonUniqueResultException() : ($values[0] ?? null);
        }
        $results = array_values($this->getResult(self::modeOf($hydrationMode)));
        return count($results) > 1 ? throw new NonUniqueResultException() : ($results[0] ?? null);
    }
    public function getSingleResult($hydrationMode = null): mixed { return $this->getOneOrNullResult($hydrationMode) ?? throw new NoResultException(); }
    /** Every row, flat: the fields of an entity as `alias_field`. */
    public function getScalarResult(): array
    {
        [$rows, [$items]] = $this->run();
        $results = [];
        foreach ($rows as $row) {
            $result = [];
            foreach ($items as $item) {
                if ($item[0] === 'entity') {
                    foreach ($this->aliases[$item[1]]->fields as $name => $field) {
                        $value = ModelledMapping::fromStore($row["{$item[1]}\${$field['column']}"], $field);
                        $result["{$item[1]}_" . str_replace('.', '_', $name)] = $value instanceof \BackedEnum ? $value->value : $value;
                    }
                } else {
                    $value = ($item[2] ?? null) === null ? $row[$item[1]] : ModelledMapping::fromStore($row[$item[1]], $item[2]);
                    $result[$item[1]] = $value;
                }
            }
            $results[] = $result;
        }
        return $results;
    }
    public function getSingleColumnResult(): array { return array_map(fn ($row) => reset($row), $this->getScalarResult()); }
    public function getSingleScalarResult(): mixed { $values = $this->getSingleColumnResult(); return match (count($values)) { 0 => throw new NoResultException(), 1 => $values[0], default => throw new NonUniqueResultException() }; }
    /** The fields of the entities as arrays, with those of joined relations inside. No entity is made. */
    public function getArrayResult(): array
    {
        [$rows, [$items, $links, $root, $indexBy]] = $this->run();
        $entities = array_values(array_column(array_filter($items, fn ($item) => $item[0] === 'entity'), 1));
        $scalars = array_values(array_filter($items, fn ($item) => $item[0] !== 'entity'));
        if ($entities !== [] && !in_array($root, $entities, true)) {
            \TlaPhp\unsupported('getArrayResult() of a query that does not select what it is from is not modelled');
        }
        $results = $places = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($scalars as [$kind, $name, $field]) {
                $kind === 'new' && \TlaPhp\unsupported('getArrayResult() of a query with NEW is not modelled');
                $value = $field === null ? $row[$name] : ModelledMapping::fromStore($row[$name], $field);
                $values[$name] = $value;
            }
            if ($entities === []) {
                $results[] = $values;
                continue;
            }
            $id = $row["{$root}\${$this->aliases[$root]->idColumn()}"];
            $position = $values === [] ? "r{$id}" : 'r' . count($results);
            if (!isset($results[$position])) {
                $results[$position] = ['of' => $this->toArray($root, $row), 'values' => $values, 'in' => []];
            }
            foreach ($entities as $alias) {
                if (isset($links[$alias])) {
                    $key = $row["{$alias}\${$this->aliases[$alias]->idColumn()}"];
                    $results[$position]['in'][$alias][$key === null ? '' : "{$row["{$links[$alias][0]}\${$this->aliases[$links[$alias][0]]->idColumn()}"]}|{$key}"] = $key === null ? null : [$row["{$links[$alias][0]}\${$this->aliases[$links[$alias][0]]->idColumn()}"], $key, $this->toArray($alias, $row)];
                }
            }
        }
        if ($entities === []) {
            return $results;
        }
        $found = [];
        foreach ($results as $one) {
            $array = $this->nest($root, $one['of'], $one['in'], $links, $entities);
            $result = $one['values'] === [] ? $array : [0 => $array] + $one['values'];
            if ($indexBy !== null) {
                $found[$array[explode('.', $indexBy)[1]]] = $result;
            } else {
                $found[] = $result;
            }
        }
        return $found;
    }
    private function toArray(string $alias, array $row): array
    {
        $array = [];
        foreach ($this->aliases[$alias]->fields as $name => $field) {
            $array[$name] = ModelledMapping::fromStore($row["{$alias}\${$field['column']}"], $field);
        }
        return $array;
    }
    private function nest(string $alias, array $array, array $in, array $links, array $entities): array
    {
        $id = $array[$this->aliases[$alias]->id];
        foreach ($links as $child => [$parent, $property]) {
            if ($parent !== $alias || !in_array($child, $entities, true)) {
                continue;
            }
            $mine = [];
            foreach ($in[$child] ?? [] as $one) {
                if ($one !== null && (string) $one[0] === (string) $id) {
                    $mine[] = $this->nest($child, $one[2], $in, $links, $entities);
                }
            }
            $isMany = isset($this->aliases[$alias]->inverse[$property]) && $this->aliases[$alias]->inverse[$property]['kind'] !== 'OneToOne';
            $array[$property] = $isMany ? $mine : ($mine[0] ?? null);
        }
        return $array;
    }
    public function toIterable(iterable $parameters = [], $hydrationMode = null): iterable { yield from $this->getResult(self::modeOf($hydrationMode)); }
}
}

namespace Doctrine\ORM\Mapping { class MappingException extends \Exception {} }
namespace Doctrine\ORM\Persisters\Exception { class UnrecognizedField extends \Exception {} }
namespace Doctrine\ORM\Query {
class QueryException extends \Exception {}
class Parameter
{
    public function __construct(private string|int $name_, private mixed $value_, private mixed $type_ = null) {}
    public function getName(): string { return (string) $this->name_; }
    public function getValue(): mixed { return $this->value_; }
    public function getType(): mixed { return $this->type_; }
    /** @return array{array<string, mixed>, array<string, mixed>} values and types by name, of an array or a collection of parameters */
    public static function read_(iterable $parameters): array
    {
        $values = $types = [];
        foreach ($parameters as $key => $value) {
            if ($value instanceof Parameter) {
                $values[$value->getName()] = $value->getValue();
                $types[$value->getName()] = $value->getType();
            } else {
                $values[ltrim((string) $key, ':')] = $value;
            }
        }
        return [$values, $types];
    }
    public static function list_(array $values, array $types)
    {
        $all = [];
        foreach ($values as $name => $value) {
            $all[] = new Parameter($name, $value, $types[$name] ?? null);
        }
        return new \Doctrine\Common\Collections\ArrayCollection($all);
    }
}
class Expr extends \Doctrine\DBAL\Query\ExpressionBuilder
{
    const WITH = 'WITH';
    const ON = 'ON';
    const INNER_JOIN = 'INNER';
    const LEFT_JOIN = 'LEFT';
    public function andX(...$x) { return new Expr\Andx($x); }
    public function orX(...$x) { return new Expr\Orx($x); }
    public function asc($expr) { return "{$expr} ASC"; }
    public function desc($expr) { return "{$expr} DESC"; }
    public function avg($x) { return "AVG({$x})"; }
    public function countDistinct(...$x) { return 'COUNT(DISTINCT ' . implode(', ', $x) . ')'; }
    public function sum($x, $y = null) { return $y === null ? parent::sum($x) : "{$x} + {$y}"; }
    public function diff($x, $y) { return "{$x} - {$y}"; }
    public function prod($x, $y) { return "{$x} * {$y}"; }
    public function quot($x, $y) { return "{$x} / {$y}"; }
    public function mod($x, $y) { return "MOD({$x}, {$y})"; }
    public function abs($x) { return "ABS({$x})"; }
    public function lower($x) { return "LOWER({$x})"; }
    public function upper($x) { return "UPPER({$x})"; }
    public function length($x) { return "LENGTH({$x})"; }
    public function trim($x) { return "TRIM({$x})"; }
    public function concat(...$x) { return 'CONCAT(' . implode(', ', $x) . ')'; }
    public function substring($x, int $from, ?int $len = null) { return "SUBSTRING({$x}, {$from}" . ($len === null ? '' : ", {$len}") . ')'; }
    public function notLike($x, $y) { return "{$x} NOT LIKE {$y}"; }
    public function exists($subquery) { return "EXISTS ({$subquery})"; }
    public function isMemberOf(string $x, string $y) { return "{$x} MEMBER OF {$y}"; }
    public function in($x, $y) { return is_object($y) ? "{$x} IN ({$y})" : parent::in($x, $y); }
    public function notIn($x, $y) { return is_object($y) ? "{$x} NOT IN ({$y})" : parent::notIn($x, $y); }
}
}
namespace Doctrine\ORM\Query\Expr {
/** Conditions that more can be added to. */
abstract class Composite
{
    const BETWEEN = '';
    private array $parts_ = [];
    public function __construct($args = []) { $this->addMultiple($args); }
    public function add($arg): static { if ($arg !== null && (string) $arg !== '') { $this->parts_[] = (string) $arg; } return $this; }
    public function addMultiple($args = []): static { foreach ((array) $args as $arg) { $this->add($arg); } return $this; }
    public function count(): int { return count($this->parts_); }
    public function getParts(): array { return $this->parts_; }
    public function __toString(): string { return count($this->parts_) === 1 ? $this->parts_[0] : implode(static::BETWEEN, array_map(fn ($one) => "({$one})", $this->parts_)); }
}
class Andx extends Composite { const BETWEEN = ' AND '; }
class Orx extends Composite { const BETWEEN = ' OR '; }
class Join { const INNER_JOIN = 'INNER'; const LEFT_JOIN = 'LEFT'; const ON = 'ON'; const WITH = 'WITH'; }
}

namespace Doctrine\ORM\Tools\Pagination {
/** A page of the entities of a query, and how many there are. The page is taken of all that the query gives, in one reading. */
class Paginator implements \Countable, \IteratorAggregate
{
    private $query_;
    private bool $joinsCollections_;
    public function __construct($query, bool $fetchJoinCollection = true) { $this->query_ = $query instanceof \Doctrine\ORM\QueryBuilder ? $query->getQuery() : $query; $this->joinsCollections_ = $fetchJoinCollection; }
    public function getQuery() { return $this->query_; }
    public function getFetchJoinCollection(): bool { return $this->joinsCollections_; }
    public function setUseOutputWalkers(?bool $useOutputWalkers): static { return $this; }
    private function whole(): \Doctrine\ORM\Query { return (clone $this->query_)->setMaxResults(null)->setFirstResult(null); }
    public function count(): int { return count($this->whole()->roots_()); }
    public function getIterator(): \Traversable
    {
        if (!$this->joinsCollections_ || $this->query_->getMaxResults() === null) {
            return new \ArrayIterator($this->query_->getResult());
        }
        $ids = array_slice($this->whole()->roots_(), $this->query_->getFirstResult(), $this->query_->getMaxResults());
        return new \ArrayIterator($ids === [] ? [] : $this->whole()->only_($ids)->getResult());
    }
}
}

namespace Doctrine\Common\Collections {
enum Order: string { case Ascending = 'ASC'; case Descending = 'DESC'; }
/** Conditions on the elements of a collection, or on the rows of a repository. */
class Criteria
{
    const ASC = 'ASC';
    const DESC = 'DESC';
    private array $orders_ = [];
    public function __construct(private mixed $where_ = null, ?array $orderings = null, private ?int $first_ = null, private ?int $limit_ = null) { $this->orderBy($orderings ?? []); }
    public static function create(...$arguments): static { return new static(); }
    public static function expr() { return new ExpressionBuilder(); }
    public function where($expression): static { $this->where_ = $expression; return $this; }
    public function andWhere($expression): static { $this->where_ = $this->where_ === null ? $expression : self::expr()->andX($this->where_, $expression); return $this; }
    public function orWhere($expression): static { $this->where_ = $this->where_ === null ? $expression : self::expr()->orX($this->where_, $expression); return $this; }
    public function getWhereExpression() { return $this->where_; }
    public function orderBy(array $orderings): static { $this->orders_ = array_map(self::order_(...), $orderings); return $this; }
    private static function order_(mixed $order): Order
    {
        if (is_string($order) && version_compare(\TlaPhp\version_of('doctrine/collections') ?? '2.0', '3.0', '>=')) {
            throw new \TypeError('Argument #1 ($order) must be of type Doctrine\Common\Collections\Order|SortDirection, string given');
        }
        return $order instanceof Order ? $order : Order::from(strtoupper($order));
    }
    public function orderings(): array { return $this->orders_; }
    public function getOrderings(): array { return array_map(fn ($order) => $order->value, $this->orders_); }
    public function setFirstResult(?int $firstResult): static { $this->first_ = $firstResult; return $this; }
    public function getFirstResult(): ?int { return $this->first_; }
    public function setMaxResults(?int $maxResults): static { $this->limit_ = $maxResults; return $this; }
    public function getMaxResults(): ?int { return $this->limit_; }
    /** @return array{string, array<string, mixed>} the condition as DQL, and its parameters */
    public function toDql_(string $alias, int $from): array
    {
        $values = [];
        $write = function (ModelledTest $test) use (&$write, &$values, $alias, $from): string {
            if (in_array($test->kind, ['and', 'or'], true)) {
                return implode(" {$test->kind} ", array_map(fn ($one) => "({$write($one)})", $test->value));
            }
            if ($test->kind === 'not') {
                return "NOT ({$write($test->value)})";
            }
            $field = str_contains($test->field, '.') ? $test->field : "{$alias}.{$test->field}";
            if ($test->value === null && in_array($test->kind, ['=', '<>'], true)) {
                return $field . ($test->kind === '=' ? ' IS NULL' : ' IS NOT NULL');
            }
            $name = 'criteria_' . ($from + count($values));
            $values[$name] = match ($test->kind) { 'contains' => "%{$test->value}%", 'startsWith' => "{$test->value}%", 'endsWith' => "%{$test->value}", default => $test->value };
            return match ($test->kind) {
                'in' => "{$field} IN (:{$name})", 'notIn' => "{$field} NOT IN (:{$name})", 'memberOf' => ":{$name} MEMBER OF {$field}",
                'contains', 'startsWith', 'endsWith' => "{$field} LIKE :{$name}",
                default => "{$field} {$test->kind} :{$name}",
            };
        };
        return [$write($this->where_), $values];
    }
    /** The elements that match, in memory. */
    public function filter_(array $elements): array
    {
        if ($this->where_ !== null) {
            $elements = array_filter($elements, $this->where_->holds(...));
        }
        if ($this->orders_ !== []) {
            uasort($elements, function ($a, $b) {
                foreach ($this->orders_ as $field => $order) {
                    $found = ModelledTest::read($a, $field) <=> ModelledTest::read($b, $field);
                    if ($found !== 0) {
                        return $order === Order::Descending ? -$found : $found;
                    }
                }
                return 0;
            });
        }
        return $this->first_ !== null || $this->limit_ !== null ? array_slice($elements, $this->first_ ?? 0, $this->limit_, true) : $elements;
    }
}
class ModelledTest
{
    public function __construct(public string $kind, public string $field, public mixed $value) {}
    public static function read(object $element, string $field): mixed
    {
        foreach (explode('.', $field) as $name) {
            foreach (['get', 'is', ''] as $prefix) {
                if (method_exists($element, $prefix . $name)) {
                    $element = $element->{$prefix . $name}();
                    continue 2;
                }
            }
            $element = \TlaPhp\read_property($element, $name);
        }
        return $element;
    }
    public function holds(object $element): bool
    {
        if ($this->kind === 'and' || $this->kind === 'or') {
            foreach ($this->value as $one) {
                if ($one->holds($element) === ($this->kind === 'or')) {
                    return $this->kind === 'or';
                }
            }
            return $this->kind === 'and';
        }
        if ($this->kind === 'not') {
            return !$this->value->holds($element);
        }
        $value = self::read($element, $this->field);
        return match ($this->kind) {
            '=' => $value === $this->value, '<>' => $value !== $this->value, '<' => $value < $this->value, '<=' => $value <= $this->value, '>' => $value > $this->value, '>=' => $value >= $this->value,
            'in' => in_array($value, $this->value, true), 'notIn' => !in_array($value, $this->value, true),
            'contains' => str_contains((string) $value, $this->value), 'startsWith' => str_starts_with((string) $value, $this->value), 'endsWith' => str_ends_with((string) $value, $this->value),
            'memberOf' => in_array($this->value, $value instanceof Collection ? $value->toArray() : $value, true),
        };
    }
}
class ExpressionBuilder
{
    public function andX(...$expressions) { return new ModelledTest('and', '', $expressions); }
    public function orX(...$expressions) { return new ModelledTest('or', '', $expressions); }
    public function not($expression) { return new ModelledTest('not', '', $expression); }
    public function eq(string $field, mixed $value) { return new ModelledTest('=', $field, $value); }
    public function neq(string $field, mixed $value) { return new ModelledTest('<>', $field, $value); }
    public function gt(string $field, mixed $value) { return new ModelledTest('>', $field, $value); }
    public function lt(string $field, mixed $value) { return new ModelledTest('<', $field, $value); }
    public function gte(string $field, mixed $value) { return new ModelledTest('>=', $field, $value); }
    public function lte(string $field, mixed $value) { return new ModelledTest('<=', $field, $value); }
    public function isNull(string $field) { return new ModelledTest('=', $field, null); }
    public function isNotNull(string $field) { return new ModelledTest('<>', $field, null); }
    public function in(string $field, array $values) { return new ModelledTest('in', $field, $values); }
    public function notIn(string $field, array $values) { return new ModelledTest('notIn', $field, $values); }
    public function contains(string $field, mixed $value) { return new ModelledTest('contains', $field, $value); }
    public function startsWith(string $field, mixed $value) { return new ModelledTest('startsWith', $field, $value); }
    public function endsWith(string $field, mixed $value) { return new ModelledTest('endsWith', $field, $value); }
    public function memberOf(string $field, mixed $value) { return new ModelledTest('memberOf', $field, $value); }
}
}




namespace Doctrine\Common {
interface EventSubscriber {}
class EventArgs { public static function getEmptyInstance(): self { return new self(); } }

/** Tells listeners. The one of an entity manager knows those of the application: they are built when they first hear something. */
class EventManager
{
    /** @var array<string, list<object|string>> */
    private array $listeners = [];
    /** @var list<string>|null classes that say themselves what they listen to, until they are asked */
    private ?array $subscribers = null;

    public function __construct(bool $isOfApplication = false)
    {
        if (!$isOfApplication) {
            return;
        }
        $byPriority = [];
        foreach (\Doctrine\ORM\ModelledListeners::tagged('doctrine.event_listener', 'Doctrine\\Bundle\\DoctrineBundle\\Attribute\\AsDoctrineListener', ['event', 'priority', 'connection', 'before', 'after']) as [$class, $tag]) {
            $byPriority[$tag['priority'] ?? 0][] = [$tag['event'], $class];
        }
        krsort($byPriority);
        foreach (array_merge([], ...$byPriority) as [$event, $class]) {
            $this->listeners[$event][] = $class;
        }
        $marked = \TlaPhp\is_used('symfony.php') ? \TlaPhp\classes_of('Doctrine\\Bundle\\DoctrineBundle\\EventSubscriber\\EventSubscriberInterface') : [];
        if ($marked !== [] || (\TlaPhp\is_used('symfony.php') && \TlaPhp\file_has('config/services.yaml', '/doctrine\\.event_subscriber/'))) {
            foreach (\Doctrine\ORM\ModelledListeners::services() as $class => ['autoconfigure' => $isAutomatic, 'tags' => $tags]) {
                if (($isAutomatic && in_array($class, $marked, true)) || in_array('doctrine.event_subscriber', array_column($tags, 'name'), true)) {
                    $this->subscribers[] = $class;
                }
            }
        }
        foreach (\Gedmo\ModelledExtensions::listeners() as $listener) {
            $this->addEventSubscriber($listener);
        }
    }
    private function askSubscribers(): void
    {
        [$classes, $this->subscribers] = [$this->subscribers ?? [], null];
        foreach ($classes as $class) {
            $this->addEventSubscriber(\TlaPhp\Php\Container::get()->make($class));
        }
    }
    public function dispatchEvent(string $eventName, ?EventArgs $eventArgs = null): void
    {
        if ($this->subscribers !== null) {
            $this->askSubscribers();
        }
        foreach ($this->getListeners($eventName) as $listener) {
            $listener->{!method_exists($listener, $eventName) && method_exists($listener, '__invoke') ? '__invoke' : $eventName}($eventArgs ?? EventArgs::getEmptyInstance());
        }
    }
    public function getListeners(string $event): array
    {
        foreach ($this->listeners[$event] ?? [] as $key => $listener) {
            if (is_string($listener)) {
                $this->listeners[$event][$key] = \TlaPhp\Php\Container::get()->make($listener);
            }
        }
        return $this->listeners[$event] ?? [];
    }
    public function getAllListeners(): array { $all = []; foreach ($this->listeners as $event => $_) { $all[$event] = $this->getListeners($event); } return $all; }
    public function hasListeners(string $event): bool { return $this->subscribers !== null || ($this->listeners[$event] ?? []) !== []; }
    public function addEventListener(string|array $events, object $listener): void
    {
        foreach ((array) $events as $event) {
            if (!in_array($listener, $this->listeners[$event] ?? [], true)) {
                $this->listeners[$event][] = $listener;
            }
        }
    }
    public function removeEventListener(string|array $events, object $listener): void
    {
        foreach ((array) $events as $event) {
            $this->listeners[$event] = array_values(array_filter($this->getListeners($event), fn ($one) => $one !== $listener));
        }
    }
    public function addEventSubscriber(object $subscriber): void { $this->addEventListener($subscriber->getSubscribedEvents(), $subscriber); }
    public function removeEventSubscriber(object $subscriber): void { $this->removeEventListener($subscriber->getSubscribedEvents(), $subscriber); }
}
}

namespace Doctrine\Persistence\Event {
class LifecycleEventArgs extends \Doctrine\Common\EventArgs
{
    private object $object_;
    private object $manager_;
    public function __construct(object $object, object $objectManager) { [$this->object_, $this->manager_] = [$object, $objectManager]; }
    public function getObject() { return $this->object_; }
    public function getObjectManager() { return $this->manager_; }
    /** ORM 3 took these two away. */
    private function needOld_(string $method): void
    {
        if (version_compare(ltrim(\TlaPhp\version_of('doctrine/orm') ?? '3', 'v'), '3', '>=')) {
            throw new \Error('Call to undefined method ' . $this::class . "::{$method}()");
        }
    }
    public function getEntity() { $this->needOld_('getEntity'); return $this->object_; }
    public function getEntityManager() { $this->needOld_('getEntityManager'); return $this->manager_; }
}
class ManagerEventArgs extends \Doctrine\Common\EventArgs
{
    private object $manager_;
    public function __construct(object $objectManager) { $this->manager_ = $objectManager; }
    public function getObjectManager() { return $this->manager_; }
    public function getEntityManager()
    {
        if (version_compare(ltrim(\TlaPhp\version_of('doctrine/orm') ?? '3', 'v'), '3', '>=')) {
            throw new \Error('Call to undefined method ' . $this::class . '::getEntityManager()');
        }
        return $this->manager_;
    }
}
}

namespace Doctrine\ORM\Event {
class LifecycleEventArgs extends \Doctrine\Persistence\Event\LifecycleEventArgs {}
class PrePersistEventArgs extends LifecycleEventArgs {}
class PostPersistEventArgs extends LifecycleEventArgs {}
class PostUpdateEventArgs extends LifecycleEventArgs {}
class PreRemoveEventArgs extends LifecycleEventArgs {}
class PostRemoveEventArgs extends LifecycleEventArgs {}
class PostLoadEventArgs extends LifecycleEventArgs {}
class PreFlushEventArgs extends \Doctrine\Persistence\Event\ManagerEventArgs {}
class OnFlushEventArgs extends \Doctrine\Persistence\Event\ManagerEventArgs {}
class PostFlushEventArgs extends \Doctrine\Persistence\Event\ManagerEventArgs {}
class OnClearEventArgs extends \Doctrine\Persistence\Event\ManagerEventArgs {}
class PreUpdateEventArgs extends LifecycleEventArgs
{
    private array $changes_;
    public function __construct(object $entity, $em, array &$changeSet) { parent::__construct($entity, $em); $this->changes_ = &$changeSet; }
    public function getEntityChangeSet(): array { return $this->changes_; }
    public function hasChangedField(string $field): bool { return isset($this->changes_[$field]); }
    public function getOldValue(string $field): mixed { $this->need_($field); return $this->changes_[$field][0]; }
    public function getNewValue(string $field): mixed { $this->need_($field); return $this->changes_[$field][1]; }
    public function setNewValue(string $field, mixed $value): void { $this->need_($field); $this->changes_[$field][1] = $value; }
    private function need_(string $field): void
    {
        if (!isset($this->changes_[$field])) {
            throw new \InvalidArgumentException("Field \"{$field}\" is not a valid field of the entity \"" . get_debug_type($this->getObject()) . '" in PreUpdateEventArgs.');
        }
    }
}
}

namespace Doctrine\ORM {
class Events
{
    const preRemove = 'preRemove'; const postRemove = 'postRemove'; const prePersist = 'prePersist'; const postPersist = 'postPersist'; const preUpdate = 'preUpdate'; const postUpdate = 'postUpdate'; const postLoad = 'postLoad'; const loadClassMetadata = 'loadClassMetadata'; const onClassMetadataNotFound = 'onClassMetadataNotFound'; const preFlush = 'preFlush'; const onFlush = 'onFlush'; const postFlush = 'postFlush'; const onClear = 'onClear';
    /** Those that a method of an entity or of its listener may be for. */
    const ALL_ = ['preRemove', 'postRemove', 'prePersist', 'postPersist', 'preUpdate', 'postUpdate', 'postLoad', 'preFlush'];
}

/** What config/packages/doctrine.yaml says. */
class ModelledConfiguration
{
    private static ?array $read = null;
    private static function read(): array { return self::$read ??= (\TlaPhp\yaml('config/packages/doctrine.yaml') ?? \TlaPhp\yaml('config/packages/doctrine.yml') ?? [])['doctrine'] ?? []; }
    public static function orm(): array
    {
        $orm = self::read()['orm'] ?? [];
        return ($orm['entity_managers'][$orm['default_entity_manager'] ?? 'default'] ?? []) + $orm;
    }
    public static function dbal(): array { return self::read()['dbal'] ?? []; }
    /** @return array<string, array{class: string, enabled?: bool, parameters?: array}> */
    public static function filters(): array { return array_map(fn ($filter) => is_string($filter) ? ['class' => $filter] : $filter, self::orm()['filters'] ?? []); }
}
}

namespace Doctrine\ORM\Query {
class FilterCollection
{
    private array $enabled = [];
    private array $suspended = [];
    private array $classes = [];
    public function __construct(private \Doctrine\ORM\EntityManager $manager_)
    {
        foreach (\Doctrine\ORM\ModelledConfiguration::filters() as $name => $filter) {
            $this->classes[$name] = $filter['class'];
        }
        foreach (\Doctrine\ORM\ModelledConfiguration::filters() as $name => $filter) {
            if (($filter['enabled'] ?? false) === true) {
                $this->enabled[$name] = $this->make($name);
            }
        }
        ksort($this->enabled);
    }
    private function make(string $name): Filter\SQLFilter
    {
        $filter = new ($this->classes[$name])($this->manager_);
        foreach (\Doctrine\ORM\ModelledConfiguration::filters()[$name]['parameters'] ?? [] as $parameter => $value) {
            $filter->setParameter($parameter, $value);
        }
        return $filter;
    }
    public function getEnabledFilters(): array { return $this->enabled; }
    public function getSuspendedFilters(): array { return $this->suspended; }
    public function enable(string $name): Filter\SQLFilter
    {
        if (!$this->has($name)) {
            throw new \InvalidArgumentException("Filter '{$name}' does not exist.");
        }
        $this->enabled[$name] ??= $this->make($name);
        unset($this->suspended[$name]);
        ksort($this->enabled);
        return $this->enabled[$name];
    }
    public function disable(string $name): Filter\SQLFilter { $filter = $this->getFilter($name); unset($this->enabled[$name]); return $filter; }
    public function suspend(string $name): Filter\SQLFilter { $filter = $this->disable($name); $this->suspended[$name] = $filter; return $filter; }
    public function restore(string $name): Filter\SQLFilter
    {
        if (!isset($this->suspended[$name])) {
            throw new \InvalidArgumentException("Filter '{$name}' is not suspended.");
        }
        $this->enabled[$name] = $this->suspended[$name];
        unset($this->suspended[$name]);
        ksort($this->enabled);
        return $this->enabled[$name];
    }
    public function getFilter(string $name): Filter\SQLFilter { return $this->enabled[$name] ?? throw new \InvalidArgumentException("Filter '{$name}' is not enabled."); }
    public function has(string $name): bool { return isset($this->classes[$name]); }
    public function isEnabled(string $name): bool { return isset($this->enabled[$name]); }
    public function isSuspended(string $name): bool { return isset($this->suspended[$name]); }
    public function isClean(): bool { return true; }
    public function setFiltersStateDirty(): void {}
}
}
namespace Doctrine\ORM\Query\Filter {
abstract class SQLFilter
{
    private \Doctrine\ORM\EntityManager $manager_;
    private array $given_ = [];
    final public function __construct($em) { $this->manager_ = $em; }
    final public function setParameter(string $name, mixed $value, ?string $type = null): static { $this->given_[$name] = [$value, false]; return $this; }
    final public function setParameterList(string $name, array $values, string $type = 'string'): static { $this->given_[$name] = [$values, true]; return $this; }
    private function given(string $name): array { return $this->given_[$name] ?? throw new \InvalidArgumentException("Parameter '{$name}' does not exist."); }
    final public function getParameter(string $name): string { return $this->getConnection()->quote((string) $this->given($name)[0]); }
    final public function getParameterList(string $name): string { return implode(',', array_map(fn ($value) => $this->getConnection()->quote((string) $value), $this->given($name)[0])); }
    final public function hasParameter(string $name): bool { return isset($this->given_[$name]); }
    final protected function getConnection() { return $this->manager_->getConnection(); }
    protected function manager_() { return $this->manager_; }
    abstract public function addFilterConstraint(\Doctrine\ORM\Mapping\ClassMetadata $targetEntity, string $targetTableAlias): string;
}
}

namespace Doctrine\ORM\Mapping {
/** One field or relation of an entity, read with -> or as an array. */
class ModelledItem implements \ArrayAccess
{
    public function __construct(private array $values_) {}
    public function __get(string $name): mixed { return $this->values_[$name] ?? null; }
    public function __isset(string $name): bool { return isset($this->values_[$name]); }
    public function offsetExists($offset): bool { return isset($this->values_[$offset]); }
    public function offsetGet($offset): mixed { return $this->values_[$offset] ?? null; }
    public function offsetSet($offset, $value): void { \TlaPhp\unsupported('Changing the mapping of an entity is not modelled'); }
    public function offsetUnset($offset): void { \TlaPhp\unsupported('Changing the mapping of an entity is not modelled'); }
    public function isToMany(): bool { return in_array($this->values_['kind'] ?? '', ['OneToMany', 'ManyToMany'], true); }
    public function isToOne(): bool { return in_array($this->values_['kind'] ?? '', ['OneToOne', 'ManyToOne'], true); }
    public function isManyToMany(): bool { return ($this->values_['kind'] ?? '') === 'ManyToMany'; }
    public function isOneToMany(): bool { return ($this->values_['kind'] ?? '') === 'OneToMany'; }
    public function isManyToOne(): bool { return ($this->values_['kind'] ?? '') === 'ManyToOne'; }
    public function isOneToOne(): bool { return ($this->values_['kind'] ?? '') === 'OneToOne'; }
    public function isOwningSide(): bool { return ($this->values_['kind'] ?? '') !== 'OneToMany' && ($this->values_['mappedBy'] ?? null) === null; }
}

/** What listeners, filters and repositories ask about the mapping of an entity. */
class ClassMetadata
{
    private static array $made = [];
    public string $name;
    public string $rootEntityName;
    public array $table;
    public array $identifier;
    public array $fieldMappings = [];
    public array $associationMappings = [];
    public bool $isMappedSuperclass = false;
    public ?string $versionField;
    private \Doctrine\ORM\ModelledMapping $mapping_;

    public static function of_(\Doctrine\ORM\ModelledMapping $mapping): self
    {
        if (!isset(self::$made[$mapping->class])) {
            $made = self::$made[$mapping->class] = new self();
            [$made->mapping_, $made->name, $made->rootEntityName, $made->table, $made->identifier, $made->versionField] = [$mapping, $mapping->class, $mapping->class, ['name' => $mapping->table], [$mapping->id], $mapping->version];
            foreach ($mapping->fields as $name => $field) {
                $made->fieldMappings[$name] = new ModelledItem(['fieldName' => $name, 'type' => $field['type'], 'columnName' => $field['column'], 'nullable' => $field['nullable'], 'length' => $field['length'], 'unique' => $field['unique'], 'enumType' => $field['enum'], 'id' => $name === $mapping->id, 'precision' => $field['precision'], 'scale' => $field['scale']]);
            }
            foreach ([...$mapping->owning, ...$mapping->inverse] as $name => $relation) {
                $made->associationMappings[$name] = new ModelledItem(['fieldName' => $name, 'sourceEntity' => $mapping->class, 'targetEntity' => $relation['target'], 'kind' => $relation['kind'], 'mappedBy' => $relation['mappedBy'], 'cascade' => $relation['cascade'], 'orphanRemoval' => $relation['orphanRemoval']]);
            }
        }
        return self::$made[$mapping->class];
    }
    public function getName(): string { return $this->name; }
    public function getReflectionClass() { return new \ReflectionClass($this->name); }
    public function getTableName(): string { return $this->table['name']; }
    public function getIdentifier(): array { return $this->identifier; }
    public function getIdentifierFieldNames(): array { return $this->identifier; }
    public function getSingleIdentifierFieldName(): string { return $this->identifier[0]; }
    public function getSingleIdentifierColumnName(): string { return $this->mapping_->idColumn(); }
    public function getIdentifierColumnNames(): array { return [$this->mapping_->idColumn()]; }
    public function isIdentifier(string $fieldName): bool { return $fieldName === $this->identifier[0]; }
    public function getIdentifierValues(object $entity): array { \TlaPhp\wake($entity); $id = $this->mapping_->get($entity, $this->identifier[0]); return $id === null ? [] : [$this->identifier[0] => $id]; }
    public function hasField(string $fieldName): bool { return isset($this->fieldMappings[$fieldName]); }
    public function hasAssociation(string $fieldName): bool { return isset($this->associationMappings[$fieldName]); }
    public function getFieldNames(): array { return array_keys($this->fieldMappings); }
    public function getAssociationNames(): array { return array_keys($this->associationMappings); }
    public function getColumnNames(?array $fieldNames = null): array { return array_map($this->getColumnName(...), $fieldNames ?? $this->getFieldNames()); }
    public function getColumnName(string $fieldName): string { return $this->fieldMappings[$fieldName]?->columnName ?? $fieldName; }
    public function getFieldName(string $columnName): string { foreach ($this->fieldMappings as $name => $field) { if ($field->columnName === $columnName) { return $name; } } return $columnName; }
    public function getFieldForColumn(string $columnName): string { return $this->getFieldName($columnName); }
    public function getTypeOfField(string $fieldName): ?string { return ($this->fieldMappings[$fieldName] ?? null)?->type; }
    public function getFieldMapping(string $fieldName) { return $this->fieldMappings[$fieldName] ?? throw new MappingException("No mapping found for field '{$fieldName}' on class '{$this->name}'."); }
    public function getAssociationMapping(string $fieldName) { return $this->associationMappings[$fieldName] ?? throw new MappingException("No mapping found for field '{$fieldName}' on class '{$this->name}'."); }
    public function getAssociationMappings(): array { return $this->associationMappings; }
    public function getAssociationTargetClass(string $assocName): string { return ($this->associationMappings[$assocName] ?? throw new \InvalidArgumentException("Association name expected, '{$assocName}' is not an association."))->targetEntity; }
    public function isCollectionValuedAssociation(string $fieldName): bool { return isset($this->associationMappings[$fieldName]) && $this->associationMappings[$fieldName]->isToMany(); }
    public function isSingleValuedAssociation(string $fieldName): bool { return isset($this->associationMappings[$fieldName]) && $this->associationMappings[$fieldName]->isToOne(); }
    public function isAssociationWithSingleJoinColumn(string $fieldName): bool { return isset($this->mapping_->owning[$fieldName]); }
    public function isAssociationInverseSide(string $assocName): bool { return ($this->associationMappings[$assocName]?->mappedBy ?? null) !== null; }
    public function getSingleAssociationJoinColumnName(string $fieldName): string { return $this->mapping_->owning[$fieldName]['column']; }
    public function isNullable(string $fieldName): bool { return $this->fieldMappings[$fieldName]?->nullable ?? false; }
    public function getFieldValue(object $entity, string $field): mixed { return isset($this->fieldMappings[$field]) ? $this->mapping_->plain($entity, $field) : \TlaPhp\read_property($entity, $field); }
    public function setFieldValue(object $entity, string $field, mixed $value): void { isset($this->fieldMappings[$field]) ? $this->mapping_->set($entity, $field, $value) : \TlaPhp\write_property($entity, $field, $value); }
    public function newInstance(): object { return \TlaPhp\construct($this->name, null); }
}
class ClassMetadataFactory
{
    public function getMetadataFor(string $className) { return ClassMetadata::of_(\Doctrine\ORM\ModelledMapping::of($className)); }
    public function hasMetadataFor(string $className): bool { return \Doctrine\ORM\ModelledMapping::isEntity($className); }
    public function isTransient(string $className): bool { return !\Doctrine\ORM\ModelledMapping::isEntity($className); }
    public function getAllMetadata(): array { return array_map($this->getMetadataFor(...), \Doctrine\ORM\ModelledSchema::entities()); }
}
}

namespace Doctrine\DBAL\Schema { interface DefaultExpression {} }
namespace Doctrine\DBAL\Schema\DefaultExpression {
class CurrentTimestamp implements \Doctrine\DBAL\Schema\DefaultExpression {}
class CurrentDate implements \Doctrine\DBAL\Schema\DefaultExpression {}
class CurrentTime implements \Doctrine\DBAL\Schema\DefaultExpression {}
}
namespace Doctrine\Bundle\DoctrineBundle\EventSubscriber { interface EventSubscriberInterface extends \Doctrine\Common\EventSubscriber {} }
