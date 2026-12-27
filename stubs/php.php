<?php

declare(strict_types=1);

// Classes of PHP itself, and the Model class scenarios use, as the interpreter
// of `tla php` runs them. This file is read, never executed.

namespace {

interface Traversable {}
interface Iterator extends Traversable
{
    public function current(): mixed;
    public function key(): mixed;
    public function next(): void;
    public function rewind(): void;
    public function valid(): bool;
}
interface IteratorAggregate extends Traversable
{
    public function getIterator(): Traversable;
}
interface OuterIterator extends Iterator { public function getInnerIterator(): ?Iterator; }
interface RecursiveIterator extends Iterator { public function hasChildren(): bool; public function getChildren(): ?RecursiveIterator; }
interface SeekableIterator extends Iterator { public function seek(int $offset): void; }
interface SplObserver { public function update(SplSubject $subject): void; }
interface SplSubject { public function attach(SplObserver $observer): void; public function detach(SplObserver $observer): void; public function notify(): void; }
#[\AllowDynamicProperties]
final class __PHP_Incomplete_Class
{
    public function __get(string $name): mixed
    {
        \TlaPhp\incomplete($this, 'access a property');
        return null;
    }
    public function __isset(string $name): bool
    {
        \TlaPhp\incomplete($this, 'access a property');
        return false;
    }
    public function __set(string $name, mixed $value): void { \TlaPhp\incomplete($this, 'modify a property'); }
    public function __unset(string $name): void { \TlaPhp\incomplete($this, 'modify a property'); }
    public function __call(string $name, array $arguments): mixed { \TlaPhp\incomplete($this, 'call a method'); }
}
interface Serializable { public function serialize(); public function unserialize(string $data); }
interface ArrayAccess
{
    public function offsetExists(mixed $offset): bool;
    public function offsetGet(mixed $offset): mixed;
    public function offsetSet(mixed $offset, mixed $value): void;
    public function offsetUnset(mixed $offset): void;
}
interface Countable
{
    public function count(): int;
}
interface Stringable
{
    public function __toString(): string;
}
interface JsonSerializable
{
    public function jsonSerialize(): mixed;
}
interface UnitEnum {}
interface BackedEnum extends UnitEnum {}
interface Throwable extends Stringable {}
class stdClass {}
final class Closure
{
    private function __construct() {}
    public static function bind(Closure $closure, ?object $newThis, object|string|null $newScope = 'static'): ?Closure {}
    public function bindTo(?object $newThis, object|string|null $newScope = 'static'): ?Closure {}
    public function call(object $newThis, mixed ...$args): mixed {}
    public static function fromCallable(callable $callback): Closure {}
    /** @since 8.5 */
    public static function getCurrent(): Closure {}
}
final class Generator implements Iterator
{
    public function current(): mixed {}
    public function key(): mixed {}
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool {}
    public function send(mixed $value): mixed {}
    public function throw(Throwable $exception): mixed {}
    public function getReturn(): mixed {}
    public function __debugInfo(): array {}
}
#[Attribute(Attribute::TARGET_CLASS)]
final class Attribute
{
    const TARGET_CLASS = 1;
    const TARGET_FUNCTION = 2;
    const TARGET_METHOD = 4;
    const TARGET_PROPERTY = 8;
    const TARGET_CLASS_CONSTANT = 16;
    const TARGET_PARAMETER = 32;
    const TARGET_CONSTANT = 64;
    const TARGET_ALL = 127;
    const IS_REPEATABLE = 128;
    public function __construct(public int $flags = Attribute::TARGET_ALL) {}
}
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::TARGET_CLASS_CONSTANT | Attribute::TARGET_CONSTANT | Attribute::TARGET_CLASS)]
final class Deprecated
{
    public readonly ?string $message;
    public readonly ?string $since;
    public function __construct(?string $message = null, ?string $since = null)
    {
        $this->message = $message;
        $this->since = $since;
    }
}
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final class NoDiscard
{
    public readonly ?string $message;
    public function __construct(?string $message = null) { $this->message = $message; }
}
#[Attribute(Attribute::TARGET_PARAMETER)]
final class SensitiveParameter { public function __construct() {} }
#[Attribute(Attribute::TARGET_CLASS)]
final class AllowDynamicProperties { public function __construct() {} }
#[Attribute(Attribute::TARGET_METHOD)]
final class ReturnTypeWillChange { public function __construct() {} }
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY)]
final class Override { public function __construct() {} }
#[Attribute(Attribute::TARGET_ALL)]
final class DelayedTargetValidation {}
final class SensitiveParameterValue
{
    public function __construct(private readonly mixed $value) {}
    public function getValue(): mixed { return $this->value; }
    public function dump_(): array { return []; }
}

class Exception implements Throwable
{
    protected $message = '';
    private string $string = '';
    protected $code = 0;
    protected string $file = '';
    protected int $line = 0;
    private array $trace = [];
    private ?Throwable $previous = null;

    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        if (func_num_args() > 0) {
            $this->message = $message; // without arguments, that of the class stays
        }
        if ($code !== 0) {
            $this->code = $code;
        }
        $this->previous = $previous ?? $this->previous;
    }

    final public function getMessage(): string { return (string) $this->message; }
    public function __wakeup()
    {
        // Text that was changed may hold anything. The types of the other properties are checked anyway.
        if (isset($this->message) && !is_string($this->message)) {
            unset($this->message);
        }
        if (isset($this->code) && !is_int($this->code) && (PHP_VERSION_ID < 80400 || (PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80514) || !is_string($this->code))) {
            unset($this->code);
        }
    }
    final public function getCode() { return $this->code; }
    final public function getPrevious(): ?Throwable { return $this->previous; }
    final public function getFile(): string { return $this->file; }
    final public function getLine(): int { return $this->line; }
    // Only a program that runs as on the command line keeps its calls. Elsewhere these are for logs.
    final public function getTrace(): array { return $this->trace; }
    final public function getTraceAsString(): string { return \TlaPhp\trace_text($this->trace); }
    public function __toString(): string { return \TlaPhp\exception_text($this); }
    private function __clone(): void {}
}

class Error implements Throwable
{
    protected $message = '';
    private string $string = '';
    protected $code = 0;
    protected string $file = '';
    protected int $line = 0;
    private array $trace = [];
    private ?Throwable $previous = null;

    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        if (func_num_args() > 0) {
            $this->message = $message; // without arguments, that of the class stays
        }
        if ($code !== 0) {
            $this->code = $code;
        }
        $this->previous = $previous ?? $this->previous;
    }

    final public function getMessage(): string { return (string) $this->message; }
    public function __wakeup()
    {
        // Text that was changed may hold anything. The types of the other properties are checked anyway.
        if (isset($this->message) && !is_string($this->message)) {
            unset($this->message);
        }
        if (isset($this->code) && !is_int($this->code) && (PHP_VERSION_ID < 80400 || (PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80514) || !is_string($this->code))) {
            unset($this->code);
        }
    }
    final public function getCode() { return $this->code; }
    final public function getPrevious(): ?Throwable { return $this->previous; }
    final public function getFile(): string { return $this->file; }
    final public function getLine(): int { return $this->line; }
    // Only a program that runs as on the command line keeps its calls. Elsewhere these are for logs.
    final public function getTrace(): array { return $this->trace; }
    final public function getTraceAsString(): string { return \TlaPhp\trace_text($this->trace); }
    public function __toString(): string { return \TlaPhp\exception_text($this); }
    private function __clone(): void {}
}

class ErrorException extends Exception
{
    protected int $severity = E_ERROR;

    public function __construct(string $message = '', int $code = 0, int $severity = E_ERROR, ?string $filename = null, ?int $line = null, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->severity = $severity;
        if ($filename !== null) {
            $this->file = $filename;
        }
        if ($line !== null) {
            $this->line = $line;
        } elseif ($filename !== null) {
            $this->line = 0;
        }
    }

    final public function getSeverity(): int { return $this->severity; }
}
class CompileError extends Error {}
class ParseError extends CompileError {}
class ClosedGeneratorException extends Exception {}
class TypeError extends Error {}
class ValueError extends Error {}
class ArithmeticError extends Error {}
class DivisionByZeroError extends ArithmeticError {}
class ArgumentCountError extends TypeError {}
class AssertionError extends Error {}
class UnhandledMatchError extends Error {}
class JsonException extends Exception {}
/** @since 8.4 */
class RequestParseBodyException extends Exception {}
class LogicException extends Exception {}
class BadFunctionCallException extends LogicException {}
class BadMethodCallException extends BadFunctionCallException {}
class DomainException extends LogicException {}
class InvalidArgumentException extends LogicException {}
class LengthException extends LogicException {}
class OutOfRangeException extends LogicException {}
class RuntimeException extends Exception {}
class OutOfBoundsException extends RuntimeException {}
class OverflowException extends RuntimeException {}
class RangeException extends RuntimeException {}
class UnderflowException extends RuntimeException {}
class UnexpectedValueException extends RuntimeException {}
class DateError extends Error {}
class DateObjectError extends DateError {}
class DateRangeError extends DateError {}
class DateException extends Exception {}
class DateInvalidOperationException extends DateException {}
class DateMalformedPeriodStringException extends DateException {}
class DateMalformedStringException extends DateException {}
class DateMalformedIntervalStringException extends DateException {}
class DateInvalidTimeZoneException extends DateException {}

class Normalizer
{
    const FORM_D = 4; const NFD = 4; const FORM_KD = 8; const NFKD = 8; const FORM_C = 16; const NFC = 16; const FORM_KC = 32; const NFKC = 32; const FORM_KC_CF = 48; const NFKC_CF = 48;
    public static function normalize(string $string, int $form = self::FORM_C): string|false { return normalizer_normalize($string, $form); }
    public static function isNormalized(string $string, int $form = self::FORM_C): bool { return normalizer_is_normalized($string, $form); }
}

/** Of PHP 8.6, and of the polyfill for older ones. */
enum SortDirection { case Ascending; case Descending; }

class ArrayIterator implements SeekableIterator, ArrayAccess, Serializable, Countable
{
    use \TlaPhp\Php\ArrayStorage;
    const STD_PROP_LIST = 1;
    const ARRAY_AS_PROPS = 2;

    private array $keys = [];
    private int $at = 0;

    public function __construct($array = [], int $flags = 0)
    {
        self::check_($array, 'ArrayIterator', '__construct');
        $this->fill_($array, 'ArrayIterator', '__construct', $flags, \TlaPhp\given() < 2);
        $this->keys = is_array($array) ? $this->keys_() : []; // a lazy object waits
        $this->at = 0;
    }

    public function dump_(): array { return $this->items === null ? [] : ["\0ArrayIterator\0storage" => $this->items]; }
    public function adopt_(object $source): void
    {
        $this->items = $source;
        $this->setFlags_(($source->rawFlags_() & 0xFFFF) | 1 << 25);
        [$this->keys, $this->at] = [$this->keys_(), 0];
    }
    /** A copy goes over the same array, from the start. */
    public function clone_(object $of): void
    {
        if ($this->items !== null) {
            $this->adopt_($of);
            return;
        }
        [$this->keys, $this->at] = [$this->keys_(), 0];
    }
    public function __serialize(): array { return [$this->flags & 0x100FFFF, $this->items, $this->ownProperties_('ArrayIterator'), null]; }
    public function __unserialize(array $data): void
    {
        $this->unserialize_($data, 'ArrayIterator');
        [$this->keys, $this->at] = [$this->keys_(), 0];
    }
    public function __debugInfo(): array { return \TlaPhp\table('read', $this) + $this->dump_(); }
    /** Goes past what was taken out, and to what was put in after the last one. */
    private function settle_(): void
    {
        $items = is_array($this->items) ? $this->items : $this->all_();
        $size = count($this->keys);
        while ($this->at < $size && !array_key_exists($this->keys[$this->at], $items)) {
            $this->at++;
        }
        if ($this->at === $size && count($items) > 0) {
            $last = $size === 0 ? null : $this->keys[$size - 1];
            $all = $this->keys_();
            if ($size === 0) {
                $this->keys = $all;
            } elseif ($all !== [] && $all[count($all) - 1] !== $last && array_key_exists($last, $items)) {
                array_push($this->keys, ...array_slice($all, array_search($last, $all, true) + 1));
            }
        }
    }
    public function current(): mixed
    {
        $this->settle_();
        return isset($this->keys[$this->at]) ? $this->read_($this->keys[$this->at]) : null;
    }
    public function key(): string|int|null { $this->settle_(); return $this->keys[$this->at] ?? null; }
    public function next(): void
    {
        $this->settle_();
        if ($this->at < count($this->keys)) {
            $this->at++;
        }
    }
    public function rewind(): void { $this->at = 0; $this->keys = $this->keys_(); }
    public function valid(): bool { $this->settle_(); return isset($this->keys[$this->at]); }
    public function seek(int $offset): void
    {
        $this->rewind();
        $this->at = $offset < 0 || $offset >= count($this->keys) ? throw new OutOfBoundsException("Seek position {$offset} is out of range") : $offset;
    }
}
class RecursiveArrayIterator extends ArrayIterator implements RecursiveIterator
{
    const CHILD_ARRAYS_ONLY = 4;

    public function hasChildren(): bool
    {
        $current = ArrayIterator::current();
        return is_array($current) || (is_object($current) && ($this->rawFlags_() & self::CHILD_ARRAYS_ONLY) === 0);
    }
    public function getChildren(): ?RecursiveArrayIterator
    {
        $current = ArrayIterator::current();
        if (is_object($current) && ($this->rawFlags_() & self::CHILD_ARRAYS_ONLY) !== 0) {
            return null;
        }
        return $current === null ? null : ($current instanceof static ? $current : new static($current, $this->rawFlags_() & 0xFFFF));
    }
}

/** The extension phpredis. */
class RedisException extends Exception {}
class Redis
{
    use \TlaPhp\Php\RedisCommands, \TlaPhp\Php\RedisStructures;
    const FLAVOR = 'phpredis';
    const MISSING = false;
    const NUMBERS = false;
    const IS_SHARED = true;
    public function __construct(?array $options = null) {}
    public function connect($host, $port = 6379, $timeout = 0, $persistent = null, $retry = 0, $read = 0) { return true; }
    public function pconnect($host, $port = 6379, $timeout = 0, $persistent = null, $retry = 0, $read = 0) { return true; }
    public function auth($credentials) { return true; }
    public function select($db) { return $db === 0 ? true : \TlaPhp\unsupported('Only one database of Redis is modelled'); }
    public function close() { return true; }
    public function set($key, $value, $options = null)
    {
        if (!is_array($options)) {
            return $this->set_($key, $value, $options === null ? null : (int) $options, null);
        }
        $words = [];
        foreach ($options as $name => $option) {
            $words = is_int($name) ? [...$words, $option] : [...$words, $name, $option];
        }
        return $this->set_($key, $value, ...self::options_($words));
    }
    public function eval($script, $args = [], $num_keys = 0) { return count($args) === 2 && $num_keys === 1 ? $this->release_($script, $args[0], $args[1]) : \TlaPhp\unsupported('This script in Redis is not modelled'); }
}
class ArrayObject implements IteratorAggregate, ArrayAccess, Serializable, Countable
{
    use \TlaPhp\Php\ArrayStorage;
    const STD_PROP_LIST = 1;
    const ARRAY_AS_PROPS = 2;

    private string $iteratorClass = 'ArrayIterator';

    public function __construct($array = [], int $flags = 0, $iteratorClass = ArrayIterator::class)
    {
        self::check_($array, 'ArrayObject', '__construct');
        $this->iteratorClass = self::needIterator_($iteratorClass, '__construct', 3);
        $this->fill_($array, 'ArrayObject', '__construct', $flags, \TlaPhp\given() < 2);
    }
    private static function needIterator_(mixed $class, string $method, int $position): string
    {
        return is_string($class) && class_exists($class) && is_a($class, 'ArrayIterator', true) ? (new ReflectionClass($class))->getName() : throw new TypeError("ArrayObject::{$method}(): Argument #{$position} (\$iteratorClass) must be a class name derived from ArrayIterator, " . (is_scalar($class) ? $class : get_debug_type($class)) . ' given');
    }

    public function dump_(): array { return $this->items === null ? [] : ["\0ArrayObject\0storage" => $this->items]; }
    /** A copy has an array of its own. */
    public function clone_(object $of): void
    {
        if ($this->items !== null) {
            $this->items = $of->all_();
            $this->setFlags_($this->flags & 0xFFFF);
        }
    }
    public function __serialize(): array { return [$this->flags & 0x100FFFF, $this->items, $this->ownProperties_('ArrayObject'), $this->iteratorClass === 'ArrayIterator' ? null : $this->iteratorClass]; }
    public function __unserialize(array $data): void
    {
        $this->unserialize_($data, 'ArrayObject');
        $class = $data[3] ?? 'ArrayIterator';
        if (!class_exists($class)) {
            throw new UnexpectedValueException("Cannot deserialize ArrayObject with iterator class '{$class}'; no such class exists");
        }
        if (!is_a($class, 'Iterator', true)) {
            throw new UnexpectedValueException("Cannot deserialize ArrayObject with iterator class '{$class}'; this class does not implement the Iterator interface");
        }
        $this->iteratorClass = $class;
    }
    public function __debugInfo(): array { return \TlaPhp\table('read', $this) + $this->dump_(); }
    public function getIterator(): Iterator
    {
        $iterator = $this->iteratorClass === 'ArrayIterator' ? new ArrayIterator() : \TlaPhp\construct($this->iteratorClass, null);
        $iterator->adopt_($this);
        return $iterator;
    }
    public function exchangeArray($array): array
    {
        self::check_($array, 'ArrayObject', 'exchangeArray');
        $this->needIdle_();
        $old = $this->all_();
        $this->fill_($array, 'ArrayObject', 'exchangeArray');
        return $old;
    }
    public function setIteratorClass($iteratorClass): void { $this->iteratorClass = self::needIterator_($iteratorClass, 'setIteratorClass', 1); }
    public function getIteratorClass(): string { return $this->iteratorClass; }
}

class SplObjectStorage implements Countable, SeekableIterator, Serializable, ArrayAccess
{
    private array $objects = [];
    private array $data = [];
    private int $at = 0;
    /** From where on the current entry is looked for: it goes on after one that was removed. */
    private int $place = 0;
    /** Where each object is, by its number or by what getHash() says; only on the command line, where numbers are those of PHP. */
    private ?array $places = null;
    private ?bool $hashes = null;

