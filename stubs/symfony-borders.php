<?php

/*
 * What of Symfony stands for the world: the caches that processes share, the clock, and copies of objects.
 * Of a whole application these are used instead of the real classes: see BORDERS in Program.php.
 */

namespace Symfony\Component\VarExporter {
class DeepCloner
{
    public function __construct(private mixed $value_, ?array $allowedClasses = null, bool $allowNamedClosure = false) { $this->value_ = \TlaPhp\copy($value_); }
    public static function deepClone(mixed $value, ?array $allowedClasses = null, bool $allowNamedClosure = false): mixed { return \TlaPhp\copy($value); }
    public function isStaticValue(): bool { return $this->value_ === null || is_scalar($this->value_) || $this->value_ instanceof \UnitEnum; }
    public function clone(?array $allowedClasses = null, bool $allowNamedClosure = false): mixed { return \TlaPhp\copy($this->value_); }
}
}
namespace Symfony\Component\Cache\Adapter {
/** What is computed once when the application is built: it is there before any process, and no process waits for it. */
class SystemPool extends ArrayAdapter
{
    private array $items_ = [];
    private static ?\Closure $make_ = null;

    public function __construct(private string $space_)
    {
        parent::__construct(0, false);
        self::$make_ ??= \Closure::bind(static function (string $key, mixed $value, bool $isHit): \Symfony\Component\Cache\CacheItem {
            $item = new \Symfony\Component\Cache\CacheItem();
            $item->key = $key;
            $item->value = $value;
            $item->isHit = $isHit;
            return $item;
        }, null, \Symfony\Component\Cache\CacheItem::class);
    }
    public function hasItem(mixed $key): bool
    {
        if (!array_key_exists($key, $this->items_)) {
            $kept = \TlaPhp\kept("{$this->space_}:{$key}") ?? $this->load_($key);
            if ($kept === null) {
                return false;
            }
            $this->items_[$key] = $kept[0];
        }
        return true;
    }
    /** @return array{mixed}|null what was there before any process */
    protected function load_(string $key): ?array { return null; }
    public function getItem(mixed $key): \Symfony\Component\Cache\CacheItem
    {
        $isHit = $this->hasItem($key);
        return (self::$make_)($key, $isHit ? $this->items_[$key] : null, $isHit);
    }
    public function getItems(array $keys = []): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->getItem($key);
        }
    }
    public function save(\Psr\Cache\CacheItemInterface $item): bool
    {
        $parts = (array) $item;
        [$key, $value] = [$parts["\0*\0key"], $parts["\0*\0value"]];
        $this->items_[$key] = $value;
        \TlaPhp\keep("{$this->space_}:{$key}", $value);
        return true;
    }
    public function deleteItem(mixed $key): bool { unset($this->items_[$key]); return true; }
    public function clear(string $prefix = ''): bool { $this->items_ = []; return true; }
    public function withSubNamespace(string $namespace): static { return new static("{$this->space_}/{$namespace}"); }
}
/** The same: a file that cache:warmup writes. */
class PhpArrayAdapter extends SystemPool
{
    private static array $warm_ = [];
    private string $file_;
    public function __construct(string $file, mixed $fallbackPool = null)
    {
        parent::__construct($file);
        $this->file_ = $file;
    }
    protected function load_(string $key): ?array
    {
        self::$warm_[$this->file_] ??= (is_file($this->file_) ? include $this->file_ : null) ?: [[], []];
        [$keys, $values] = self::$warm_[$this->file_];
        if (!isset($keys[$key])) {
            return null;
        }
        $value = $values[$keys[$key]];
        if ($value === 'N;') {
            $value = null;
        } elseif ($value instanceof \Symfony\Component\Cache\Traits\CachedValueInterface) {
            try {
                $value = $value->getValue();
            } catch (\Throwable) {
                return null;
            }
        } elseif ($value instanceof \Closure) {
            $value = $value();
        }
        \TlaPhp\keep("{$this->file_}:{$key}", $value);
        return [$value];
    }
    public static function create(string $file, mixed $fallbackPool): mixed { return new self($file, $fallbackPool); }
}
/** The same: the store of AbstractAdapter::createSystemCache(). */
class PhpFilesAdapter extends SystemPool
{
    public function __construct(string $namespace = '', int $defaultLifetime = 0, ?string $directory = null, bool $appendOnly = false)
    {
        if (!$appendOnly) {
            \TlaPhp\unsupported('PhpFilesAdapter is modelled for the system cache only');
        }
        parent::__construct($namespace);
    }
    public static function isSupported(): bool { return true; }
    public function setLogger(mixed $logger): void {}
}
/** What the pools that all processes share have in common: AbstractAdapter is real, and this is its store. */
trait SharedStore
{
    protected function doFetch(array $ids): iterable
    {
        foreach ($ids as $id) {
            if (str_contains($id, ':workers.restart_requested_timestamp')) {
                continue; // messenger:stop-workers is no part of a scenario, and a worker asks for it after each message
            }
            $kept = \TlaPhp\op('cache_get', $id);
            if ($kept !== null) {
                yield $id => \TlaPhp\thaw($kept['value']);
            }
        }
    }
    protected function doHave(string $id): bool { return \TlaPhp\op('cache_get', $id) !== null; }
    protected function doClear(string $namespace): bool { return \TlaPhp\op('cache_flush', $namespace); }
    protected function doDelete(array $ids): bool
    {
        foreach ($ids as $id) {
            \TlaPhp\op('cache_forget', $id);
        }
        return true;
    }
    protected function doSave(array $values, int $lifetime): array|bool
    {
        foreach ($values as $id => $value) {
            \TlaPhp\op('cache_put', $id, ['value' => \TlaPhp\freeze($value)], $lifetime === 0 ? null : $lifetime);
        }
        return true;
    }
}
class FilesystemAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(string $namespace = '', int $defaultLifetime = 0, ?string $directory = null, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    public function prune(): bool { return true; }
}
class ApcuAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(string $namespace = '', int $defaultLifetime = 0, ?string $version = null, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    /** The system cache asks: what it keeps there is no state here. */
    public static function isSupported(): bool { return false; }
}
/** What createConnection() gives: nothing is sent through it but by the pools here. */
final class Connection_ {}
class RedisAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(mixed $redis, string $namespace = '', int $defaultLifetime = 0, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    public static function createConnection(string $dsn, array $options = []): object { return new Connection_(); }
}
class MemcachedAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(mixed $client, string $namespace = '', int $defaultLifetime = 0, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    public static function isSupported(): bool { return true; }
    public static function createConnection(array|string $servers, array $options = []): object { return new Connection_(); }
}
class PdoAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(mixed $connOrDsn, string $namespace = '', int $defaultLifetime = 0, array $options = [], mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    public function prune(): bool { return true; }
}
class DoctrineDbalAdapter extends AbstractAdapter
{
    use SharedStore;
    const IS_SHARED = true;
    public function __construct(mixed $connOrDsn, string $namespace = '', int $defaultLifetime = 0, array $options = [], mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
    public function prune(): bool { return true; }
}
}

