<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Cache::memo()->add($key, $value, $ttl): Repository::add() over a MemoizedStore.
 * Laravel 13.x commit 09afe3a.
 *
 *  - CacheManager.php:90-96: memo() = new Repository(new MemoizedStore($driver, $this->store($driver)))
 *  - MemoizedStore.php has NO add() method (the whole class: get, many, put, putMany, increment, decrement,
 *    forever, lock, restoreLock, flushLocks, hasSeparateLockStore, touch, tags, forget, flush, flushTagged,
 *    getPrefix, prefix), and no __call.
 *  - Repository::add() (Repository.php:511-543): `if (method_exists($this->store, 'add')) return $this->store->add(...)`
 *    is skipped, so it runs the fallback `if (is_null($this->get($key))) { return $this->put($key, $value, $seconds); }`
 *    where get() is MemoizedStore::get() (MemoizedStore.php:49-58), i.e. it reads the per-request memo first.
 *
 * Reductions: one key; values 1..2; the underlying store (e.g. Redis) is $stored; the memo ($this->cache of
 * MemoizedStore) is ($memoized, $memo). "Another request" is a public method that writes $stored without
 * touching this memo, as a second PHP process would. $addedOverExisting is a ghost.
 */
final class MemoAdd
{
    private ?int $stored = null;
    private bool $memoized = false;
    private ?int $memo = null;
    private bool $addedOverExisting = false;

    /** Another PHP process stores the key in the real store (e.g. its own Cache::add() succeeded). */
    public function otherProcessAdds(#[Range(1, 2)] int $value): void
    {
        if ($this->stored === null) {
            $this->stored = $value;
        }
    }

    /** MemoizedStore::get(), MemoizedStore.php:49-58 */
    private function memoizedGet(): ?int
    {
        // L53: if (array_key_exists($prefixedKey, $this->cache)) { return $this->cache[$prefixedKey]; }
        if ($this->memoized) {
            return $this->memo;
        }

        // L57: return $this->cache[$prefixedKey] = $this->repository->get($key);
        $this->memo = $this->stored;
        $this->memoized = true;

        return $this->memo;
    }

    /** Cache::memo()->get($key) */
    public function get(): ?int
    {
        return $this->memoizedGet();
    }

    /**
     * Repository::add() with a store that has no add():  Repository.php:537-541
     *
     * @param int<1, 2> $value
     */
    public function add(int $value): bool
    {
        // L537: if (is_null($this->get($key)))
        if ($this->memoizedGet() === null) {
            // L538: return $this->put($key, $value, $seconds);  -> MemoizedStore::put(), L112-114:
            //       unset($this->cache[$this->prefix($key)]); return $this->repository->put($key, $value, $seconds);
            $this->memoized = false;
            $this->memo = null;

            // ghost: the underlying store already had the key, a real store->add() would have returned false
            if ($this->stored !== null) {
                $this->addedOverExisting = true;
            }
            $this->stored = $value;

            return true;
        }

        // L541: return false;
        return false;
    }

    /**
     * Contract of add(): "Store an item in the cache if the key does not exist" (Repository.php:503-510,
     * Contracts\Cache\Repository::add) -- it must not replace a value that exists in the store.
     */
    #[Invariant]
    public function addNeverReplacesAValue(): bool
    {
        return !$this->addedOverExisting;
    }
}
