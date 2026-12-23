<?php

namespace Checks;

use Psr\SimpleCache\CacheInterface;
use TlaPhp\Php\Attribute\{Invariant, Values};
use Yiisoft\Cache\Cache;

/** A PSR-16 cache in an array. */
final class Store implements CacheInterface
{
    public array $items = [];
    public function get(string $key, mixed $default = null): mixed { return $this->items[$key] ?? $default; }
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool { $this->items[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->items[$key]); return true; }
    public function clear(): bool { $this->items = []; return true; }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { return []; }
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool { return false; }
    public function deleteMultiple(iterable $keys): bool { return false; }
    public function has(string $key): bool { return isset($this->items[$key]); }
}

/** What a TagDependency does: its data is the version of the tag. */
final class VersionDependency extends \Yiisoft\Cache\Dependency\Dependency
{
    public function __construct(private YiiCacheDependencyCheck $check) {}
    protected function generateDependencyData(\Yiisoft\Cache\CacheInterface $cache): mixed { return $this->check->version; }
}

/** The real Yiisoft\Cache\Cache. The row changes before, during or after the computation of the value. */
final class YiiCacheDependencyCheck
{
    private Store $store;
    private int $row = 1;
    public int $version = 1;
    private bool $wasStale = false;

    public function __construct() { $this->store = new Store(); }

    private function change(): void
    {
        $this->row++;
        $this->version++;
    }

    public function update(): void
    {
        if ($this->row < 3) {
            $this->change();
        }
    }

    public function read(#[Values(false, true)] bool $changesMeanwhile): void
    {
        $before = $this->row;
        // a new process: only the store is shared
        $cache = new Cache($this->store);
        $value = $cache->getOrSet('key', function () use ($changesMeanwhile) {
            $value = $this->row;
            if ($changesMeanwhile && $this->row < 3) {
                $this->change();
            }
            return $value;
        }, null, new VersionDependency($this));
        // a reader may get the value of before a change that happened during its own read, never an older one
        $this->wasStale = $value < $before;
    }

    #[Invariant]
    public function neverServesAValueOfBeforeTheLastChange(): bool { return !$this->wasStale; }
}