namespace Symfony\Component\Clock {
interface ClockInterface extends \Psr\Clock\ClockInterface { const MODELLED_BY = Clock::class; public function sleep(float|int $seconds): void; public function withTimeZone(\DateTimeZone|string $timezone): static; }
final class Clock implements ClockInterface
{
    private static ?ClockInterface $globalClock = null;
    private ?\Psr\Clock\ClockInterface $clock;
    private ?\DateTimeZone $timezone;
    public function __construct(?\Psr\Clock\ClockInterface $clock = null, ?\DateTimeZone $timezone = null) { [$this->clock, $this->timezone] = [$clock, $timezone]; }
    public static function get(): ClockInterface { return self::$globalClock ??= new NativeClock(); }
    public static function set(\Psr\Clock\ClockInterface $clock): void { self::$globalClock = $clock instanceof ClockInterface ? $clock : new self($clock); }
    public function now(): DatePoint
    {
        $now = ($this->clock ?? self::get())->now();
        $now = $now instanceof DatePoint ? $now : DatePoint::createFromInterface($now);
        return $this->timezone === null ? $now : $now->setTimezone($this->timezone);
    }
    public function sleep(float|int $seconds): void
    {
        $clock = $this->clock ?? self::get();
        ($clock instanceof ClockInterface ? $clock : new NativeClock())->sleep($seconds);
    }
    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        $clone = clone $this;
        $clone->timezone = is_string($timezone) ? new \DateTimeZone($timezone) : $timezone;
        return $clone;
    }
}
final class NativeClock implements ClockInterface
{
    private \DateTimeZone $timezone;
    public function __construct(\DateTimeZone|string|null $timezone = null) { $timezone ??= 'UTC'; $this->timezone = is_string($timezone) ? new \DateTimeZone($timezone) : $timezone; }
    public function now(): DatePoint { return DatePoint::createFromInterface((new \DateTimeImmutable('now'))->setTimezone($this->timezone)); }
    public function getTimezone(): \DateTimeZone { return $this->timezone; }
    public function sleep(float|int $seconds): void { \TlaPhp\op('sleep', (int) $seconds); }
    public function withTimeZone(\DateTimeZone|string $timezone): static { return new static($timezone); }
}
final class DatePoint extends \DateTimeImmutable
{
    public function __construct(string $datetime = 'now', ?\DateTimeZone $timezone = null)
    {
        if (!Clock::get() instanceof NativeClock) {
            \TlaPhp\unsupported('A DatePoint of a clock given to Clock::set() is not modelled');
        }
        parent::__construct($datetime, $timezone);
    }
    public function getMicrosecond(): int { return (int) $this->format('u'); }
    public function setMicrosecond(int $microsecond): static { return $this->setTime((int) $this->format('H'), (int) $this->format('i'), (int) $this->format('s'), $microsecond); }
    public static function createFromInterface(\DateTimeInterface $object): static { return new static($object->format('Y-m-d\TH:i:s.uP')); }
    public static function createFromFormat(string $format, string $datetime, ?\DateTimeZone $timezone = null): static { return parent::createFromFormat($format, $datetime, $timezone) ?: throw new \DateMalformedStringException('Invalid date string or format.'); }
}
trait ClockAwareTrait { protected function now(): DatePoint { return (new Clock())->now(); } }
}