    public function dump_(): array
    {
        $entries = [];
        foreach ($this->objects as $at => $object) {
            $entries[] = ['obj' => $object, 'inf' => $this->data[$at]];
        }
        return \TlaPhp\is_command_line() ? \TlaPhp\table('read', $this) + ["\0SplObjectStorage\0storage" => $entries] : ["\0SplObjectStorage\0storage" => $entries];
    }
    public function clone_(object $of): void { $this->at = $this->place = 0; }
    public function __debugInfo(): array { return $this->dump_(); }
    public function __serialize(): array
    {
        $entries = [];
        foreach ($this->objects as $at => $object) {
            array_push($entries, $object, $this->data[$at]);
        }
        return [$entries, \TlaPhp\is_command_line() ? \TlaPhp\table('read', $this) : \TlaPhp\Php\own_properties($this, self::class)];
    }
    public function __unserialize(array $data): void
    {
        if (!is_array($data[0] ?? null) || !is_array($data[1] ?? null)) {
            throw new UnexpectedValueException('Incomplete or ill-typed serialization data');
        }
        if (count($data[0]) % 2 !== 0) {
            throw new UnexpectedValueException('Odd number of elements');
        }
        foreach (array_chunk($data[0], 2) as [$object, $info]) {
            $this->put_(is_object($object) ? $object : throw new UnexpectedValueException('Non-object key'), $info);
        }
        \TlaPhp\Php\restore_properties($this, $data[1]);
    }
    private function key_(object $object): int|string
    {
        $this->hashes ??= static::class !== self::class && \TlaPhp\declared_in(static::class, 'getHash');
        if (!$this->hashes) {
            return spl_object_id($object);
        }
        $hash = $this->getHash($object);
        return is_string($hash) ? "#{$hash}" : throw new TypeError(static::class . '::getHash(): Return value must be of type string, ' . get_debug_type($hash) . ' returned');
    }
    private function find(object $object): int|false
    {
        if (!\TlaPhp\is_command_line()) {
            return array_search($object, $this->objects, true);
        }
        return $this->places[$this->key_($object)] ?? false;
    }
    public function put_(object $object, mixed $info = null): void
    {
        $key = \TlaPhp\is_command_line() ? $this->key_($object) : null;
        $at = $key === null ? $this->find($object) : $this->places[$key] ?? false;
        if ($at === false) {
            $this->objects[] = $object;
            $at = array_key_last($this->objects);
            if ($key !== null) {
                $this->places[$key] = $at;
            }
        }
        $old = $this->data[$at] ?? null;
        $this->data[$at] = $info;
    }
    /** What unset() does, which leaves the current entry as it is. */
    public function drop_(object $object): bool
    {
        $key = \TlaPhp\is_command_line() ? $this->key_($object) : null;
        $at = $key === null ? $this->find($object) : $this->places[$key] ?? false;
        if ($at === false) {
            return false;
        }
        if ($key !== null) {
            unset($this->places[$key]);
        }
        $old = [$this->objects[$at], $this->data[$at]];
        unset($this->objects[$at], $this->data[$at]);
        return true;
    }
    private function current_(): ?int
    {
        if ($this->objects === []) {
            return null;
        }
        for ($last = array_key_last($this->objects); $this->place <= $last; $this->place++) {
            if (isset($this->objects[$this->place])) {
                return $this->place;
            }
        }
        return null;
    }
    #[Deprecated(since: '8.5', message: 'use method SplObjectStorage::offsetSet() instead')]
    public function attach(object $object, mixed $info = null): void { $this->put_($object, $info); }
    #[Deprecated(since: '8.5', message: 'use method SplObjectStorage::offsetUnset() instead')]
    public function detach(object $object): void { $this->offsetUnset($object); }
    #[Deprecated(since: '8.5', message: 'use method SplObjectStorage::offsetExists() instead')]
    public function contains(object $object): bool { return $this->find($object) !== false; }
    public function addAll(SplObjectStorage $storage): int
    {
        for ($at = 0; $storage->objects !== [] && $at <= array_key_last($storage->objects); $at++) {
            if (isset($storage->objects[$at])) {
                $this->put_($storage->objects[$at], $storage->data[$at]);
            }
        }
        $this->at = 0;
        return count($this->objects);
    }
    public function removeAll(SplObjectStorage $storage): int
    {
        for ($at = 0; $storage->objects !== [] && $at <= array_key_last($storage->objects); $at++) {
            while (isset($storage->objects[$at]) && $this->drop_($storage->objects[$at]));
        }
        $this->at = $this->place = 0;
        return count($this->objects);
    }
    public function removeAllExcept(SplObjectStorage $storage): int
    {
        for ($at = 0; $this->objects !== [] && $at <= array_key_last($this->objects); $at++) {
            $object = $this->objects[$at] ?? null;
            if ($object !== null && !$storage->has_($object)) {
                $this->drop_($object);
            }
        }
        $this->at = $this->place = 0;
        return count($this->objects);
    }
    /** Calls offsetExists() of a class that has its own. */
    public function has_(object $object): bool { return static::class !== self::class && \TlaPhp\declared_in(static::class, 'offsetExists') ? $this->offsetExists($object) : $this->find($object) !== false; }
    public function getInfo(): mixed { return $this->data[$this->current_() ?? -1] ?? null; }
    public function setInfo(mixed $info): void
    {
        $at = $this->current_();
        if ($at !== null) {
            $old = $this->data[$at];
            $this->data[$at] = $info;
        }
    }
    public function count(int $mode = COUNT_NORMAL): int { return count($this->objects); }
    public function rewind(): void { $this->at = $this->place = 0; }
    public function valid(): bool { return $this->current_() !== null; }
    public function key(): int { return $this->at; }
    public function current(): object { return $this->objects[$this->current_() ?? -1] ?? throw new RuntimeException('Called current() on invalid iterator'); }
    public function next(): void
    {
        if ($this->current_() !== null) {
            $this->place++;
        }
        $this->at++;
    }
    public function seek(int $offset): void
    {
        if ($offset < 0 || $offset >= count($this->objects)) {
            throw new OutOfBoundsException("Seek position {$offset} is out of range");
        }
        if ($offset < $this->at || $offset === 0) {
            $this->at = $this->place = 0;
        }
        while ($this->at < $offset) {
            self::next();
        }
    }
    public function serialize(): string
    {
        $values = [count($this->objects)];
        foreach ($this->objects as $at => $object) {
            array_push($values, $object, $this->data[$at]);
        }
        $values[] = \TlaPhp\table('read', $this);
        $texts = \TlaPhp\serialized($values);
        $text = 'x:' . array_shift($texts);
        $members = array_pop($texts);
        foreach (array_chunk($texts, 2) as [$object, $info]) {
            $text .= "{$object},{$info};";
        }
        return "{$text}m:{$members}";
    }
    public function unserialize(string $data): void
    {
        if ($data === '') {
            return;
        }
        \TlaPhp\parts('open', $data);
        try {
            $isRead = \TlaPhp\parts('skip', 'x:') && is_int(($count = \TlaPhp\parts('next'))[0] ?? null);
            if ($isRead) {
                \TlaPhp\parts('back');
                $isRead = $count[0] >= 0;
            }
            for ($left = $isRead ? $count[0] : 0; $left > 0 && $isRead; $left--) {
                $isRead = \TlaPhp\parts('skip', ';') && in_array(\TlaPhp\parts('peek'), ['O', 'C', 'r'], true) && ($object = \TlaPhp\parts('next')) !== null;
                $info = [null];
                if ($isRead && \TlaPhp\parts('peek') === ',') {
                    \TlaPhp\parts('skip', ',');
                    $isRead = ($info = \TlaPhp\parts('next')) !== null;
                }
                if ($isRead = $isRead && is_object($object[0])) {
                    $this->put_($object[0], $info[0]);
                }
            }
            if (!$isRead || !\TlaPhp\parts('skip', ';m:') || !is_array(($members = \TlaPhp\parts('next'))[0] ?? null)) {
                throw new UnexpectedValueException('Error at offset ' . \TlaPhp\parts('at') . ' of ' . strlen($data) . ' bytes');
            }
            \TlaPhp\Php\restore_properties($this, $members[0]);
        } finally {
            \TlaPhp\parts('close');
        }
    }
    public function offsetExists($object): bool { return $this->find($this->check_($object, 'offsetExists')) !== false; }
    private function check_(mixed $object, string $method): object { return is_object($object) ? $object : throw new TypeError("SplObjectStorage::{$method}(): Argument #1 (\$object) must be of type object, " . get_debug_type($object) . ' given'); }
    public function offsetGet($object): mixed
    {
        $at = $this->find($this->check_($object, 'offsetGet'));
        if ($at === false) {
            throw new UnexpectedValueException('Object not found');
        }
        return $this->data[$at];
    }
    public function offsetSet(mixed $object = null, mixed $info = null): void { $this->put_($this->check_($object, 'offsetSet'), $info); }
    public function offsetUnset($object): void
    {
        $this->drop_($this->check_($object, 'offsetUnset'));
        $this->at = $this->place = 0;
    }
    public function getHash(object $object): string { return spl_object_hash($object); }
}

final class WeakMap implements ArrayAccess, Countable, IteratorAggregate
{
    /** What it holds where a program does not run as on the command line, and nothing says when an object is gone. */
    private ?SplObjectStorage $entries = null;

    public function __construct()
    {
        if (!\TlaPhp\weak('map', $this)) {
            $this->entries = new SplObjectStorage();
        }
    }
    public function dump_(): array
    {
        $entries = [];
        foreach (\TlaPhp\weak('all', $this) as [$key, $value]) {
            $entries[] = ['key' => $key, 'value' => $value];
        }
        return $entries;
    }
    private function check_(mixed $object): object { return is_object($object) ? $object : throw new TypeError($object === null ? 'Cannot append to WeakMap' : 'WeakMap key must be an object'); }
    public function offsetExists($object): bool
    {
        $this->check_($object ?? 0);
        return $this->entries === null ? \TlaPhp\weak('has', $this, $object) && \TlaPhp\weak('get', $this, $object) !== null : $this->entries->offsetExists($object);
    }
    public function offsetGet($object): mixed
    {
        $this->check_($object ?? 0);
        if ($this->entries !== null) {
            return $this->entries->offsetGet($object);
        }
        return \TlaPhp\weak('has', $this, $object) ? \TlaPhp\weak('get', $this, $object) : throw new Error('Object ' . $object::class . '#' . spl_object_id($object) . ' not contained in WeakMap');
    }
    public function offsetSet($object, mixed $value): void
    {
        $this->check_($object);
        $this->entries === null ? \TlaPhp\weak('set', $this, $object, $value) : $this->entries->offsetSet($object, $value);
    }
    public function offsetUnset($object): void
    {
        $this->check_($object ?? 0);
        $this->entries === null ? \TlaPhp\weak('unset', $this, $object) : $this->entries->offsetUnset($object);
    }
    public function count(): int
    {
        if ($this->entries !== null) {
            \TlaPhp\unsupported('count() of a WeakMap is not modelled: nothing says here when an object is gone, and its entry with it');
        }
        return count(\TlaPhp\weak('all', $this));
    }
    public function getIterator(): Iterator
    {
        if ($this->entries !== null) {
            \TlaPhp\unsupported('Iterating over a WeakMap is not modelled');
        }
        foreach (\TlaPhp\weak('all', $this) as [$key, $value]) {
            yield $key => $value;
        }
    }
}
final class HashContext
{
    public string $algo;
    public string $data;
    public bool $isOver;
    private function __construct() {}
    public function __serialize(): array { throw new Exception("HashContext for algorithm \"{$this->algo}\" cannot be serialized"); }
}
final class WeakReference
{
    public function __construct() { throw new Error('Direct instantiation of WeakReference is not allowed, use WeakReference::create instead'); }
    public static function create(object $object): WeakReference { return \TlaPhp\weak('create', $object); }
    public function get(): ?object { return \TlaPhp\weak('target', $this); }
    public function dump_(): array { return PHP_VERSION_ID < 80400 ? [] : ['object' => $this->get()]; }
}

class SplDoublyLinkedList implements Iterator, Countable, ArrayAccess, Serializable
{
    const IT_MODE_LIFO = 2;
    const IT_MODE_FIFO = 0;
    const IT_MODE_DELETE = 1;
    const IT_MODE_KEEP = 0;
    protected array $items = [];
    private int $mode = 0;
    private int $at = 0;

    public function dump_(): array { return ["\0SplDoublyLinkedList\0flags" => $this->flags_(), "\0SplDoublyLinkedList\0dllist" => $this->items]; }
    public function __debugInfo(): array { return $this->dump_(); }
    protected function flags_(): int { return $this->mode; }
    public function __serialize(): array { return [$this->flags_(), $this->items, \TlaPhp\Php\own_properties($this, self::class)]; }
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3 || !is_int($data[0] ?? null) || !is_array($data[1] ?? null) || !is_array($data[2] ?? null)) {
            throw new UnexpectedValueException('Incomplete or ill-typed serialization data');
        }
        [$this->mode, $this->items] = [$data[0] & 3, array_values($data[1])];
        \TlaPhp\Php\restore_properties($this, $data[2]);
    }
    public function push(mixed $value): void { $this->items[] = $value; }
    public function pop(): mixed
    {
        if ($this->items === []) {
            throw new RuntimeException("Can't pop from an empty datastructure");
        }
        return array_pop($this->items);
    }
    public function shift(): mixed
    {
        if ($this->items === []) {
            throw new RuntimeException("Can't shift from an empty datastructure");
        }
        return array_shift($this->items);
    }
    public function unshift(mixed $value): void { array_unshift($this->items, $value); }
    public function top(): mixed { return $this->items === [] ? throw new RuntimeException("Can't peek at an empty datastructure") : $this->items[count($this->items) - 1]; }
    public function bottom(): mixed { return $this->items === [] ? throw new RuntimeException("Can't peek at an empty datastructure") : $this->items[0]; }
    public function isEmpty(): bool { return $this->items === []; }
    public function count(): int { return count($this->items); }
    public function toArray(): array { return $this->items; }
    public function setIteratorMode(int $mode): int
    {
        if (($this->flags_() & 4) !== 0 && ($mode & 2) !== ($this->flags_() & 2)) {
            throw new RuntimeException("Iterators' LIFO/FIFO modes for SplStack/SplQueue objects are frozen");
        }
        $this->mode = $mode & 3;
        return $this->flags_();
    }
    public function getIteratorMode(): int { return $this->flags_(); }
    private function isLast_(): bool { return ($this->flags_() & 2) !== 0; }
    /** What foreach goes over, which has a place of its own in the list. */
    public function each_(): Iterator
    {
        $deletes = ($this->flags_() & 1) !== 0;
        if ($this->isLast_()) {
            for ($at = count($this->items) - 1; $at >= 0 && $at < count($this->items); $at--) {
                yield $at => $this->items[$at];
                if ($deletes) {
                    array_pop($this->items);
                }
            }
        } else {
            for ($at = 0; $at < count($this->items); $at += $deletes ? 0 : 1) {
                yield $at => $this->items[$at];
                if ($deletes) {
                    array_shift($this->items);
                }
            }
        }
    }
    public function rewind(): void { $this->at = $this->isLast_() ? count($this->items) - 1 : 0; }
    public function valid(): bool { return $this->at >= 0 && $this->at < count($this->items); }
    public function current(): mixed { return $this->items[$this->at] ?? null; }
    public function key(): int { return $this->at; }
    public function next(): void
    {
        $deletes = ($this->flags_() & 1) !== 0;
        if ($this->isLast_()) {
            if ($deletes && $this->items !== []) {
                array_pop($this->items);
            }
            $this->at--;
        } elseif ($deletes) {
            array_shift($this->items);
        } else {
            $this->at++;
        }
    }
    public function prev(): void { $this->at += $this->isLast_() ? 1 : -1; }
    private function find_(mixed $index, string $method): int
    {
        if (!is_int($index) && !is_bool($index) && !(is_string($index) && (string) (int) $index === $index)) {
            throw new TypeError("SplDoublyLinkedList::{$method}(): Argument #1 (\$index) must be of type int, " . get_debug_type($index) . ' given');
        }
        $index = (int) $index;
        if ($index < 0 || $index >= count($this->items)) {
            throw new OutOfRangeException("SplDoublyLinkedList::{$method}(): Argument #1 (\$index) is out of range");
        }
        return $this->isLast_() ? count($this->items) - 1 - $index : $index;
    }
    public function add(int $index, mixed $value): void
    {
        if ($index === count($this->items)) {
            $this->push($value);
            return;
        }
        array_splice($this->items, $this->find_($index, 'add'), 0, [$value]);
    }
    public function offsetExists($index): bool { return $index >= 0 && $index < count($this->items); }
    public function offsetGet($index): mixed { return $this->items[$this->find_($index, 'offsetGet')]; }
    public function offsetSet($index, mixed $value): void
    {
        if ($index === null) {
            $this->items[] = $value;
        } else {
            $this->items[$this->find_($index, 'offsetSet')] = $value;
        }
    }
    public function offsetUnset($index): void { array_splice($this->items, $this->find_($index, 'offsetUnset'), 1); }
    public function serialize(): string { // Writing an object may take away what comes after it.
        $text = \TlaPhp\serialized([$this->flags_(), ...$this->items]);
        return implode(':', array_slice($text, 0, count($this->items) + 1)); }
    public function unserialize(string $data): void
    {
        if ($data === '') {
            return;
        }
        while ($this->items !== []) {
            array_pop($this->items);
        }
        \TlaPhp\parts('open', $data);
        try {
            $flags = \TlaPhp\parts('next');
            if ($isRead = is_int($flags[0] ?? null)) {
                $this->mode = $flags[0] & 3;
            }
            while ($isRead && \TlaPhp\parts('peek') === ':') {
                \TlaPhp\parts('skip', ':');
                if ($isRead = ($item = \TlaPhp\parts('next')) !== null) {
                    $this->items[] = $item[0];
                }
            }
            if (!$isRead || \TlaPhp\parts('peek') !== '') {
                throw new UnexpectedValueException('Error at offset ' . \TlaPhp\parts('at') . ' of ' . strlen($data) . ' bytes');
            }
        } finally {
            \TlaPhp\parts('close');
        }
    }
}
class SplQueue extends SplDoublyLinkedList
{
    protected function flags_(): int { return parent::flags_() & 1 | 4; }
    public function enqueue(mixed $value): void { $this->push($value); }
    public function dequeue(): mixed { return $this->shift(); }
}
class SplStack extends SplDoublyLinkedList
{
    protected function flags_(): int { return parent::flags_() & 1 | 6; }
}

function date_create(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTime|false { try { return new DateTime($datetime, $timezone); } catch (Exception) { return false; } }
function date_create_immutable(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTimeImmutable|false { try { return new DateTimeImmutable($datetime, $timezone); } catch (Exception) { return false; } }
function date_create_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTime|false { return DateTime::createFromFormat($format, $datetime, $timezone); }
function date_create_immutable_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTimeImmutable|false { return DateTimeImmutable::createFromFormat($format, $datetime, $timezone); }
function date_format(DateTimeInterface $object, string $format): string { return $object->format($format); }
function date_modify(DateTime $object, string $modifier): DateTime|false { return $object->modify($modifier); }
function date_add(DateTime $object, DateInterval $interval): DateTime { return $object->add($interval); }
function date_sub(DateTime $object, DateInterval $interval): DateTime { return $object->sub($interval); }
function date_diff(DateTimeInterface $baseObject, DateTimeInterface $targetObject, bool $absolute = false): DateInterval { return $baseObject->diff($targetObject, $absolute); }
function date_timestamp_get(DateTimeInterface $object): int { return $object->getTimestamp(); }
function date_timestamp_set(DateTime $object, int $timestamp): DateTime { return $object->setTimestamp($timestamp); }
function date_timezone_get(DateTimeInterface $object): DateTimeZone|false { return $object->getTimezone(); }
function date_timezone_set(DateTime $object, DateTimeZone $timezone): DateTime { return $object->setTimezone($timezone); }
function date_offset_get(DateTimeInterface $object): int { return $object->getOffset(); }
function date_date_set(DateTime $object, int $year, int $month, int $day): DateTime { return $object->setDate($year, $month, $day); }
function date_isodate_set(DateTime $object, int $year, int $week, int $dayOfWeek = 1): DateTime { return $object->setISODate($year, $week, $dayOfWeek); }
function date_time_set(DateTime $object, int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTime { return $object->setTime($hour, $minute, $second, $microsecond); }
function date_get_last_errors(): array|false { return DateTime::getLastErrors(); }
function date_interval_create_from_date_string(string $datetime): DateInterval|false { return DateInterval::createFromDateString($datetime); }
function date_interval_format(DateInterval $object, string $format): string { return $object->format($format); }
function timezone_open(string $timezone): DateTimeZone|false { try { return new DateTimeZone($timezone); } catch (Exception) { return false; } }
function timezone_name_get(DateTimeZone $object): string { return $object->getName(); }
function timezone_offset_get(DateTimeZone $object, DateTimeInterface $datetime): int { return $object->getOffset($datetime); }
function timezone_identifiers_list(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): array { return DateTimeZone::listIdentifiers($timezoneGroup, $countryCode); }
function timezone_abbreviations_list(): array { return DateTimeZone::listAbbreviations(); }

enum RoundingMode { case HalfAwayFromZero; case HalfTowardsZero; case HalfEven; case HalfOdd; case TowardsZero; case AwayFromZero; case NegativeInfinity; case PositiveInfinity; }
final class finfo
{
    public function __construct(private int $flags = FILEINFO_NONE, ?string $magic_database = null) {}
    public function set_flags(int $flags): bool { $this->flags = $flags; return true; }
    public function buffer(string $string, int $flags = FILEINFO_NONE, $context = null): string|false { return \TlaPhp\finfo($string, $flags ?: $this->flags); }
    public function file(string $filename, int $flags = FILEINFO_NONE, $context = null): string|false
    {
        if (is_dir($filename)) {
            return 'directory';
        }
        $text = file_get_contents($filename);
        return $text === false ? false : $this->buffer($text, $flags);
    }
}
function finfo_open(int $flags = FILEINFO_NONE, ?string $magic_database = null): finfo|false { return new finfo($flags); }
function finfo_buffer(finfo $finfo, string $string, int $flags = FILEINFO_NONE, $context = null): string|false { return $finfo->buffer($string, $flags); }
function finfo_file(finfo $finfo, string $filename, int $flags = FILEINFO_NONE, $context = null): string|false { return $finfo->file($filename, $flags); }
function finfo_close(finfo $finfo): true { return true; }
function mime_content_type(string $filename): string|false { return (new finfo(FILEINFO_MIME_TYPE))->file($filename); }
function getimagesize(string $filename): array|false { $text = file_get_contents($filename); return $text === false ? false : getimagesizefromstring($text); }

class PDOException extends RuntimeException
{
    public ?array $errorInfo = null;
}

class PDO
{
    public static function getAvailableDrivers(): array { return ['mysql', 'pgsql']; }
    const FETCH_DEFAULT = 0; const FETCH_LAZY = 1; const FETCH_ASSOC = 2; const FETCH_NUM = 3; const FETCH_BOTH = 4; const FETCH_OBJ = 5; const FETCH_BOUND = 6; const FETCH_COLUMN = 7; const FETCH_CLASS = 8; const FETCH_INTO = 9; const FETCH_FUNC = 10; const FETCH_NAMED = 11; const FETCH_KEY_PAIR = 12;
    const FETCH_GROUP = 65536; const FETCH_UNIQUE = 196608; const FETCH_CLASSTYPE = 262144; const FETCH_SERIALIZE = 524288; const FETCH_PROPS_LATE = 1048576;
    const FETCH_ORI_NEXT = 0; const FETCH_ORI_PRIOR = 1; const FETCH_ORI_FIRST = 2; const FETCH_ORI_LAST = 3; const FETCH_ORI_ABS = 4; const FETCH_ORI_REL = 5; const CURSOR_FWDONLY = 0; const CURSOR_SCROLL = 1;
    const ATTR_AUTOCOMMIT = 0; const ATTR_PREFETCH = 1; const ATTR_TIMEOUT = 2; const ATTR_ERRMODE = 3; const ATTR_SERVER_VERSION = 4; const ATTR_CLIENT_VERSION = 5; const ATTR_SERVER_INFO = 6; const ATTR_CONNECTION_STATUS = 7; const ATTR_CASE = 8; const ATTR_CURSOR_NAME = 9; const ATTR_CURSOR = 10; const ATTR_ORACLE_NULLS = 11; const ATTR_PERSISTENT = 12; const ATTR_STATEMENT_CLASS = 13; const ATTR_FETCH_TABLE_NAMES = 14; const ATTR_FETCH_CATALOG_NAMES = 15; const ATTR_DRIVER_NAME = 16; const ATTR_STRINGIFY_FETCHES = 17; const ATTR_MAX_COLUMN_LEN = 18; const ATTR_DEFAULT_FETCH_MODE = 19; const ATTR_EMULATE_PREPARES = 20; const ATTR_DEFAULT_STR_PARAM = 21;
    const CASE_NATURAL = 0; const CASE_UPPER = 1; const CASE_LOWER = 2; const NULL_NATURAL = 0; const NULL_EMPTY_STRING = 1; const NULL_TO_STRING = 2; const ERR_NONE = '00000'; const ERRMODE_WARNING = 1;
    const MYSQL_ATTR_FOUND_ROWS = 1005;
    const MYSQL_ATTR_USE_BUFFERED_QUERY = 1000; const MYSQL_ATTR_LOCAL_INFILE = 1001; const MYSQL_ATTR_INIT_COMMAND = 1002; const MYSQL_ATTR_COMPRESS = 1003; const MYSQL_ATTR_DIRECT_QUERY = 1004; const MYSQL_ATTR_IGNORE_SPACE = 1006; const MYSQL_ATTR_SSL_KEY = 1007; const MYSQL_ATTR_SSL_CERT = 1008; const MYSQL_ATTR_SSL_CA = 1009; const MYSQL_ATTR_SSL_CAPATH = 1010; const MYSQL_ATTR_SSL_CIPHER = 1011; const MYSQL_ATTR_SERVER_PUBLIC_KEY = 1012; const MYSQL_ATTR_MULTI_STATEMENTS = 1013; const MYSQL_ATTR_SSL_VERIFY_SERVER_CERT = 1014; const MYSQL_ATTR_LOCAL_INFILE_DIRECTORY = 1015;
    const PGSQL_ATTR_DISABLE_PREPARES = 1000; const PGSQL_TRANSACTION_IDLE = 0; const PGSQL_TRANSACTION_ACTIVE = 1; const PGSQL_TRANSACTION_INTRANS = 2; const PGSQL_TRANSACTION_INERROR = 3; const PGSQL_TRANSACTION_UNKNOWN = 4;
    const ERRMODE_SILENT = 0;
    const ERRMODE_EXCEPTION = 2;
    const PARAM_NULL = 0;
    const PARAM_INT = 1;
    const PARAM_STR = 2;
    const PARAM_BOOL = 5;
    const PARAM_LOB = 3;
    const IS_SHARED = true;

    private bool $isOpen = false;
    private mixed $lastId = 0;
    private int $mode = self::FETCH_BOTH;
    private bool $isNative = false;
    private bool $isText = false;
    /** mysql, pgsql, or another one, which is not modelled and only quotes names in its own way. */
    private string $driver = 'mysql';
    /** The connection with an open transaction, of this process. */
    private static ?PDO $busy = null;
    private bool $countsFound = false;

    public static function connect(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null): static
    {
        $class = static::class === self::class ? match (strstr($dsn, ':', true)) { 'pgsql' => Pdo\Pgsql::class, 'mysql' => Pdo\Mysql::class, 'sqlite' => Pdo\Sqlite::class, default => self::class } : static::class;
        return new $class($dsn, $username, $password, $options);
    }
    public function __construct(string $dsn = '', ?string $username = null, ?string $password = null, ?array $options = null)
    {
        $isPostgres = \TlaPhp\Php\Db::isPostgres();
        $this->driver = $dsn === '' ? ($isPostgres ? 'pgsql' : 'mysql') : explode(':', $dsn)[0];
        if ($isPostgres !== ($this->driver === 'pgsql') && ($isPostgres || $this->driver === 'pgsql')) {
            \TlaPhp\unsupported('This connection is to ' . ($isPostgres ? 'another database than PostgreSQL, and the scenario runs on PostgreSQL: use --database mysql' : 'PostgreSQL, and the scenario runs on MySQL: use --database postgres') . ", or #[Scenario(database: '" . ($isPostgres ? 'mysql' : 'postgres') . "')]");
        }
        $this->isNative = $isPostgres;
        $this->name = preg_match('/[:;]\s*dbname=([^;]+)/', $dsn, $match) === 1 ? trim($match[1]) : 'app';
        foreach ($options ?? [] as $attribute => $value) {
            // Only a new connection can have this one.
            if ($attribute === self::MYSQL_ATTR_FOUND_ROWS) {
                $this->countsFound = (bool) $value;
            } else {
                $this->setAttribute($attribute, $value);
            }
        }
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        if ($attribute === self::ATTR_DEFAULT_FETCH_MODE) {
            $this->mode = $value;
        } elseif ($attribute === self::ATTR_EMULATE_PREPARES) {
            $this->isNative = !$value;
        } elseif ($attribute === self::ATTR_STRINGIFY_FETCHES) {
            $this->isText = (bool) $value;
        } elseif ($attribute === self::ATTR_TIMEOUT || $attribute === self::ATTR_PERSISTENT || (in_array($attribute, [self::ATTR_CASE, self::ATTR_ORACLE_NULLS], true) && $value === 0) || ($attribute === self::ATTR_AUTOCOMMIT && $value) || ($this->driver === 'pgsql' ? $attribute === self::PGSQL_ATTR_DISABLE_PREPARES : in_array($attribute, [self::MYSQL_ATTR_USE_BUFFERED_QUERY, self::MYSQL_ATTR_COMPRESS, self::MYSQL_ATTR_DIRECT_QUERY, self::MYSQL_ATTR_LOCAL_INFILE, self::MYSQL_ATTR_SSL_KEY, self::MYSQL_ATTR_SSL_CERT, self::MYSQL_ATTR_SSL_CA, self::MYSQL_ATTR_SSL_CAPATH, self::MYSQL_ATTR_SSL_CIPHER, self::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT, self::MYSQL_ATTR_MULTI_STATEMENTS], true) || ($attribute === self::MYSQL_ATTR_INIT_COMMAND && preg_match('/^\s*set\s+names\s+[\w\'" ]+$/i', $value) === 1))) {
            // It changes how the database is reached, or how fast, and not what it answers.
            return true;
        } elseif ($attribute !== self::ATTR_ERRMODE || $value !== self::ERRMODE_EXCEPTION) {
            \TlaPhp\unsupported("This PDO attribute is not modelled");
        }
        return true;
    }
    public function getMode(): int { return $this->mode; }
    public function givesText(): bool { return $this->isText; }
    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            self::ATTR_DEFAULT_FETCH_MODE => $this->mode,
            self::ATTR_ERRMODE => self::ERRMODE_EXCEPTION,
            self::ATTR_EMULATE_PREPARES => (int) !$this->isNative,
            self::ATTR_SERVER_VERSION, self::ATTR_SERVER_INFO => $this->driver === 'pgsql' ? '16.15' : '8.4.13',
            self::ATTR_CLIENT_VERSION => $this->driver === 'pgsql' ? '17.6' : 'mysqlnd ' . PHP_VERSION,
            self::ATTR_CASE, self::ATTR_ORACLE_NULLS => 0,
            self::ATTR_AUTOCOMMIT => 1,
            self::ATTR_PERSISTENT => false,
            self::ATTR_STRINGIFY_FETCHES => $this->isText,
            self::ATTR_DRIVER_NAME => in_array($this->driver, ['mysql', 'pgsql'], true) ? $this->driver : \TlaPhp\unsupported('The driver name of another database than MySQL and PostgreSQL is not modelled'),
            default => \TlaPhp\unsupported('This PDO attribute is not modelled'),
        };
    }

    /** The model has one connection for each process. */
    private function open_(): void
    {
        if (self::$busy !== null && self::$busy !== $this) {
            \TlaPhp\unsupported('A second PDO connection while another one of the same process has an open transaction is not modelled: the database would keep the two apart');
        }
    }

    public function beginTransaction(): bool
    {
        if ($this->isOpen) {
            throw new PDOException('There is already an active transaction');
        }
        $this->open_();
        $level = $this->next ?? $this->level;
        $this->do_('begin', ...($level === null ? [] : [$level]));
        [$this->next, $this->hasSent] = [null, false];
        self::$busy = $this;
        $this->points = [];
        $this->forgetId_();
        return $this->isOpen = true;
    }
    public function commit(): bool
    {
        if (!$this->isOpen) {
            throw new PDOException('There is no active transaction');
        }
        // One that PostgreSQL refuses, as it may in serializable, is over too.
        $this->isOpen = $this->isEnded = false;
        self::$busy = null;
        $this->do_('commit');
        $this->forgetId_();
        return true;
    }
    public function rollBack(): bool
    {
        if (!$this->isOpen) {
            throw new PDOException('There is no active transaction');
        }
        $this->do_('rollback');
        $this->isOpen = $this->isEnded = false;
        self::$busy = null;
        $this->forgetId_();
        return true;
    }
    public function inTransaction(): bool { return $this->isOpen; }
    /** Whether MySQL ended the transaction, after a deadlock, and no answer has said so yet: that of an error does not. */
    private bool $isEnded = false;
    private function hear_(): void
    {
        if ($this->isEnded) {
            $this->isEnded = $this->isOpen = false;
            self::$busy = null;
        }
    }
    /** The process ends, and with it what its connection had begun. */
    public static function leave_(): void { self::$busy?->rollBack(); }
    /** In PostgreSQL it is the last number that this connection took from a sequence, and stays what it is. */
    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->driver === 'pgsql' && $this->lastId === 0) {
            $exception = new PDOException('SQLSTATE[55000]: Object not in prerequisite state: 7 ERROR:  lastval is not yet defined in this session');
            \TlaPhp\write_property($exception, 'code', '55000');
            $exception->errorInfo = ['55000', 7, 'ERROR:  lastval is not yet defined in this session'];
            throw $exception;
        }
        return (string) $this->lastId;
    }
    private function forgetId_(): void
    {
        if ($this->driver !== 'pgsql') {
            $this->lastId = 0;
        }
    }
    public function prepare(string $query, array $options = []): PDOStatement { return new PDOStatement($this, $query); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        $statement = new PDOStatement($this, $query);
        $statement->execute();
        if ($fetchMode !== null) {
            $statement->setFetchMode($fetchMode, ...$fetchModeArgs);
        }
        return $statement;
    }
    public function exec(string $statement): int
    {
        return $this->query($statement)->rowCount();
    }
    public function quote(string $string, int $type = PDO::PARAM_STR): string { return \TlaPhp\Php\Db::quote($string); }

    private static function isWrong_(string $message): PDOException
    {
        $exception = new PDOException("SQLSTATE[HY093]: Invalid parameter number{$message}");
        \TlaPhp\write_property($exception, 'code', 'HY093');
        $exception->errorInfo = ['HY093', 0];
        return $exception;
    }

    /** What pdo_parse_params() of PHP checks, or MySQL when it prepares the statement. */
    private function check_(string $sql, array $parameters): void
    {
        $found = \TlaPhp\placeholders($sql);
        if ($found === []) {
            return;
        }
        $isNamed = $found[0] !== '?';
        if (count(array_unique(array_map(fn ($one) => $one === '?', $found))) > 1) {
            throw self::isWrong_(': mixed named and positional parameters');
        }
        if ($parameters === []) {
            throw self::isWrong_($this->isNative ? '' : ': no parameters were bound');
        }
        $given = [];
        foreach (array_keys($parameters) as $name) {
            $given[] = is_int($name) ? $name : ':' . ltrim($name, ':');
        }
        $missing = array_diff($isNamed ? $found : array_keys($found), $given);
        if (count($found) !== count($given) && ($this->isNative || !$isNamed || count($found) < count($given) || $missing !== [])) {
            throw self::isWrong_($this->isNative ? '' : ': number of bound variables does not match number of tokens');
        }
        if ($missing !== []) {
            throw self::isWrong_(': parameter was not defined');
        }
    }

    private function translate_(string $sql): string
    {
        if (!in_array($this->driver, ['mysql', 'pgsql'], true)) {
            // SQLite and others quote names as "name".
            $sql = preg_replace('/(\'(?:[^\']|\'\')*\')|"([^"]+)"/', '$1`$2`', $sql);
            $sql = str_replace("'``", "'", $sql);
        }
        if ($this->driver === 'mysql' && preg_match('/\b(?:database|schema)\s*\(\s*\)/i', $sql) === 1) {
            // The one that this connection is to, but not inside of a text.
            $sql = preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|`[^`]*`|\b(?:database|schema)\s*\(\s*\)/is', fn (array $match) => in_array($match[0][0], ["'", '"', '`'], true) ? $match[0] : $this->quote($this->name), $sql);
        }
        return $sql;
    }
    public function columnsOf_(string $sql, array $parameters): array { return \TlaPhp\Php\Db::columnsOf('sql', $this->translate_($sql), $parameters, $this->name); }
    public function originsOf_(string $sql, array $parameters): array { return \TlaPhp\op('origins', $this->translate_($sql), $parameters) ?? \TlaPhp\unsupported('PDOStatement::getColumnMeta() is only modelled for the tables of MySQL'); }
    public function run(string $sql, array $parameters): mixed
    {
        // Several statements in one text, as DB::unprepared() sends them.
        if ($parameters === [] && str_contains(rtrim($sql, "; \n\r\t"), ';') && count($pieces = \TlaPhp\pieces_of($sql)) > 1) {
            foreach ($pieces as $piece) {
                $result = $this->run($piece, []);
            }
            return $result;
        }
        if ($this->configure_($sql) || $this->transact_($sql)) {
            return 0;
        }
        if (\TlaPhp\is_ddl($sql)) {
            // It ends the open transaction of MySQL, and there is none in setUp(), which is where tables are made.
            foreach ($this->do_('ddl', $sql) as $note) {
                \TlaPhp\note($note);
            }
            return 0;
        }
        $this->open_();
        $this->hasSent = true;
        if (\TlaPhp\is_catalog($sql)) {
            $this->next = $this->isOpen ? $this->next : null;
            $result = $this->do_('catalog', $sql, $parameters, $this->name);
            $this->hear_();
            return $result;
        }
        $this->check_($sql, $parameters);
        $sql = $this->translate_($sql);
        $result = $this->do_('sql', $sql, $parameters, $this->countsFound, $this->isLax, true, ...($this->ignoresKeys ? [true] : []));
        $this->hear_();
        if (!$this->isOpen && preg_match('/^\s*select\b(?!.*\bfrom\b)/is', $sql) !== 1) {
            // A statement alone is a transaction too, when it looks at a table.
            $this->next = null;
        }
        if (is_array($result) && isset($result['ids'])) {
            $this->lastId = $result['ids'][$this->driver === 'pgsql' ? count($result['ids']) - 1 : 0] ?? ($this->driver === 'pgsql' ? $this->lastId : 0);
            return $result['rows'] ?? $result['count'];
        }
        $this->forgetId_();
        return $result;
    }
    /** What this connection calls the database. */
    private string $name;
    /** The isolation that this connection asked for, when it did. */
    private ?string $level = null;
    /** The one that it asked for the next transaction alone, in MySQL. */
    private ?string $next = null;
    /** Whether a statement was sent in this transaction. */
    private bool $hasSent = false;

    private function isolate_(string $level, bool $isOfSession): void
    {
        if ($level === 'read uncommitted' && $this->driver === 'pgsql') {
            // PostgreSQL has no other one for it.
            $level = 'read committed';
        }
        if (!in_array($level, ['read committed', 'repeatable read', 'serializable'], true)) {
            \TlaPhp\unsupported("The isolation {$level} is not modelled");
        }
        if ($isOfSession) {
            [$this->level, $this->next] = [$level, null];
            $this->hear_();
        } elseif ($this->driver === 'pgsql') {
            // It is for the transaction that is open.
            $this->isOpen ? $this->do_('isolate', $level, $this->hasSent, $this->points !== []) : \TlaPhp\note('SET TRANSACTION ISOLATION LEVEL was sent without a transaction: PostgreSQL only warns, and nothing changes');
        } else {
            $this->hear_();
            if ($this->isOpen) {
                throw self::fail_('25001', 1568, 'Active sql transaction', "Transaction characteristics can't be changed while a transaction is in progress");
            }
            $this->next = $level;
        }
    }
    /** Whether the SQL mode of this connection takes values that do not fit, and changes them. */
    private bool $isLax = false;
    private bool $ignoresKeys = false;

    /** What a framework sends when it connects. False for another statement. */
    private function configure_(string $sql): bool
    {
        if (preg_match('/^\s*use\s+[`"]?[\w-]+[`"]?\s*;?\s*$/i', $sql) === 1) {
            return true;
        }
        if (preg_match('/^\s*(savepoint|release\s+savepoint|rollback\s+(?:work\s+)?to(?:\s+savepoint)?)\s+[`"]?(\w+)[`"]?\s*;?\s*$/i', $sql, $match) === 1) {
            $this->savePoint_(strtolower($match[1][0]) === 's' ? 'savepoint' : (strtolower($match[1][1]) === 'e' ? 'release' : 'rollback_to'), $match[2]);
            return true;
        }
        if (preg_match('/^\s*set\s+(.+?)\s*;?\s*$/is', $sql, $match) !== 1) {
            return false;
        }
        if (preg_match('/^(session\s+(?:characteristics\s+as\s+)?|local\s+)?transaction\s+isolation\s+level\s+([\w ]+)$/i', $match[1], $level) === 1) {
            $this->isolate_(strtolower(preg_replace('/\s+/', ' ', $level[2])), $level[1] !== '' && ($this->driver !== 'pgsql' || strtolower($level[1][0]) === 's'));
            return true;
        }
        preg_match_all('/(?:\'[^\']*\'|"[^"]*"|[^,\'"])+/', $match[1], $parts);
        foreach ($parts[0] as $part) {
            $part = trim(preg_replace('/^\s*(?:@@)?(?:session|local)[\s.]+/i', '', $part));
            if (preg_match('/^(names|client_encoding|character\s+set|synchronous_commit|application_name|bytea_output|datestyle|intervalstyle|group_concat_max_len|wait_timeout|interactive_timeout|net_read_timeout|net_write_timeout|(?:statement|lock|innodb_lock_wait|idle_in_transaction_session)_timeout)\b/i', $part) === 1
                || preg_match('/^(?:time_zone\s*=|time\s+zone|timezone\s*(?:=|to))\s*[\'"]?(?:\+0?0:00|utc|system|default|local)[\'"]?$/i', $part) === 1
                || preg_match('/^search_path\s*(?:=|to)\s*[\'"]*(?:\$user[\'"]*\s*,\s*[\'"]*)?public[\'"]*$/i', $part) === 1) {
                continue;
            }
            if ($this->driver !== 'pgsql' && preg_match('/^(foreign_key_checks|unique_checks)\s*=\s*[\'"]?(0|1|on|off)[\'"]?$/i', $part, $check) === 1) {
                // MySQL still refuses a second row with the same key when unique_checks is off.
                $this->ignoresKeys = strtolower($check[1][0]) === 'f' ? in_array(strtolower($check[2]), ['0', 'off'], true) : $this->ignoresKeys;
                continue;
            }
            if (preg_match('/^sql_mode\s*=\s*[\'"]([\w, ]*)[\'"]$/i', $part, $mode) === 1) {
                $this->isLax = stripos($mode[1], 'strict_') === false && stripos($mode[1], 'traditional') === false;
                continue;
            }
            return false;
        }
        return true;
    }

    /** A transaction that is begun or ended as text is the one of beginTransaction(): the driver asks the server whether there is one. False for another statement. */
    private function transact_(string $sql): bool
    {
        if (preg_match('/^\s*(begin|start\s+transaction|commit|rollback)(?:\s+(?:work|transaction))?\s*;?\s*$/i', $sql, $match) !== 1) {
            return false;
        }
        $word = strtolower($match[1]);
        if ($word === 'commit' || $word === 'rollback') {
            // Without a transaction there is nothing to do, and that is no error.
            $this->next = null;
            $this->isOpen ? ($word === 'commit' ? $this->commit() : $this->rollBack()) : null;
        } elseif (!$this->isOpen || $this->driver !== 'pgsql') {
            // MySQL commits the one that is open, and PostgreSQL only warns and goes on with it.
            $this->isOpen ? $this->commit() : null;
            $this->beginTransaction();
        }
        return true;
    }

    /** The savepoints that are open, the last one first. */
    private array $points = [];

    private function savePoint_(string $operation, string $name): void
    {
        if ($operation === 'savepoint') {
            if (!$this->isOpen) {
                // For MySQL it is over with its own statement.
                $this->driver === 'pgsql' ? throw self::fail_('25P01', 7, 'No active sql transaction', 'ERROR:  SAVEPOINT can only be used in transaction blocks') : null;
                return;
            }
            $this->do_('savepoint', $name);
            $this->hear_();
            $this->isOpen ? array_unshift($this->points, $name) : null;
            return;
        }
        $at = array_search($name, $this->points, true);
        if ($this->isOpen && $at === false) {
            // The server says so.
            $this->do_($operation, $name);
        }
        if (!$this->isOpen) {
            throw $this->driver === 'pgsql' ? self::fail_('3B001', 7, 'Invalid savepoint specification', "ERROR:  savepoint \"{$name}\" does not exist") : self::fail_('42000', 1305, 'Syntax error or access violation', "SAVEPOINT {$name} does not exist");
        }
        for (; $at > 0; $at--) {
            array_shift($this->points);
            $this->do_('release');
        }
        $this->do_($operation, $name);
        if ($operation === 'release') {
            array_shift($this->points);
        } else {
            // It stays, and one can go back to it again.
            $this->do_('savepoint', $name);
        }
    }

    /** An error of the server, or of PDO itself when it has no number. */
    public static function fail_(string $state, ?int $number, string $kind, string $text): PDOException
    {
        $exception = new PDOException("SQLSTATE[{$state}]: {$kind}: " . ($number === null ? '' : "{$number} ") . $text, 0);
        \TlaPhp\write_property($exception, 'code', $state);
        $exception->errorInfo = $number === null ? [$state, 0] : [$state, $number, $text];
        return $exception;
    }

    private function do_(string $operation, mixed ...$arguments): mixed
    {
        try {
            return \TlaPhp\op($operation, ...$arguments);
        } catch (\TlaPhp\Php\DatabaseError $error) {
            if ($error->errno === 1213 && $this->isOpen) {
                [$this->isEnded, $this->points] = [true, []];
            }
            $exception = new PDOException($error->getMessage(), 0);
            \TlaPhp\write_property($exception, 'code', $error->sqlState);
            $exception->errorInfo = [$error->sqlState, $error->errno, $error->text];
            throw $exception;
        }
    }
}

class PDOStatement implements IteratorAggregate
{
    private PDO $pdo;
    public string $queryString;
    private array $bound = [];
    private array $types = [];
    private array $rows = [];
    private int $count = 0;
    private int $mode;
    /** What setFetchMode() was given with the mode: a column, a class and what its constructor takes, or an object. */
    private array $arguments = [];
    /** The variables of bindColumn(). */
    private array $columns = [];
    private bool $isDone = false;
    private array $sent = [];

    public function __construct(PDO $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->queryString = $sql;
        $this->mode = $pdo->getMode();
    }
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[is_int($param) ? $param - 1 : $param] = $value;
        $this->types[is_int($param) ? $param - 1 : $param] = $type;
        return true;
    }
    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[is_int($param) ? $param - 1 : $param] = &$var;
        $this->types[is_int($param) ? $param - 1 : $param] = $type;
        return true;
    }
    public function execute(?array $params = null): bool
    {
        $sent = [];
        foreach ($params ?? $this->bound as $name => $value) {
            // What PDO is not told the type of is a text: true is '1' and false is ''.
            $type = $params === null ? $this->types[$name] ?? PDO::PARAM_STR : PDO::PARAM_STR;
            $sent[$name] = match (true) {
                $value === null || $type === PDO::PARAM_NULL => null,
                $type === PDO::PARAM_INT => (int) $value,
                $type === PDO::PARAM_BOOL => (int) (bool) $value,
                // A prepared LIMIT takes a text with a number.
                is_int($value) && $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === 0 => $value,
                default => (string) $value,
            };
        }
        $this->sent = $sent;
        $result = $this->pdo->run($this->queryString, $sent);
        $this->rows = is_array($result) ? ($this->pdo->givesText() ? array_map(fn ($row) => array_map(fn ($value) => $value === null ? null : (string) $value, $row), $result) : $result) : [];
        $this->isDone = true;
        $this->count = is_array($result) ? count($result) : (int) $result;
        return true;
    }
    public function rowCount(): int { return $this->count; }
    public function columnCount(): int { return $this->isDone ? count($this->pdo->columnsOf_($this->queryString, $this->sent)) : 0; }
    private ?array $origins = null;
    public function getColumnMeta(int $column): array|false
    {
        if ($column < 0) {
            throw new ValueError('PDOStatement::getColumnMeta(): Argument #1 ($column) must be greater than or equal to 0');
        }
        if (!$this->isDone) {
            return false;
        }
        $this->origins ??= $this->pdo->originsOf_($this->queryString, $this->sent);
        $found = $this->origins[$column] ?? false;
        return is_string($found) ? \TlaPhp\unsupported("What PDOStatement::getColumnMeta() says of an expression is not modelled, except for COUNT(): {$found}") : $found;
    }
    public function errorCode(): ?string { return $this->isDone ? '00000' : null; }
    public function errorInfo(): array { return [$this->isDone ? '00000' : '', null, null]; }
    public function closeCursor(): bool { $this->rows = []; return true; }
    public function bindColumn(string|int $column, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->columns[$column] = [&$var, $type];
        return true;
    }
    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        $given = count($args) + 1;
        $kind = $mode & 0xFFFF;
        $wanted = $kind === PDO::FETCH_COLUMN || $kind === PDO::FETCH_INTO || $kind === PDO::FETCH_CLASS ? 2 : 1;
        if ($kind === PDO::FETCH_CLASS ? $given < 2 : $given !== $wanted) {
            throw new ArgumentCountError('PDOStatement::setFetchMode() expects ' . ($kind === PDO::FETCH_CLASS ? 'at least' : 'exactly') . " {$wanted} arguments for the fetch mode provided, {$given} given");
        }
        if ($kind === PDO::FETCH_INTO && !is_object($args[0])) {
            throw new TypeError('PDOStatement::setFetchMode(): Argument #2 must be of type object, ' . get_debug_type($args[0]) . ' given');
        }
        $this->mode = $mode;
        $this->arguments = $args;
        return true;
    }
    /** One row as a mode gives it: `$first` is 1 when its first column is the key of the group. */
    private function shape(array $row, int $mode, array $arguments, int $first = 0): mixed
    {
        if ($first === 1) {
            array_shift($row);
        }
        switch ($mode & 0xFFFF) {
            case PDO::FETCH_ASSOC:
                return \TlaPhp\Php\StatementRows::byName($row);
            case PDO::FETCH_NAMED:
                $named = [];
                foreach ($row as $name => $value) {
                    $named[explode("\0", (string) $name)[0]][] = $value;
                }
                return array_map(static fn (array $values) => count($values) === 1 ? $values[0] : $values, $named);
            case PDO::FETCH_NUM:
                return array_values($row);
            case 0:
            case PDO::FETCH_BOTH:
                $both = [];
                foreach (array_keys($row) as $index => $name) {
                    $both[explode("\0", (string) $name)[0]] = $row[$name];
                    $both[$index + $first] = $row[$name];
                }
                return $both;
            case PDO::FETCH_OBJ:
                return (object) \TlaPhp\Php\StatementRows::byName($row);
            case PDO::FETCH_COLUMN:
                return $this->pick_($row, $arguments[0] ?? 0);
            case PDO::FETCH_FUNC:
                return $arguments[0](...array_values($row));
            case PDO::FETCH_KEY_PAIR:
                if (count($row) !== 2) {
                    throw PDO::fail_('HY000', null, 'General error', 'PDO::FETCH_KEY_PAIR fetch mode requires the result set to contain exactly 2 columns.');
                }
                [$key, $value] = array_values($row);
                return [(string) $key => $value];
            case PDO::FETCH_BOUND:
                return true;
            case PDO::FETCH_INTO:
                foreach (\TlaPhp\Php\StatementRows::byName($row) as $name => $value) {
                    $arguments[0]->$name = $value;
                }
                return $arguments[0];
            case PDO::FETCH_CLASS:
                if (($mode & (PDO::FETCH_CLASSTYPE | PDO::FETCH_SERIALIZE)) === 0) {
                    return \TlaPhp\Php\StatementRows::make($row, $arguments[0] ?? 'stdClass', $arguments[1] ?? [], ($mode & PDO::FETCH_PROPS_LATE) !== 0);
                }
        }
        \TlaPhp\unsupported('This PDO fetch mode is not modelled');
    }
    private function pick_(array $row, int $column): mixed
    {
        return $column >= 0 && $column < count($row) ? array_values($row)[$column] : throw new ValueError($column < 0 ? 'Column index must be greater than or equal to 0' : 'Invalid column index');
    }
    /** @return array<string, mixed>|null the next row, which the bound columns have too */
    private function take_(): ?array
    {
        if ($this->rows === []) {
            return null;
        }
        $row = array_shift($this->rows);
        foreach ($this->columns as $column => [, $type]) {
            if (is_string($column) && !array_key_exists($column, $row)) {
                throw PDO::fail_('HY000', null, 'General error', "Did not find column name '{$column}' in the defined columns; it will not be bound");
            }
            $value = is_int($column) ? $this->pick_($row, $column - 1) : $row[$column];
            $this->columns[$column][0] = $value === null ? null : match ($type) {
                PDO::PARAM_INT => (int) $value,
                PDO::PARAM_BOOL => (bool) $value,
                default => (string) $value,
            };
        }
        return $row;
    }
    /** @return array{0?: mixed} the next row in the mode of the statement, or nothing: for a loop */
    public function next_(): array
    {
        $row = $this->take_();
        return $row === null ? [] : [$this->shape($row, $this->mode, $this->arguments)];
    }
    public function fetch(int $mode = 0, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($cursorOrientation !== PDO::FETCH_ORI_NEXT) {
            \TlaPhp\unsupported('A PDO cursor that goes back is not modelled');
        }
        $kind = $mode & 0xFFFF;
        if ($kind === PDO::FETCH_FUNC) {
            throw new ValueError('Can only use PDO::FETCH_FUNC in PDOStatement::fetchAll()');
        }
        if (($kind === PDO::FETCH_CLASS || $kind === PDO::FETCH_INTO) && $this->arguments === []) {
            throw PDO::fail_('HY000', null, 'General error', $kind === PDO::FETCH_CLASS ? 'No fetch class specified' : 'No fetch-into object specified.');
        }
        $row = $this->take_();
        $mode = $mode === 0 ? $this->mode : $mode;
        return $row === null ? false : $this->shape($row, $mode, $this->arguments);
    }
    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->take_();
        return $row === null ? false : $this->pick_($row, $column);
    }
    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        if ($class !== null && !class_exists($class)) {
            throw new TypeError("PDOStatement::fetchObject(): Argument #1 (\$class) must be a valid class name, {$class} given");
        }
        $row = $this->take_();
        return $row === null ? false : \TlaPhp\Php\StatementRows::make($row, $class ?? 'stdClass', $constructorArgs);
    }
    public function fetchAll(int $mode = 0, mixed ...$args): array
    {
        $kind = $mode & 0xFFFF;
        $given = count($args) + 1;
        if ($kind === PDO::FETCH_LAZY) {
            throw new ValueError('PDOStatement::fetchAll(): Argument #1 ($mode) cannot be PDO::FETCH_LAZY in PDOStatement::fetchAll()');
        }
        if ($kind === PDO::FETCH_FUNC && $given !== 2) {
            throw new ArgumentCountError("PDOStatement::fetchAll() expects exactly 2 argument for PDO::FETCH_FUNC, {$given} given");
        }
        if (!in_array($kind, [PDO::FETCH_FUNC, PDO::FETCH_CLASS, PDO::FETCH_COLUMN], true) && $given > 1) {
            throw new ArgumentCountError("PDOStatement::fetchAll() expects exactly 1 argument for the fetch mode provided, {$given} given");
        }
        // The arguments of setFetchMode() go with its mode only.
        $arguments = $mode === 0 || $kind === PDO::FETCH_INTO ? $this->arguments : $args;
        if ($kind === PDO::FETCH_INTO && $arguments === []) {
            throw PDO::fail_('HY000', null, 'General error', 'No fetch-into object specified.');
        }
        $group = $mode & PDO::FETCH_UNIQUE;
        if ($kind === 0) {
            $mode |= ($mode === 0 ? $this->mode : $this->mode & 0xFFFF);
        }
        $rows = [];
        while (($row = $this->take_()) !== null) {
            if ($group === 0) {
                $value = $this->shape($row, $mode, $arguments);
                if (($mode & 0xFFFF) === PDO::FETCH_KEY_PAIR) {
                    $rows[array_key_first($value)] = reset($value);
                } else {
                    $rows[] = $value;
                }
                continue;
            }
            if (($mode & 0xFFFF) === PDO::FETCH_COLUMN) {
                // With a column that is named, a group has that one as its key and the first one as its values.
                $column = $arguments[0] ?? null;
                $key = $group === PDO::FETCH_GROUP && $column !== null ? $this->pick_($row, $column) : reset($row);
                $value = $group === PDO::FETCH_GROUP && $column !== null ? reset($row) : $this->pick_($row, $column ?? 1);
            } else {
                $key = reset($row);
                $value = $this->shape($row, $mode, $arguments, 1);
            }
            $key = (string) $key;
            if ($group === PDO::FETCH_UNIQUE) {
                $rows[$key] = $value;
            } else {
                $rows[$key][] = $value;
            }
        }
        return $rows;
    }
    public function getIterator(): Iterator { return new \TlaPhp\Php\StatementRows($this); }
}
}

namespace Random {
interface Engine { public function generate(): string; }
interface CryptoSafeEngine extends Engine {}
class RandomError extends \Error {}
class BrokenRandomEngineError extends RandomError {}
/** Draws as random_int() does, whatever its engine. */
final class Randomizer
{
    public readonly Engine $engine;
    public function __construct(?Engine $engine = null)
    {
        if ($engine !== null && !$engine instanceof CryptoSafeEngine) {
            \TlaPhp\unsupported('A Randomizer with an engine that gives the same numbers for a seed is not modelled');
        }
        $this->engine = $engine ?? new Engine\Secure();
    }
    public function nextInt(): int { return \TlaPhp\draw(0, PHP_INT_MAX); }
    public function getInt(int $min, int $max): int { return random_int($min, $max); }
    public function nextFloat(): float { return \TlaPhp\draw(0, 2 ** 53 - 1) / 2 ** 53; }
    public function getFloat(float $min, float $max): float { return $min + ($max - $min) * $this->nextFloat(); }
    public function getBytes(int $length): string { return random_bytes($length); }
    public function getBytesFromString(string $string, int $length): string
    {
        for ($text = ''; $length > 0; $length--) {
            $text .= $string[\TlaPhp\draw(0, strlen($string) - 1)];
        }
        return $text;
    }
    public function shuffleArray(array $array): array
    {
        $array = array_values($array);
        for ($last = count($array) - 1; $last > 0; $last--) {
            $at = \TlaPhp\draw(0, $last);
            [$array[$last], $array[$at]] = [$array[$at], $array[$last]];
        }
        return $array;
    }
    public function shuffleBytes(string $bytes): string { return implode('', $this->shuffleArray(str_split($bytes))); }
    public function pickArrayKeys(array $array, int $num): array
    {
        if ($num < 1 || $num > count($array)) {
            throw new \ValueError('Random\Randomizer::pickArrayKeys(): Argument #2 ($num) must be between 1 and the number of elements in argument #1 ($array)');
        }
        $chosen = array_flip(array_slice($this->shuffleArray(array_keys($array)), 0, $num));
        return array_values(array_filter(array_keys($array), fn ($key) => isset($chosen[$key])));
    }
}
class RandomException extends \Exception {}
enum IntervalBoundary { case ClosedOpen; case ClosedClosed; case OpenClosed; case OpenOpen; }
}

namespace Filter {
/** @since 8.5 */
class FilterException extends \Exception {}
/** @since 8.5 */
class FilterFailedException extends FilterException {}
}
namespace Random\Engine {
final class Secure implements \Random\CryptoSafeEngine { public function generate(): string { return random_bytes(8); } }
}

namespace TlaPhp\Php {

/** A loop over a statement of PDO, which takes one row at a time: those after a `break` are still there. */
final class StatementRows implements \Iterator
{
    /** @var array{0?: mixed} */
    private array $row;
    private int $index = 0;

    public function __construct(private readonly \PDOStatement $statement)
    {
        $this->row = $statement->next_();
    }
    /**
     * A row by its names, where the last one of two has the value.
     *
     * @param array<string, mixed> $row one with a number after the name of the second one, see Database::$keepsSame
     */
    public static function byName(array $row): array
    {
        if (!str_contains(implode(',', array_keys($row)), "\0")) {
            return $row;
        }
        $named = [];
        foreach ($row as $name => $value) {
            $named[explode("\0", (string) $name)[0]] = $value;
        }
        return $named;
    }
    /** An object with a row in it. What the class says of who may write a property does not hold for PDO and mysqli, and the constructor comes last. */
    public static function make(array $row, string $class, array $arguments = [], bool $isLate = false): object
    {
        $row = self::byName($row);
        if ($class === 'stdClass') {
            return (object) $row;
        }
        $reflection = new \ReflectionClass($class);
        if ($arguments !== [] && $reflection->getConstructor() === null) {
            throw new \Error('User-supplied statement does not accept constructor arguments');
        }
        $object = $reflection->newInstanceWithoutConstructor();
        // PHP itself writes and calls, so no file with strict types does: '2.50' goes into a float.
        $start = static fn () => $reflection->getConstructor() === null ? null : \TlaPhp\call($object, '__construct', $arguments);
        $isLate ? $start() : null;
        foreach ($row as $name => $value) {
            \TlaPhp\reflect('set', $object, $name, $value, $class);
        }
        $isLate ? null : $start();
        return $object;
    }
    public function rewind(): void {}
    public function valid(): bool { return $this->row !== []; }
    public function current(): mixed { return $this->row[0]; }
    public function key(): int { return $this->index; }
    public function next(): void
    {
        $this->row = $this->statement->next_();
        $this->index++;
    }
}

/** What ArrayObject and ArrayIterator share. */
trait ArrayStorage
{
    /** An array, the object whose properties it goes over, or null for its own ones. */
    private array|object|null $items = [];
    /** Those of the program, and two of PHP: 1 << 24 when it goes over its own properties, 1 << 25 over what another one of these goes over. */
    private int $flags = 0;
    /** How many sorts are running. */
    private int $sorting = 0;

    private function setFlags_(int $flags): void
    {
        $this->flags = $flags;
        \TlaPhp\as_properties($this, ($flags & self::ARRAY_AS_PROPS) !== 0);
    }
    private function needIdle_(): void
    {
        if ($this->sorting > 0) {
            throw new \Error('Modification of ArrayObject during sorting is prohibited');
        }
    }
    private static function check_(mixed $array, string $class, string $method): void
    {
        if (!is_array($array) && !is_object($array)) {
            throw new \TypeError("{$class}::{$method}(): Argument #1 (\$array) must be of type array, " . get_debug_type($array) . ' given');
        }
    }
    /** @param bool $isAlone whether nothing is said of the flags, which are those of the other one then */
    private function fill_(array|object $array, string $class, string $method = '__construct', int $flags = 0, bool $isAlone = true): void
    {
        $this->needIdle_();
        $flags &= 0xFFFF;
        if (is_object($array)) {
            if (PHP_VERSION_ID >= 80500) {
                \TlaPhp\deprecated("{$class}::{$method}(): Using an object as a backing array for {$class} is deprecated, as it allows violating class constraints and invariants");
            }
            if ($array instanceof \ArrayObject || $array instanceof \ArrayIterator) {
                $flags = $isAlone ? $array->rawFlags_() & 0xFFFF : $flags;
                $flags |= $array === $this ? 1 << 24 : 1 << 25;
                $array = $array === $this ? null : $array;
            } elseif ($array instanceof \SplFixedArray || $array instanceof \DateTimeInterface || $array instanceof \DateTimeZone || $array instanceof \DateInterval || $array instanceof \DatePeriod || $array instanceof \WeakMap || $array instanceof \SensitiveParameterValue || $array instanceof \BcMath\Number) {
                throw new \InvalidArgumentException('Overloaded object of type ' . $array::class . ' is not compatible with ' . static::class);
            } elseif ($array instanceof \UnitEnum) {
                throw new \InvalidArgumentException('Enums are not compatible with ' . static::class);
            }
        }
        $this->items = $array;
        // exchangeArray() leaves the flags as they are, but for what another one brings.
        $this->setFlags_(($this->flags & 0xFFFF) | $flags);
    }
    public function rawFlags_(): int { return $this->flags; }
    /** What (array), json_encode() and var_export() take. */
    public function cast_(): array { return ($this->flags & self::STD_PROP_LIST) !== 0 ? \TlaPhp\table('read', $this) : $this->all_(); }
    /** The array, or the properties by the names that (array) gives. */
    public function all_(): array { return is_array($this->items) ? $this->items : (($this->flags & 1 << 25) !== 0 ? $this->items->all_() : \TlaPhp\table('read', $this->items ?? $this)); }
    public function isOverObject_(): bool { return !is_array($this->items) && (($this->flags & 1 << 25) === 0 || $this->items->isOverObject_()); }
    /** @return list<int|string> the keys that a loop gives */
    private function keys_(): array
    {
        $keys = array_keys($this->all_());
        return $this->isOverObject_() ? array_values(array_filter($keys, static fn (int|string $key) => $key === '' || "{$key}"[0] !== "\0")) : $keys;
    }
    public function replace_(array $items): void
    {
        if (is_array($this->items)) {
            $this->items = $items;
        } elseif (($this->flags & 1 << 25) !== 0) {
            $this->items->replace_($items);
        } else {
            \TlaPhp\table('reorder', $this->items ?? $this, $items);
        }
    }
    /** What an offset is as a key of an array. */
    private function key_(mixed $key, string $why = 'access'): int|string
    {
        if (is_int($key) || is_string($key)) {
            return $key;
        }
        if ($key === null) {
            if (PHP_VERSION_ID >= 80500 && $why !== 'isset') {
                \TlaPhp\deprecated('Using null as an array offset is deprecated, use an empty string instead');
            }
            return '';
        }
        if (is_array($key) || is_object($key)) {
            $type = get_debug_type($key);
            throw new \TypeError(match ($why) {
                'isset' => "Cannot access offset of type {$type} in isset or empty",
                'unset' => "Cannot unset offset of type {$type} on " . static::class,
                default => "Cannot access offset of type {$type} on " . static::class,
            });
        }
        return array_key_first([$key => null]);
    }
    public function read_(int|string $key): mixed
    {
        return is_array($this->items) ? $this->items[$key] : $this->all_()[$key];
    }
    public function write_(int|string|null $key, mixed $value): void
    {
        if (!is_array($this->items)) {
            ($this->flags & 1 << 25) !== 0 ? $this->items->write_($key, $value) : \TlaPhp\table('write', $this->items ?? $this, $key, $value);
        } elseif ($key === null) {
            $this->items[] = $value;
        } else {
            $this->items[$key] = $value;
        }
    }
    public function remove_(int|string $key): void
    {
        if (is_array($this->items)) {
            unset($this->items[$key]);
        } else {
            ($this->flags & 1 << 25) !== 0 ? $this->items->remove_($key) : \TlaPhp\table('remove', $this->items ?? $this, $key);
        }
    }
    public function offsetExists(mixed $key): bool { return array_key_exists($this->key_($key, 'isset'), $this->all_()); }
    public function offsetGet(mixed $key): mixed { return $this->read_($this->key_($key)); }
    public function offsetSet(mixed $key, mixed $value): void
    {
        $this->needIdle_();
        $this->write_($key === null ? null : $this->key_($key), $value);
    }
    public function offsetUnset(mixed $key): void
    {
        $this->needIdle_();
        $this->remove_($this->key_($key, 'unset'));
    }
    public function append(mixed $value): void
    {
        if ($this->isOverObject_()) {
            throw new \Error('Cannot append properties to objects, use ' . static::class . '::offsetSet() instead');
        }
        $this->offsetSet(null, $value);
    }
    public function getArrayCopy(): array { return $this->all_(); }
    public function count(): int { return is_array($this->items) ? count($this->items) : count($this->keys_()); }
    /** What PHP 8.6 says of the methods that only ArrayObject should have. */
    private function age_(string $method): void
    {
        PHP_VERSION_ID >= 80600 && self::class === 'ArrayIterator' && \TlaPhp\deprecated("Method ArrayIterator::{$method}() is deprecated since 8.6");
    }
    public function getFlags(): int { $this->age_('getFlags'); return $this->flags & 0xFFFF; }
    public function setFlags(int $flags): void { $this->age_('setFlags'); $this->setFlags_(($this->flags & ~0xFFFF) | ($flags & 0xFFFF)); }
    private function sort_(string $function, mixed ...$more): true
    {
        if (!function_exists($function)) {
            throw new \Error("Cannot call method {$function} when function {$function} is disabled");
        }
        $items = $this->all_();
        $this->sorting++;
        try {
            $function($items, ...$more);
        } finally {
            $this->sorting--;
            $this->replace_($items);
        }
        return true;
    }
    public function asort(int $flags = SORT_REGULAR): true { $this->age_('asort'); return $this->sort_('asort', $flags); }
    public function ksort(int $flags = SORT_REGULAR): true { $this->age_('ksort'); return $this->sort_('ksort', $flags); }
    public function uasort($callback): true { $this->age_('uasort'); return $this->sort_('uasort', $callback); }
    public function uksort($callback): true { $this->age_('uksort'); return $this->sort_('uksort', $callback); }
    public function natsort(): true { $this->age_('natsort'); return $this->sort_('natsort'); }
    public function natcasesort(): true { $this->age_('natcasesort'); return $this->sort_('natcasesort'); }
    public function serialize(): string
    {
        $this->age_('serialize');
        $flags = $this->flags & 0x100FFFF;
        $texts = \TlaPhp\serialized($this->items === null ? [$flags, \TlaPhp\table('read', $this)] : [$flags, $this->items, \TlaPhp\table('read', $this)]);
        return "x:{$texts[0]}" . ($this->items === null ? '' : "{$texts[1]};") . 'm:' . $texts[count($texts) - 1];
    }
    public function unserialize(string $data): void
    {
        $this->age_('unserialize');
        if ($data === '') {
            return;
        }
        $this->needIdle_();
        \TlaPhp\parts('open', $data);
        try {
            if ($isRead = \TlaPhp\parts('skip', 'x:') && is_int(($flags = \TlaPhp\parts('next'))[0] ?? null)) {
                if (($flags[0] & 0x1000000) !== 0) {
                    [$this->items, $this->flags] = [null, ($this->flags & ~0x100FFFF) | ($flags[0] & 0x100FFFF)];
                } elseif ($isRead = in_array(\TlaPhp\parts('peek'), ['a', 'O', 'C', 'r'], true) && ($items = \TlaPhp\parts('next')) !== null && (is_array($items[0]) || is_object($items[0]))) {
                    $this->flags = ($this->flags & ~0x100FFFF) | ($flags[0] & 0x100FFFF);
                    $this->fill_($items[0], $this instanceof \ArrayObject ? 'ArrayObject' : 'ArrayIterator', 'unserialize');
                    $isRead = \TlaPhp\parts('skip', ';');
                }
            }
            if (!$isRead || !\TlaPhp\parts('skip', 'm:') || !is_array(($members = \TlaPhp\parts('next'))[0] ?? null)) {
                throw new \UnexpectedValueException('Error at offset ' . \TlaPhp\parts('at') . ' of ' . strlen($data) . ' bytes');
            }
            $this->restore_($members[0]);
        } finally {
            \TlaPhp\parts('close');
        }
    }
    /** The properties that a class of the program added to it. */
    private function ownProperties_(string $class): array { return \TlaPhp\table('read', $this); }
    private function restore_(array $properties): void { restore_properties($this, $properties); }
    private function isGiven_(array $data): bool { return is_int($data[0] ?? null) && array_key_exists(1, $data) && is_array($data[2] ?? null) && (!isset($data[3]) || is_string($data[3])); }
    private function unserialize_(array $data, string $class): void
    {
        if (!$this->isGiven_($data)) {
            throw new \UnexpectedValueException('Incomplete or ill-typed serialization data');
        }
        $this->setFlags_($data[0] & 0x100FFFF);
        if (($data[0] & 1 << 24) !== 0) {
            $this->items = null;
        } else {
            is_array($data[1]) || is_object($data[1]) || throw new \InvalidArgumentException('Passed variable is not an array or object');
            $this->fill_($data[1], $class, '__unserialize');
        }
        $this->restore_($data[2]);
    }
}

/** The properties that classes of the program added to one of PHP. */
function own_properties(object $object, string $class): array
{
    return array_filter(get_mangled_object_vars($object), static fn (int|string $name) => !str_starts_with((string) $name, "\0{$class}\0"), ARRAY_FILTER_USE_KEY);
}

/** Puts back what get_mangled_object_vars() gave. */
function restore_properties(object $object, array $properties): void
{
    foreach ($properties as $name => $value) {
        $at = strrpos((string) $name, "\0");
        $owner = $at === false ? $object::class : trim(substr($name, 0, $at), "\0");
        [$name, $owner] = [$at === false ? $name : substr($name, $at + 1), $owner === '*' ? $object::class : $owner];
        \Closure::bind(function () use ($name, $value): void { $this->{$name} = $value; }, $object, $owner)();
    }
}


final class Model
{
    /** Tries every value: each run goes on with one of them. */
    public static function choose(array $values): mixed
    {
        if ($values === []) {
            \TlaPhp\unsupported('Model::choose() needs at least one value');
        }
        $values = array_values($values);
        return $values[\TlaPhp\op('choose', array_keys($values), array_map(fn ($value) => 'chooses ' . ($value instanceof \UnitEnum ? $value::class . '::' . $value->name : (is_object($value) ? ($value instanceof \BcMath\Number ? "{$value->value}" : 'a ' . $value::class) : json_encode($value))), $values))];
    }

    /** Tries both going on and throwing. */
    public static function mayThrow(\Throwable $exception): void
    {
        if (\TlaPhp\op('choose', [0, 1], ['goes well', 'throws ' . $exception::class]) === 1) {
            throw $exception;
        }
    }

    /** Asks another system: with failures, it may fail before the work or after it. */
    public static function call(string $what, \Closure $work, \Throwable $exception): mixed { return self::ask_($what, $work, fn () => $exception); }

    /**
     * Another system does something. The exception is made for whether it did its work, and nobody heard of it. What is
     * no step of its own, as a job for a queue, is one only when it may fail.
     */
    public static function ask_(string $what, \Closure $work, \Closure $fail, bool $isStep = true): mixed
    {
        $fate = $isStep || \TlaPhp\has_failures() ? \TlaPhp\op('call', $what) : 0;
        if ($fate === 1) {
            throw $fail(false);
        }
        $result = $work();
        return $fate === 2 ? throw $fail(true) : $result;
    }

    /** A point where the other processes may run: a call to another system, for example. */
    public static function step(string $what): void { \TlaPhp\op('step', $what); }

    /** Lets time pass for everyone. */
    public static function passTime(int $seconds): void { \TlaPhp\op('sleep', $seconds); }

    /** Adds to a list the world outside keeps: the charges a payment provider made, the mails sent. */
    public static function record(string $list, mixed $value = null): void { \TlaPhp\op('record', $list, $value); }

    /** What was recorded in a list, by every process. */
    public static function recorded(string $list): array { return \TlaPhp\op('recorded', $list); }

    /** Makes the tables that SQL says, of a text or of a file. */
    public static function schema(string $sql): void
    {
        if (!str_contains($sql, '(') && !str_contains($sql, "\n")) {
            $file = \TlaPhp\project_file($sql);
            $sql = $file ?? \TlaPhp\invalid("Model::schema() found no file {$sql} in the project");
        }
        $pdo = new \PDO();
        $statements = \TlaPhp\statements_of($sql);
        // What this text says goes before what a migration of the application made, as long as nothing is in it.
        $again = [];
        foreach ($statements as $statement) {
            if (preg_match('~^(?:/\*.*?\*/\s*)*create\s+table\s+(?!if\b)(?:[`"]?\w+[`"]?\.)?[`"]?(\w+)~is', $statement, $match) === 1 && in_array($match[1], \TlaPhp\op('tables'), true) && \TlaPhp\op('rows', $match[1]) === []) {
                $again[] = $match[1];
            }
        }
        if ($again !== []) {
            $pdo->exec('DROP TABLE ' . implode(', ', $again));
        }
        foreach ($statements as $statement) {
            if (preg_match('~^(/\*!\d*\s*)?(set|start\s+transaction|begin|commit|select\s+pg_catalog)\b|^\\\\~i', $statement) !== 1) {
                $pdo->exec($statement);
            }
        }
    }

    /** Adds a row to a table and returns its id. */
    public static function insert(string $table, array $row): mixed { return \TlaPhp\op('insert', self::name_($table), $row); }
    /** The table as the model knows it. A whole application has declared all of its own. */
    private static function name_(string $table): string
    {
        $table = trim($table, '"`');
        if (\TlaPhp\is_whole() && !in_array($table, $all = \TlaPhp\op('tables'), true)) {
            usort($all, fn (string $a, string $b) => levenshtein($a, $table) <=> levenshtein($b, $table));
            \TlaPhp\invalid("The application has no table {$table}. The nearest: " . implode(', ', array_slice($all, 0, 5)));
        }
        return $table;
    }

    /** The committed rows of a table, without taking a step. */
    public static function rows(string $table): array { return \TlaPhp\op('rows', self::name_($table)); }

    /** Declares a table. */
    public static function table(string $table, array $columns = [], array $unique = [], ?string $id = 'id'): void
    {
        $declared = [];
        foreach ($columns as $name => $type) {
            $isNullable = $type[0] === '?';
            $type = ltrim($type, '?');
            // string(50), decimal(8,2)
            $size = [];
            [$type, $collation] = preg_match('/^(.+?)\s+collate\s+(\w+)$/i', $type, $match) === 1 ? [$match[1], $match[2]] : [$type, null];
            if (preg_match('/^(\w+)\((\d+)(?:,\s*(\d+))?\)$/', $type, $match) === 1) {
                [$type, $size] = [$match[1], \TlaPhp\column_size($match[1], $match[2], $collation)];
            } elseif ($type === 'unsigned') {
                $size = \TlaPhp\column_size('int');
            } else {
                $size = \TlaPhp\column_size($type, null, $collation);
            }
            $isUnsigned = $type === 'unsigned';
            $type = match ($type) { 'unsigned', 'tinyint', 'smallint', 'mediumint', 'integer', 'bigint' => 'int', 'json', 'uuid', 'text', 'char', 'varchar', 'binary', 'varbinary', 'blob' => 'string', default => $type };
            if (!in_array($type, ['int', 'string', 'decimal', 'float', 'bool', 'datetime', 'date'], true)) {
                \TlaPhp\unsupported("The column type {$type} is not modelled");
            }
            $declared[$name] = ['type' => $type === 'bool' ? 'int' : $type, 'nullable' => $isNullable, 'default' => null, 'unsigned' => $isUnsigned, 'scale' => $type === 'decimal' && str_contains($columns[$name], '(') ? (int) ($match[3] ?? 0) : 2] + $size;
        }
        if ($declared !== [] && $id !== null && !isset($declared[$id])) {
            $declared = [$id => ['type' => 'int', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0]] + $declared;
        }
        \TlaPhp\op('declare', $table, $declared === [] ? null : $declared, $id, $unique, []);
    }

    /** The jobs or messages waiting in the queues, as class names. */
    public static function waiting(): array { return \TlaPhp\op('waiting'); }

    /** The jobs or messages that failed for good, as class names. */
    public static function failed(): array { return \TlaPhp\op('failed'); }
}

/** The commands of Redis on single values. Each one is atomic, and everyone sees it at once. */
trait RedisCommands
{
    private static function name_($key): string { return "redis:{$key}"; }
    private static function text_($value) { return is_int($value) || is_string($value) ? (string) $value : (is_float($value) || is_bool($value) ? (string) $value : \TlaPhp\unsupported('Only text and numbers can be kept in Redis here')); }
    public function get($key) { $value = \TlaPhp\op('cache_get', self::name_($key)); return $value === null ? self::MISSING : (is_array($value) ? throw (static::FLAVOR === 'predis' ? new \Predis\Response\ServerException('WRONGTYPE Operation against a key holding the wrong kind of value') : new \RedisException('WRONGTYPE Operation against a key holding the wrong kind of value'))  : (string) $value); }
    protected function set_($key, $value, ?int $seconds, ?string $only): bool
    {
        if ($only === 'XX') {
            \TlaPhp\unsupported('SET with XX is not modelled');
        }
        return \TlaPhp\op($only === 'NX' ? 'cache_add' : 'cache_put', self::name_($key), self::text_($value), $seconds);
    }
    /** The options of `SET key value EX 10 NX`, one after the other. */
    protected static function options_(array $words): array
    {
        [$seconds, $only] = [null, null];
        for ($i = 0; $i < count($words); $i++) {
            $word = strtoupper((string) $words[$i]);
            if ($word === 'EX') { $seconds = (int) $words[++$i]; } elseif ($word === 'PX') { $seconds = intdiv((int) $words[++$i] + 999, 1000); } elseif ($word === 'NX' || $word === 'XX') { $only = $word; } elseif ($word !== '') { \TlaPhp\unsupported("SET with {$word} is not modelled"); }
        }
        return [$seconds, $only];
    }
    public function setex($key, $seconds, $value) { return $this->set_($key, $value, (int) $seconds, null); }
    public function setnx($key, $value) { return self::NUMBERS ? (int) $this->set_($key, $value, null, 'NX') : $this->set_($key, $value, null, 'NX'); }
    public function del($key, ...$others) { $count = 0; foreach ([...(array) $key, ...$others] as $one) { $count += (int) \TlaPhp\op('cache_forget', self::name_($one)); } return $count; }
    public function unlink($key, ...$others) { return $this->del($key, ...$others); }
    public function exists($key, ...$others) { $count = 0; foreach ([...(array) $key, ...$others] as $one) { $count += \TlaPhp\op('cache_get', self::name_($one)) === null ? 0 : 1; } return $count; }
    public function incr($key, $by = 1) { return (int) \TlaPhp\op('cache_increment', self::name_($key), (int) $by, false, 'refuse'); }
    public function incrby($key, $by) { return $this->incr($key, $by); }
    public function decr($key, $by = 1) { return $this->incr($key, -$by); }
    public function decrby($key, $by) { return $this->incr($key, -$by); }
    public function expire($key, $seconds) { $isSet = \TlaPhp\op('cache_expire', self::name_($key), (int) $seconds); return self::NUMBERS ? (int) $isSet : $isSet; }
    public function ttl($key) { $left = \TlaPhp\op('cache_ttl', self::name_($key)); return $left === null ? -1 : ($left === 0 ? -2 : $left); }
    /** Only the script everyone uses to release a lock: delete the key if it has this value. */
    protected function release_(string $script, string $key, $token): int
    {
        $known = 'if redis.call("get",KEYS[1])==ARGV[1] then return redis.call("del",KEYS[1]) else return 0 end';
        $plain = static fn (string $text) => strtolower(str_replace(["'", ' ', "\n", "\r", "\t", ';'], ['"', '', '', '', '', ''], $text));
        if ($plain($script) !== $plain($known)) {
            \TlaPhp\unsupported('Scripts in Redis are not modelled, except the one that deletes a key if it has a value');
        }
        return (int) \TlaPhp\op('cache_forget_if', self::name_($key), self::text_($token));
    }
}

/**
 * Hashes, lists, sets and sorted sets of Redis, as one client answers: phpredis (`FLAVOR` 'phpredis') or Predis ('predis').
 * Each command is one step. Laravel's connection holds commands back for MULTI and runs them all as one.
 */
trait RedisStructures
{
    /** Commands held back for MULTI, or null when each runs at once. */
    private ?array $held = null;
    protected function flavor(): string { return static::FLAVOR; }
    private function isPredis(): bool { return $this->flavor() === 'predis'; }
    /** Laravel's connections change some answers of the clients: a list with null for hmget(), the count first for lrem()... */
    private function isLaravel(): bool { return \TlaPhp\constant(static::class, 'LARAVEL') === true; }
    /** What a client answers for something that is not there. */
    private function nothing() { return $this->isPredis() ? null : false; }
    private function flag($n) { return $this->isPredis() ? (int) $n : (bool) $n; }
    private function done() { return $this->isPredis() ? \Predis\Response\Status::get('OK') : true; }
    private function score($score) { return $score === null ? $this->nothing() : ($this->isPredis() ? sprintf('%.17g', (float) $score) : (float) $score); }
    private function failure(string $message): \Throwable { return $this->isPredis() ? new \Predis\Response\ServerException($message) : new \RedisException($message); }
    private function checked($answer)
    {
        if (is_array($answer) && count($answer) === 1 && is_string($answer['#redis-error'] ?? null)) {
            throw $this->failure($answer['#redis-error']);
        }

        return $answer;
    }
    /** @param \Closure(mixed): mixed $shape the shape of the answer for this client */
    private function cmd(string $command, array $arguments, \Closure $shape, bool $isRead = false)
    {
        if ($this->held !== null) {
            $this->held[] = [$command, $arguments, $shape];

            return $this;
        }

        return $shape($this->checked(\TlaPhp\op($isRead ? 'redis_read' : 'redis', $command, $arguments)));
    }
    /** Keeps the commands that come next until holdEnd(), for MULTI. Not named with a `_`: the proxy of Laravel's transaction calls them from __call(). */
    public function holdStart(): void { $this->held = []; }
    public function heldCount(): int { return count($this->held ?? []); }
    /** Runs what was kept, in one step, and gives their answers. */
    public function holdEnd(): ?array
    {
        $held = $this->held ?? [];
        $this->held = null;
        if ($held === []) {
            // Predis has nothing to send, and answers null.
            return $this->isPredis() ? null : [];
        }
        $answers = \TlaPhp\op('redis', 'multi', [array_map(fn (array $one) => [$one[0], $one[1]], $held)]);
        $results = [];
        foreach ($held as $at => [, , $shape]) {
            $results[] = $shape($this->checked($answers[$at]));
        }

        return $results;
    }
    /** The commands on text keys, kept back inside MULTI; false when this is not one of them. */
    public function holdText(string $method, array $a): bool
    {
        $name = fn ($key) => self::name_($key);
        $map = [
            'get' => fn () => ['get', [$name($a[0])], fn ($r) => $r ?? (static::MISSING)],
            'set' => fn () => ['set', [$name($a[0]), (string) $a[1], null], fn ($r) => $this->done()],
            'setex' => fn () => ['set', [$name($a[0]), (string) $a[2], (int) $a[1]], fn ($r) => $this->done()],
            'del' => fn () => ['del', [array_map($name, [...(array) $a[0], ...array_slice($a, 1)])], fn ($r) => $r],
            'exists' => fn () => ['exists', [array_map($name, [...(array) $a[0], ...array_slice($a, 1)])], fn ($r) => $r],
            'incr' => fn () => ['incrby', [$name($a[0]), (int) ($a[1] ?? 1)], fn ($r) => $r],
            'incrby' => fn () => ['incrby', [$name($a[0]), (int) $a[1]], fn ($r) => $r],
            'decr' => fn () => ['incrby', [$name($a[0]), -(int) ($a[1] ?? 1)], fn ($r) => $r],
            'decrby' => fn () => ['incrby', [$name($a[0]), -(int) $a[1]], fn ($r) => $r],
            'expire' => fn () => ['expire', [$name($a[0]), (int) $a[1]], fn ($r) => static::NUMBERS ? $r : (bool) $r],
            'ttl' => fn () => ['ttl', [$name($a[0])], fn ($r) => $r],
        ];
        $method = strtolower($method);
        if (!isset($map[$method])) {
            return false;
        }
        $this->held[] = $map[$method]();

        return true;
    }

    private static function text($value): string { return is_bool($value) ? ($value ? '1' : '') : (is_scalar($value) || $value === null ? (string) $value : \TlaPhp\unsupported('Only text and numbers can be kept in Redis here')); }
    /** @return list<string> */
    private static function texts(array $values): array { return array_map(self::text(...), array_values(array_merge([], ...array_map(fn ($v) => is_array($v) ? array_values($v) : [$v], $values)))); }

    // keys
    public function type($key) { return $this->cmd('type', [self::name_($key)], fn ($r) => $this->isPredis() ? \Predis\Response\Status::get($r) : ['none' => 0, 'string' => 1, 'set' => 2, 'list' => 3, 'zset' => 4, 'hash' => 5][$r], true); }
    public function keys($pattern) { return $this->cmd('keys', [(string) $pattern], fn ($r) => $r, true); }
    public function rename($from, $to) { return $this->cmd('rename', [self::name_($from), self::name_($to)], fn ($r) => $this->done()); }
    public function persist($key) { return $this->cmd('persist', [self::name_($key)], fn ($r) => static::NUMBERS ? $r : (bool) $r); }
    public function dbSize() { return $this->cmd('dbsize', [], fn ($r) => $r, true); }
    public function flushDB($async = null) { return $this->cmd('flushdb', [], fn ($r) => $this->done()); }
    public function flushAll($async = null) { return $this->cmd('flushdb', [], fn ($r) => $this->done()); }
    public function scan($cursor, ...$options) { \TlaPhp\unsupported('SCAN is not modelled: use keys() for a small set'); }
    public function mget($keys, ...$more) { return $this->cmd('mget', [array_map(fn ($key) => self::name_($key), [...(array) $keys, ...$more])], fn ($r) => array_map(fn ($v) => $v ?? static::MISSING, $r), true); }
    public function mset($first, ...$rest)
    {
        $pairs = [];
        if (is_array($first)) {
            foreach ($first as $key => $value) { $pairs[] = [self::name_($key), self::text($value)]; }
        } else {
            $flat = [$first, ...$rest];
            for ($i = 0; $i < count($flat); $i += 2) { $pairs[] = [self::name_($flat[$i]), self::text($flat[$i + 1])]; }
        }

        return $this->cmd('mset', [$pairs], fn ($r) => $this->done());
    }
    public function getSet($key, $value) { return $this->cmd('getset', [self::name_($key), self::text($value)], fn ($r) => $r ?? $this->nothing()); }
    public function incrByFloat($key, $by) { return $this->cmd('incrbyfloat', [self::name_($key), (string) $by], fn ($r) => $this->isPredis() ? $r : (float) $r); }

    // hashes
    private static function pairs(array $args): array
    {
        if (count($args) === 1 && is_array($args[0])) {
            $pairs = [];
            foreach ($args[0] as $field => $value) { $pairs[] = [(string) $field, self::text($value)]; }

            return $pairs;
        }
        $pairs = [];
        for ($i = 0; $i + 1 < count($args); $i += 2) { $pairs[] = [(string) $args[$i], self::text($args[$i + 1])]; }

        return $pairs;
    }
    public function hSet($key, ...$args) { return $this->cmd('hset', [self::name_($key), self::pairs($args)], fn ($r) => $r); }
    public function hMSet($key, ...$dictionary)
    {
        if (count($dictionary) !== 1 || !is_array($dictionary[0])) {
            // Laravel: field, value, field, value
            $combined = [];
            for ($i = 0; $i + 1 < count($dictionary); $i += 2) { $combined[$dictionary[$i]] = $dictionary[$i + 1]; }
            $dictionary = [$combined];
        }

        return $this->cmd('hset', [self::name_($key), self::pairs([$dictionary[0]])], fn ($r) => $this->done());
    }
    public function hSetNx($key, $field, $value) { return $this->cmd('hsetnx', [self::name_($key), (string) $field, self::text($value)], fn ($r) => $this->isLaravel() ? (int) $r : $this->flag($r)); }
    public function hGet($key, $field) { return $this->cmd('hget', [self::name_($key), (string) $field], fn ($r) => $r ?? $this->nothing(), true); }
    public function hMGet($key, ...$fields)
    {
        $fields = array_map('strval', count($fields) === 1 ? (array) $fields[0] : $fields);

        return $this->cmd('hmget', [self::name_($key), $fields], function ($r) use ($fields) {
            if ($this->isPredis()) {
                return $r;
            }
            $found = [];
            foreach ($fields as $at => $field) { $found[$field] = $r[$at] ?? false; }

            return $this->isLaravel() ? array_values($found) : $found;
        }, true);
    }
    public function hGetAll($key)
    {
        return $this->cmd('hgetall', [self::name_($key)], function ($r) {
            $all = [];
            foreach ($r as [$field, $value]) { $all[$field] = $value; }

            return $all;
        }, true);
    }
    public function hDel($key, ...$fields) { return $this->cmd('hdel', [self::name_($key), self::texts($fields)], fn ($r) => $r); }
    public function hExists($key, $field) { return $this->cmd('hexists', [self::name_($key), (string) $field], fn ($r) => $this->flag($r), true); }
    public function hLen($key) { return $this->cmd('hlen', [self::name_($key)], fn ($r) => $r, true); }
    public function hKeys($key) { return $this->cmd('hgetall', [self::name_($key)], fn ($r) => array_map(fn ($pair) => (string) $pair[0], $r), true); }
    public function hVals($key) { return $this->cmd('hgetall', [self::name_($key)], fn ($r) => array_map(fn ($pair) => $pair[1], $r), true); }
    public function hIncrBy($key, $field, $by) { return $this->cmd('hincrby', [self::name_($key), (string) $field, (int) $by], fn ($r) => $r); }
    public function hIncrByFloat($key, $field, $by) { return $this->cmd('hincrbyfloat', [self::name_($key), (string) $field, (string) $by], fn ($r) => $this->isPredis() ? $r : (float) $r); }

    // lists
    public function lPush($key, ...$values) { return $this->cmd('lpush', [self::name_($key), self::texts($values)], fn ($r) => $r); }
    public function rPush($key, ...$values) { return $this->cmd('rpush', [self::name_($key), self::texts($values)], fn ($r) => $r); }
    public function lPushx($key, ...$values) { return $this->cmd('lpush', [self::name_($key), self::texts($values), true], fn ($r) => $r); }
    public function rPushx($key, ...$values) { return $this->cmd('rpush', [self::name_($key), self::texts($values), true], fn ($r) => $r); }
    public function lPop($key, $count = null) { return $this->cmd('lpop', [self::name_($key), $count === null ? null : (int) $count], fn ($r) => $r ?? $this->nothing()); }
    public function rPop($key, $count = null) { return $this->cmd('rpop', [self::name_($key), $count === null ? null : (int) $count], fn ($r) => $r ?? $this->nothing()); }
    public function lLen($key) { return $this->cmd('llen', [self::name_($key)], fn ($r) => $r, true); }
    public function lRange($key, $start, $stop) { return $this->cmd('lrange', [self::name_($key), (int) $start, (int) $stop], fn ($r) => $r, true); }
    public function lIndex($key, $index) { return $this->cmd('lindex', [self::name_($key), (int) $index], fn ($r) => $r ?? $this->nothing(), true); }
    public function lSet($key, $index, $value) { return $this->cmd('lset', [self::name_($key), (int) $index, self::text($value)], fn ($r) => $this->done()); }
    /** The order of the arguments is that of phpredis: the value first; Predis and Laravel have the count first. */
    public function lRem($key, $first, $second = 0)
    {
        [$count, $value] = $this->isPredis() || $this->isLaravel() ? [(int) $first, $second] : [(int) $second, $first];

        return $this->removeFromList($key, $count, $value);
    }
    protected function removeFromList($key, $count, $value) { return $this->cmd('lrem', [self::name_($key), (int) $count, self::text($value)], fn ($r) => $r); }
    public function lTrim($key, $start, $stop) { return $this->cmd('ltrim', [self::name_($key), (int) $start, (int) $stop], fn ($r) => $this->done()); }
    public function rpoplpush($from, $to) { return $this->cmd('rpoplpush', [self::name_($from), self::name_($to)], fn ($r) => $r ?? $this->nothing()); }
    public function blPop(...$arguments) { \TlaPhp\unsupported('BLPOP waits for an item to come; waiting for another process is not modelled: use lpop() in a loop'); }
    public function brPop(...$arguments) { \TlaPhp\unsupported('BRPOP waits for an item to come; waiting for another process is not modelled: use rpop() in a loop'); }

    // sets
    public function sAdd($key, ...$members) { return $this->cmd('sadd', [self::name_($key), self::texts($members)], fn ($r) => $r); }
    public function sRem($key, ...$members) { return $this->cmd('srem', [self::name_($key), self::texts($members)], fn ($r) => $r); }
    public function sMembers($key) { \TlaPhp\note('The members of a set of Redis come in no order that is defined: here they come in the order they were added.'); return $this->cmd('smembers', [self::name_($key)], fn ($r) => $r, true); }
    public function sIsMember($key, $member) { return $this->cmd('sismember', [self::name_($key), self::text($member)], fn ($r) => $this->flag($r), true); }
    public function sCard($key) { return $this->cmd('scard', [self::name_($key)], fn ($r) => $r, true); }
    public function sPop($key, $count = null)
    {
        if ($count !== null && (int) $count !== 1) {
            \TlaPhp\unsupported('SPOP with a count of more than one takes members at random: that is not modelled');
        }

        return $this->cmd('spopOne', [self::name_($key)], fn ($r) => $count === null ? ($r ?? $this->nothing()) : ($r === null ? [] : [$r]));
    }
    public function sRandMember($key, $count = null) { \TlaPhp\unsupported('SRANDMEMBER takes a member at random: that is not modelled'); }
    public function sInter($key, ...$others) { return $this->cmd('setop', ['inter', array_map(fn ($k) => self::name_($k), [...(array) $key, ...$others])], fn ($r) => $r, true); }
    public function sUnion($key, ...$others) { return $this->cmd('setop', ['union', array_map(fn ($k) => self::name_($k), [...(array) $key, ...$others])], fn ($r) => $r, true); }
    public function sDiff($key, ...$others) { return $this->cmd('setop', ['diff', array_map(fn ($k) => self::name_($k), [...(array) $key, ...$others])], fn ($r) => $r, true); }

    // sorted sets
    /** zAdd($key, [$member => $score]), zAdd($key, $score, $member, ...), zAdd($key, $options, $score, $member, ...) */
    public function zAdd($key, ...$args)
    {
        $flags = [];
        $pairs = [];
        $rest = $args;
        if ($rest !== [] && is_array($rest[0]) && !(count($rest) === 1)) {
            foreach ($rest[0] as $name => $on) { $flags[] = strtolower((string) (is_int($name) ? $on : $name)); }
            array_shift($rest);
        }
        while ($rest !== [] && is_string($rest[0]) && in_array(strtolower($rest[0]), ['nx', 'xx', 'ch', 'incr', 'gt', 'lt'], true)) {
            $flags[] = strtolower(array_shift($rest));
        }
        if (count($rest) === 1 && is_array($rest[0])) {
            foreach ($rest[0] as $member => $score) { $pairs[] = [(string) $score, (string) $member]; }
        } else {
            for ($i = 0; $i + 1 < count($rest); $i += 2) { $pairs[] = [(string) $rest[$i], (string) $rest[$i + 1]]; }
        }

        return $this->cmd('zadd', [self::name_($key), $pairs, $flags], fn ($r) => in_array('incr', $flags, true) ? $this->score($r) : $r);
    }
    public function zRem($key, ...$members) { return $this->cmd('zrem', [self::name_($key), self::texts($members)], fn ($r) => $r); }
    public function zScore($key, $member) { return $this->cmd('zscore', [self::name_($key), self::text($member)], fn ($r) => $this->score($r), true); }
    public function zCard($key) { return $this->cmd('zcard', [self::name_($key)], fn ($r) => $r, true); }
    public function zRank($key, $member) { return $this->cmd('zrank', [self::name_($key), self::text($member)], fn ($r) => $r ?? $this->nothing(), true); }
    public function zRevRank($key, $member) { return $this->cmd('zrank', [self::name_($key), self::text($member), true], fn ($r) => $r ?? $this->nothing(), true); }
    private function withScores($pairs, bool $withScores)
    {
        if (!$withScores) {
            return array_map(fn ($pair) => $pair[0], $pairs);
        }
        $found = [];
        foreach ($pairs as [$member, $score]) { $found[$member] = $this->score($score); }

        return $found;
    }
    private static function wants($option): bool { return $option === true || (is_array($option) && (($option['withscores'] ?? $option['WITHSCORES'] ?? false) === true || in_array('withscores', array_map('strtolower', array_filter($option, 'is_string')), true))); }
    public function zRange($key, $start, $stop, $withScores = false) { $with = self::wants($withScores); return $this->cmd('zrange', [self::name_($key), (int) $start, (int) $stop], fn ($r) => $this->withScores($r, $with), true); }
    public function zRevRange($key, $start, $stop, $withScores = false) { $with = self::wants($withScores); return $this->cmd('zrange', [self::name_($key), (int) $start, (int) $stop, true], fn ($r) => $this->withScores($r, $with), true); }
    private function byScore($key, $min, $max, $options, bool $reverse)
    {
        $with = self::wants($options);
        $limit = is_array($options) ? ($options['limit'] ?? $options['LIMIT'] ?? null) : null;
        [$offset, $count] = $limit === null ? [null, null] : (array_is_list($limit) ? [(int) $limit[0], (int) $limit[1]] : [(int) $limit['offset'], (int) $limit['count']]);

        return $this->cmd('zrangebyscore', [self::name_($key), (string) $min, (string) $max, $reverse, $offset, $count], fn ($r) => $this->withScores($r, $with), true);
    }
    public function zRangeByScore($key, $min, $max, $options = []) { return $this->byScore($key, $min, $max, $options, false); }
    /** Redis wants the larger bound first: so does this. */
    public function zRevRangeByScore($key, $max, $min, $options = []) { return $this->byScore($key, $min, $max, $options, true); }
    public function zCount($key, $min, $max) { return $this->cmd('zcount', [self::name_($key), (string) $min, (string) $max], fn ($r) => $r, true); }
    public function zRemRangeByScore($key, $min, $max) { return $this->cmd('zremrangebyscore', [self::name_($key), (string) $min, (string) $max], fn ($r) => $r); }
    public function zRemRangeByRank($key, $start, $stop) { return $this->cmd('zremrangebyrank', [self::name_($key), (int) $start, (int) $stop], fn ($r) => $r); }
    public function zIncrBy($key, $by, $member) { return $this->cmd('zincrby', [self::name_($key), (string) $by, self::text($member)], fn ($r) => $this->score($r)); }
    public function zPopMin($key, $count = null) { return $this->cmd('zpop', [self::name_($key), false, (int) ($count ?? 1)], fn ($r) => $this->withScores($r, true)); }
    public function zPopMax($key, $count = null) { return $this->cmd('zpop', [self::name_($key), true, (int) ($count ?? 1)], fn ($r) => $this->withScores($r, true)); }
    public function zUnionStore($output, $keys, ...$options) { \TlaPhp\unsupported('ZUNIONSTORE is not modelled'); }
    public function zInterStore($output, $keys, ...$options) { \TlaPhp\unsupported('ZINTERSTORE is not modelled'); }
}

/** An error of the database, before a framework's adapter turns it into its own. */
class DatabaseError extends \Exception
{
    public string $kind = '';
    public string $sqlState = '';
    /** The number and the text of the database itself, which PDO puts in errorInfo. */
    public int $errno = 0;
    public string $text = '';
}

/** What the adapters of the frameworks share to build statements. */
final class Db
{
    /** @param \Closure(DatabaseError): \Throwable $convert gives the framework's own exception */
    public static function perform(\Closure $convert, string $operation, mixed ...$arguments): mixed
    {
        try {
            return \TlaPhp\op($operation, ...$arguments);
        } catch (DatabaseError $error) {
            throw $convert($error);
        }
    }

    /** The id an INSERT leaves: that of its first row in MySQL, and the last number of the sequence in PostgreSQL. */
    public static function lastId(array $ids, mixed $otherwise = 0): mixed { return $ids[self::isPostgres() ? count($ids) - 1 : 0] ?? $otherwise; }
    /** What PDO::inTransaction() says, which several frameworks ask before they end one. */
    public static function inTransaction(): bool { return \TlaPhp\op('in_transaction'); }
    public static function isPostgres(): bool { return \TlaPhp\op('dialect') === 'postgres'; }
    /** A text in SQL, as the driver writes it: with backslashes for MySQL, and with '' for PostgreSQL. */
    public static function quote(string $text): string
    {
        return "'" . (self::isPostgres() ? str_replace("'", "''", $text) : strtr($text, ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\0" => '\\0', "\x1a" => '\\Z'])) . "'";
    }
    public static function quoteName(string $name): string { return self::isPostgres() ? '"' . str_replace('"', '""', $name) . '"' : '`' . str_replace('`', '``', $name) . '`'; }

    public static function explainSum(mixed $sum): mixed
    {
        if (is_string($sum) && !self::isPostgres()) {
            \TlaPhp\note("sum() gives a text, as MySQL does for SUM: '20' and not 20. A comparison with === needs a cast.");
        }
        return $sum;
    }

    /** The names of the columns that a query gives, which it has without rows too. */
    public static function columnsOf(string $operation, mixed ...$arguments): array
    {
        return \TlaPhp\op('names', $operation, ...$arguments) ?? \TlaPhp\unsupported('The columns of a result are not known: its table was declared without them');
    }

    /** The arguments of 'sql' or 'statement' for a connection without the strict mode of MySQL. */
    public static function withoutStrict(string $operation, array $arguments): array
    {
        return match ($operation) {
            'sql' => [$arguments[0], $arguments[1] ?? [], $arguments[2] ?? false, true],
            'statement' => [['isLax' => true] + $arguments[0]],
            default => $arguments,
        };
    }

    /** The arguments of 'sql' or 'statement' for a connection opened with MYSQL_ATTR_FOUND_ROWS. */
    public static function countingFound(string $operation, array $arguments): array
    {
        return match ($operation) {
            'sql' => [$arguments[0], $arguments[1] ?? [], true],
            'statement' => [['countsFound' => true] + $arguments[0]],
            default => $arguments,
        };
    }
    /** A query; another query may stand for its table. */
    public static function select(string|array $table, ?string $alias, array $parts): array
    {
        return $parts + ['kind' => 'select', 'distinct' => false, 'columns' => [[['*'], null]], 'from' => [$table, $alias ?? $table], 'joins' => [], 'where' => null, 'group' => [], 'having' => null, 'order' => [], 'limit' => null, 'offset' => null, 'lock' => null];
    }
    public static function insert(string $table, array $rows): array
    {
        return ['kind' => 'insert', 'table' => $table, 'rows' => array_map(self::values(...), $rows), 'conflict' => null, 'set' => []];
    }
    /** Plain values as expressions; expressions, which are arrays, stay. */
    public static function values(array $row): array { return array_map(fn ($value) => is_array($value) ? $value : ['val', $value], $row); }
    public static function update(string $table, array $set, ?array $where, ?string $alias = null): array
    {
        return ['kind' => 'update', 'table' => $table, 'alias' => $alias ?? $table, 'set' => self::values($set), 'where' => $where];
    }
    public static function delete(string $table, ?array $where, ?string $alias = null): array
    {
        return ['kind' => 'delete', 'table' => $table, 'alias' => $alias ?? $table, 'where' => $where];
    }

    public static function count(mixed $n): ?array { return $n === null ? null : ['val', (int) $n]; }
    public static function call(string $function, ?string $column): array { return ['fn', $function, [$column === null || $column === '*' ? ['*'] : ['col', $column]], false]; }
    public static function equals(string $column, mixed $value): array { return $value === null ? ['null', ['col', $column]] : ['op', '=', ['col', $column], ['val', $value]]; }
    public static function in(string $column, array $values): array { return ['in', ['col', $column], array_map(fn ($value) => ['val', $value], array_values($values))]; }
    /** Joins conditions with `and` or `or`; null when there is none. */
    public static function join(string $operator, array $tests): ?array
    {
        $all = null;
        foreach ($tests as $test) {
            if ($test !== null) {
                $all = $all === null ? $test : [$operator, $all, $test];
            }
        }
        return $all;
    }
    public static function parse(string $text, array $parameters = []): array { return \TlaPhp\sql('expression', $text, $parameters); }
    /** Whether the statement written in SQL gives rows. */
    public static function isRead(string $sql): bool { return preg_match('/^\s*\(?\s*(select|with|show)\b/i', $sql) === 1; }
}

/**
 * Rows for `setUp()`, written straight into the database: no listener, callback or model event runs. Only the columns that matter are given; what the
 * table does not let be empty is filled in, rows of other tables included.
 */
final class Rows
{
    /**
     * @param string $table a table, or the class of an entity or of a model
     * @param array<string, mixed> $values by column, or by property of the entity
     * @return int|string|null its number, or null in a table without one
     */
    public static function add(string $table, array $values = []): int|string|null
    {
        return self::insert($table, $values, []);
    }

    /** @return list<int|string|null> */
    public static function addMany(int $count, string $table, array $values = []): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = self::insert($table, $values, []);
        }
        return $ids;
    }

    private static function insert(string $table, array $values, array $around): int|string|null
    {
        [$table, $values, $defaults, $family] = self::read($table, $values) + [3 => []];
        if (in_array($table, $around, true)) {
            \TlaPhp\invalid('Rows::add() cannot choose the rows of ' . implode(', ', [...$around, $table]) . ': each needs one of the other first. Give one of them a number that exists');
        }
        // A class of which the rows are in the tables of its parents too: one number for all.
        foreach ($family as $part) {
            $number = self::write(...$part, around: [...$around, $table], given: $number ?? null);
        }
        return self::write($table, $values, $defaults, $around, $number ?? null);
    }

    /** @param int|string|null $given the number that the row has in the table of its parent */
    private static function write(string $table, array $values, array $defaults, array $around, int|string|null $given): int|string|null
    {
        $known = \TlaPhp\op('columns', $table) ?? \TlaPhp\invalid("Rows::add() found no table {$table}. Give the class of an entity or model, or a table that a migration creates" . (\TlaPhp\is_whole() ? App::$unmade_ : ''));
        if ($given !== null) {
            $values[$known['id']] = $given;
        }
        $number = count(\TlaPhp\op('rows', $table)) + 1;
        $parents = array_column($known['foreign'], null, 'column');
        $single = [];
        foreach ($known['unique'] as $columns) {
            foreach ($columns as $column) {
                $single[$column] = true;
            }
        }
        foreach ($known['columns'] ?? [] as $name => $column) {
            if (array_key_exists($name, $values)) {
                continue;
            }
            if ($name === $known['id']) {
                if ($column['type'] === 'string') {
                    $values[$name] = ($column['size'] ?? 36) >= 36 ? sprintf('00000000-0000-4000-8000-%012d', $number) : "{$name}{$number}";
                }
            } elseif (isset($defaults[$name])) {
                $values[$name] = $defaults[$name];
            } elseif ($column['nullable'] || $column['default'] !== null) {
                continue;
            } elseif (isset($parents[$name])) {
                $rows = isset($single[$name]) ? [] : \TlaPhp\op('rows', $parents[$name]['table']);
                $values[$name] = $rows === [] ? self::insert($parents[$name]['table'], [], [...$around, $table]) : $rows[0][$parents[$name]['on']];
            } else {
                $text = isset($single[$name]) ? "{$name}{$number}" : $name;
                $values[$name] = match (true) {
                    isset($column['allowed']) => $column['allowed'][0],
                    isset($column['isJson']) => '[]',
                    $column['type'] === 'string' => isset($column['size']) && strlen($text) > $column['size'] ? substr(isset($single[$name]) ? (string) $number : $text, 0, $column['size']) : $text,
                    $column['type'] === 'datetime' => date('Y-m-d H:i:s'),
                    $column['type'] === 'date' => date('Y-m-d'),
                    default => isset($single[$name]) ? $number : 0,
                };
            }
        }
        $ids = \TlaPhp\op('statement', Db::insert($table, [$values]))['ids'] ?? [];
        return $known['id'] === null ? null : ($values[$known['id']] ?? $ids[0] ?? null);
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3?: list<array>} the table, the values by column, what the class starts with, and the same for the tables of its parents */
    private static function read(string $table, array $values): array
    {
        $class = null;
        if (\TlaPhp\is_used('doctrine.php')) {
            foreach (\Doctrine\ORM\ModelledSchema::entities() as $entity) {
                if ($entity === ltrim($table, '\\') || \Doctrine\ORM\ModelledMapping::of($entity)->table === $table) {
                    return \Doctrine\ORM\ModelledMapping::of($entity)->rowOf_($values);
                }
            }
        }
        $defaults = $family = [];
        if (\TlaPhp\is_whole() && !str_contains($table, '\\')) {
            $table = App::classOf_($table, $values) ?? $table;
        }
        if (\TlaPhp\is_whole() && ($mapped = App::rowOf_($table, $values)) !== null) {
            [$table, $values, $defaults, $family] = $mapped + [3 => []];
        } elseif (class_exists($table)) {
            $class = $table;
            $model = method_exists($class, 'tableName') ? null : new $class();
            $table = $model === null ? trim($class::tableName(), '{}%') : (method_exists($model, 'getTable') ? $model->getTable() : \TlaPhp\invalid("Rows::add() does not know the table of {$class}: give its name"));
            if ($model !== null && method_exists($model, 'getAttributes')) {
                $defaults = $model->getAttributes();
                foreach (method_exists($model, 'getCasts') ? $model->getCasts() : [] as $name => $cast) {
                    if (is_string($cast) && enum_exists($cast)) {
                        $defaults[$name] ??= $cast::cases()[0]->value;
                    }
                }
            }
        }
        foreach ($family as $at => $part) {
            $family[$at][1] = array_map(self::plain(...), $part[1]);
        }
        return [$table, array_map(self::plain(...), $values), $defaults, $family];
    }
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_array($value) => json_encode($value),
            is_object($value) && method_exists($value, 'getKey') => $value->getKey(),
            default => $value,
        };
    }
}

/**
 * Builds objects by the types of their constructors, as the containers of the
 * frameworks do. What it cannot build is an error that says what to declare.
 */
class Container
{
    private static ?Container $current = null;
    private array $given = [];
    private array $shared = [];
    /** @var list<string> */
    private array $building = [];
    /** Everything it gave while the scenario was set up; null when nobody asks. */
    private ?array $made = null;

    public static function get(): Container { return self::$current ??= new Container(); }

    public function bind(string $wanted, mixed $given, bool $isShared = false): void
    {
        $this->given[ltrim($wanted, '\\')] = [$given, $isShared];
        unset($this->shared[ltrim($wanted, '\\')]);
    }

    public function instance(string $wanted, mixed $object): void { $this->shared[ltrim($wanted, '\\')] = $object; }

    /** Whether the scenario or the framework says what to use for it. */
    public function isGiven(string $wanted): bool { return isset($this->given[ltrim($wanted, '\\')]) || isset($this->shared[ltrim($wanted, '\\')]); }

    /** Gives what $wrap makes of the service that was there. */
    public function decorate(string $wanted, \Closure $wrap): void
    {
        $wanted = ltrim($wanted, '\\');
        $before = $this->given[$wanted] ?? null;
        $this->given[$wanted] = [function () use ($wanted, $before, $wrap) {
            $outer = $this->given[$wanted];
            if ($before === null) {
                unset($this->given[$wanted]);
            } else {
                $this->given[$wanted] = $before;
            }
            $inner = $this->make($wanted);
            unset($this->shared[$wanted]);
            $this->given[$wanted] = $outer;
            return $wrap($inner);
        }, true];
    }

    public function has(string $wanted): bool { return isset($this->given[$wanted]) || isset($this->shared[$wanted]) || class_exists($wanted); }

    public function isMade(object $object): bool { return in_array($object, $this->made ?? [], true); }
    public function remember(): void { $this->made = []; }

    public function make(string $class, array $parameters = []): mixed
    {
        $object = $this->find($class, $parameters);
        if ($this->made !== null && is_object($object) && !$this->isMade($object)) {
            $this->made[] = $object;
        }
        return $object;
    }

    /** A service that another one needs. When it cannot be built, whoever calls it gets the reason: many are at hand and never used. */
    private function makeOrLater(string $class): mixed
    {
        $object = null;
        $building = $this->building;
        $problem = \TlaPhp\attempt(function () use ($class, &$object) { $object = $this->make($class); });
        if ($problem === null) {
            return $object;
        }
        $this->building = $building;
        return \TlaPhp\missing($class, $problem);
    }

    /** Whether the container of the framework gives the same object to everyone, unless told otherwise. */
    private static function sharesServices(): bool { return !\TlaPhp\is_used('laravel.php') && (\TlaPhp\is_used('symfony.php') || \TlaPhp\is_used('laminas.php') || \TlaPhp\is_used('slim.php') || \TlaPhp\is_used('yii3.php')); }

    private function find(string $class, array $parameters): mixed
    {
        $class = ltrim($class, '\\');
        if (\TlaPhp\is_used('laravel.php')) {
            $class = \Illuminate\Foundation\ModelledApplication::unalias($class);
        }
        if (isset($this->shared[$class]) && $parameters === []) {
            return $this->shared[$class];
        }
        if (isset($this->given[$class])) {
            [$given, $isShared] = $this->given[$class];
            $object = match (true) {
                $given instanceof \Closure => $given($this, $parameters),
                is_string($given) && $given !== $class && (class_exists($given) || interface_exists($given)) => $this->make($given, $parameters),
                $given === $class => $this->build($class, $parameters),
                is_string($given) && (class_exists($class) || interface_exists($class)) => \TlaPhp\invalid("#[Bind] gives {$given} for {$class}, and no class with that name was found"),
                default => $given,
            };
        } else {
            // Only of the interface itself: a class that implements it has the constant too, and is what it is.
            $default = interface_exists($class) && \TlaPhp\is_stub($class) ? \TlaPhp\constant($class, 'MODELLED_BY') : null;
            if ($default !== null && $default !== $class) {
                $object = $this->make($default, $parameters);
                $isShared = true;
            } else {
                $object = $this->build($class, $parameters);
                $isShared = $parameters === [] && (\TlaPhp\constant($class, 'IS_SHARED') === true || self::sharesServices());
            }
        }
        if (\TlaPhp\is_used('laravel.php') && is_object($object)) {
            $object = \Illuminate\Foundation\ModelledApplication::extended($class, $object);
        }
        if ($isShared) {
            $this->shared[$class] = $object;
        }
        if (\TlaPhp\is_used('laravel.php') && is_object($object)) {
            \Illuminate\Foundation\ModelledApplication::resolved($class, $object);
        }
        return $object;
    }

    /** For the container of Laravel: what is shared now, whatever it is, or null. */
    public function sharedInstance(string $wanted): mixed { return $this->shared[ltrim($wanted, '\\')] ?? null; }
    public function forget(string $wanted): void { unset($this->shared[ltrim($wanted, '\\')]); }
    public function isSharedBinding(string $wanted): bool { $wanted = ltrim($wanted, '\\'); return isset($this->shared[$wanted]) || ($this->given[$wanted][1] ?? false); }

    private function build(string $class, array $parameters): object
    {
        if (interface_exists($class)) {
            $only = \TlaPhp\is_used('symfony.php') ? self::onlyImplementation($class) : null;
            if ($only !== null) {
                return $this->make($only, $parameters);
            }
            \TlaPhp\unsupported("{$class} is an interface: say what to use for it with #[Bind({$class}::class, ...)] on the scenario");
        }
        if (in_array($class, $this->building, true)) {
            \TlaPhp\unsupported("{$class} needs itself to be built");
        }
        $this->building[] = $class;
        $arguments = method_exists($class, '__construct') ? $this->arguments($class, '__construct', $parameters) : [];
        array_pop($this->building);
        $object = \TlaPhp\construct($class, $arguments);
        foreach (\TlaPhp\is_used('symfony.php') ? \TlaPhp\methods_with($class, 'Symfony\\Contracts\\Service\\Attribute\\Required') : [] as $method) {
            \TlaPhp\call($object, $method, $this->arguments($class, $method));
        }
        return $object;
    }

    /** Symfony uses the only class of the application that implements an interface. */
    private static function onlyImplementation(string $interface): ?string
    {
        $found = array_values(array_filter(\TlaPhp\classes_in('src'), fn ($class) => class_exists($class) && is_subclass_of($class, $interface)));
        return count($found) === 1 ? $found[0] : \Symfony\Component\DependencyInjection\ModelledServices::aliased($interface, $found);
    }

    /** Builds a class whatever is bound to its name. */
    public function make_(string $class, array $parameters): object { return $this->build(ltrim($class, '\\'), $parameters); }

    /** What an attribute says a parameter gets, in an array, or null. */
    private static function wired(array $attributes, ?string $class = null): ?array
    {
        if ($attributes === []) {
            return null;
        }
        foreach ($attributes as [$name, $arguments]) {
            if ($name === 'Illuminate\\Container\\Attributes\\Config') {
                return [config($arguments['key'] ?? $arguments[0], $arguments['default'] ?? $arguments[1] ?? null)];
            }
            if ($name === 'DI\\Attribute\\Inject' && isset($arguments[0])) {
                return [self::get()->make($arguments[0])];
            }
        }
        return \TlaPhp\is_used('symfony.php') ? \Symfony\Component\DependencyInjection\ModelledServices::autowired($attributes, $class) : null;
    }

    /** The arguments for a method or closure, by type; $parameters by name or position win. */
    public function arguments(string|object $target, ?string $method, array $parameters = []): array
    {
        $arguments = [];
        $position = 0;
        foreach (\TlaPhp\param_types($target, $method) as $parameter) {
            $name = $parameter['name'];
            $class = $parameter['class'];
            if (array_key_exists($name, $parameters)) {
                $arguments[] = $parameters[$name];
            } elseif ($class !== null && isset($parameters[$class])) {
                $arguments[] = $parameters[$class];
            } elseif (array_key_exists($position, $parameters) && ($class === null || $parameters[$position] instanceof $class)) {
                $arguments[] = $parameters[$position++];
            } elseif (is_string($target) && $method === '__construct' && \TlaPhp\is_used('laravel.php') && ($context = \Illuminate\Foundation\ModelledApplication::contextual($target, $class, $name)) !== null) {
                $arguments[] = $context[0];
            } elseif (isset($this->given['$' . $name])) {
                $arguments[] = $this->given['$' . $name][0] instanceof \Closure ? $this->make('$' . $name) : $this->given['$' . $name][0];
            } elseif (($wired = self::wired($parameter['attributes'], $class)) !== null) {
                $arguments[] = $wired[0];
            } elseif ($class !== null && (!$parameter['hasDefault'] || isset($this->given[$class]) || isset($this->shared[$class]))) {
                $arguments[] = $parameter['isNullable'] && !$this->has($class) && !interface_exists($class) ? null : ($this->building === [] || $method !== '__construct' ? $this->make($class) : $this->makeOrLater($class));
            } elseif ($parameter['hasDefault']) {
                break;
            } elseif ($parameter['isNullable']) {
                $arguments[] = null;
            } else {
                $where = is_string($target) ? $target : 'a closure';
                \TlaPhp\unsupported("Nothing says what \${$name} of {$where} is: add #[Bind('\${$name}', ...)] to the scenario");
            }
        }
        return $arguments;
    }
}

/** What runs a process of a scenario, or a job of its queue. */
final class Runtime
{
    /** Properties of the scenario with a service of the process that ran setUp(). */
    private const string KEPT = ' services';

    public static function start(object $scenario, bool $isFirst = false): void
    {
        $container = Container::get();
        $before = $isFirst ? [] : \TlaPhp\values($scenario);
        self::startApplication($scenario, $isFirst, $container);
        foreach ($before[self::KEPT] ?? [] as $name) {
            if (\TlaPhp\read_property($scenario, $name) === $before[$name]) {
                \TlaPhp\unsupported("setUp() keeps a service in \${$name}, but each process has its own services: take it in the constructor, in boot(), or as a parameter of the method");
            }
        }
    }

    private static function startApplication(object $scenario, bool $isFirst, Container $container): void
    {
        $container->instance(Container::class, $container);
        $given = [];
        foreach (\TlaPhp\attributes($scenario::class) as [$name, $arguments]) {
            if ($name === 'TlaPhp\\Php\\Attribute\\Bind') {
                $given[$arguments[0] ?? $arguments['wanted']] = $arguments[1] ?? $arguments['given'];
            }
        }
        foreach ($given as $wanted => $one) {
            $container->bind($wanted, $one, true);
        }
        $isWhole = \TlaPhp\is_whole();
        if ($isWhole) {
            App::given_($given);
            App::begin_($isFirst);
        } elseif (\TlaPhp\is_used('symfony.php')) {
            \Symfony\Component\DependencyInjection\ModelledServices::start($container);
        }
        if (!$isWhole && \TlaPhp\is_used('laravel.php')) {
            \Illuminate\Foundation\ModelledApplication::start($container);
        }
        if (\TlaPhp\is_used('yii2.php')) {
            \yii\base\ModelledApplication::start();
        }
        // The services of the constructor are made again for each process; what setUp() left in other properties stays.
        if (method_exists($scenario, '__construct')) {
            $arguments = $container->arguments($scenario, '__construct');
            if ($isFirst) {
                \TlaPhp\call($scenario, '__construct', $arguments);
            } elseif ($arguments !== []) {
                foreach (\TlaPhp\values(\TlaPhp\construct($scenario::class, $arguments)) as $name => $value) {
                    if (is_object($value) && in_array($value, $arguments, true)) {
                        \TlaPhp\write_property($scenario, $name, $value);
                    }
                }
            }
        }
        if (method_exists($scenario, 'boot')) {
            \TlaPhp\call($scenario, 'boot', $container->arguments($scenario, 'boot'));
        }
    }

    public static function setUp(object $scenario): object
    {
        Container::get()->remember();
        self::start($scenario, true);
        if (\TlaPhp\is_whole()) {
            App::prepare_();
        } else {
            if (\TlaPhp\is_used('laravel.php')) {
                \Illuminate\Foundation\ModelledApplication::migrate();
            }
            if (\TlaPhp\is_used('codeigniter.php')) {
                \CodeIgniter\ModelledApplication::migrate();
            }
            if (\TlaPhp\is_used('cakephp.php')) {
                \Migrations\ModelledMigrations::run();
            }
            if (\TlaPhp\is_used('yii2.php')) {
                \yii\base\ModelledApplication::migrate();
            }
            if (\TlaPhp\is_used('yii3.php')) {
                \Yiisoft\Db\Migration\ModelledMigrations::run();
            }
            if (\TlaPhp\is_used('doctrine.php')) {
                \Doctrine\ORM\ModelledSchema::declare();
            }
        }
        if (method_exists($scenario, 'setUp')) {
            \TlaPhp\call($scenario, 'setUp', Container::get()->arguments($scenario, 'setUp'));
        }
        $kept = array_keys(array_filter(\TlaPhp\values($scenario), fn ($value) => is_object($value) && Container::get()->isMade($value)));
        if ($kept !== []) {
            \TlaPhp\write_property($scenario, self::KEPT, $kept);
        }
        return $scenario;
    }

    /** A process has started, and does what the scenario says. */
    public static function run(object $scenario, string $method): mixed
    {
        try {
            $result = \TlaPhp\call($scenario, $method, Container::get()->arguments($scenario, $method));
        } catch (\Throwable $error) {
            // The process ends in order: a framework caught it.
            self::shutDown();
            \TlaPhp\destroy(true);
            throw $error;
        }
        self::end();
        return $result;
    }

    /** Runs a test of the project up to the request that the scenario is about. False when the test made no such request. */
    public static function arrange(string $class, string $method): bool { return App\ProjectTest::arrange($class, $method); }
    public static function request(object $scenario): void
    {
        try {
            App\ProjectTest::send();
        } catch (\Throwable $error) {
            self::shutDown();
            \TlaPhp\destroy(true);
            throw $error;
        }
        self::end();
    }

    /** @param array{runner: string, body: mixed, attempts: int} $job */
    public static function work(object $scenario, array $job): void
    {
        $job['runner']::work($job['body'], $job['attempts'], $job['entry']);
        self::end();
    }

    private static array $last = [];
    /** Something to do when the process has done everything else, such as after the response. */
    public static function afterwards_(\Closure $callback): void { self::$last[] = $callback; }

    private static array $atShutdown = [];
    /** For register_shutdown_function(). */
    public static function atShutdown(callable $callback, mixed ...$arguments): void
    {
        \TlaPhp\note('A function of register_shutdown_function() runs when the process or the job has ended, and does not run after exit()');
        self::$atShutdown[] = [$callback, $arguments];
    }
    private static function shutDown(): void
    {
        while (self::$atShutdown !== []) {
            [$callback, $arguments] = array_shift(self::$atShutdown);
            $callback(...$arguments);
        }
    }

    private static function end(): void
    {
        \TlaPhp\destroy();
        foreach (self::$last as $callback) {
            $callback();
        }
        self::shutDown();
        \TlaPhp\destroy(true);
        if (\TlaPhp\is_used('yii2.php')) {
            \yii\base\ModelledApplication::end();
        }
    }
}
}
