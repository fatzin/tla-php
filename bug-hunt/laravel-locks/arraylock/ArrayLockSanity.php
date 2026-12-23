<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Illuminate\Cache\ArrayLock (+ the lock slot of ArrayStore::$locks, + Lock::isLocked()).
 * Source: src/Illuminate/Cache/ArrayLock.php and Lock.php, Laravel 13.x commit 09afe3a.
 *
 * Reductions (original -> model):
 *  - The store's `$locks[$name]` array (one lock name) -> three properties:
 *      isset($locks[$name])            -> $exists
 *      $locks[$name]['owner']          -> $storedOwner   (?int, owners are 1 and 2)
 *      $locks[$name]['expiresAt']      -> $expiresAt     (?int; null = never expires)
 *  - Carbon::now() -> $now, an integer clock moved by tick() (the tests use Carbon::setTestNow the same way).
 *  - Carbon::now()->addSeconds($n) -> $now + $n ; $c->isFuture() -> $c > $now (strictly, as Carbon).
 *  - A lock *instance* has its own $this->owner and $this->seconds; here they are parameters
 *    ($owner, $seconds) of each method, so any two instances can call in any order.
 *  - Method bodies are otherwise kept line for line (the original line is quoted next to each part).
 */
final class ArrayLockSanity
{
    private int $now = 0;
    private bool $exists = false;
    private ?int $storedOwner = null;
    private ?int $expiresAt = null;
    /** Ghost: set when release() returned true although the lock had already expired. */
    private bool $releasedAnExpiredLock = false;
    private bool $sawRefresh = false;
    private bool $sawReacquireOfExpired = false;

    /** The clock (a test would call Carbon::setTestNow(...)). */
    public function tick(): void
    {
        if ($this->now < 3) {
            $this->now++;
        }
    }

    /**
     * ArrayLock::acquire(), ArrayLock.php:31-45
     *
     * @param int<1, 2> $owner
     * @param int<0, 2> $seconds
     */
    public function acquire(int $owner, int $seconds): bool
    {
        // L33: $expiration = $this->store->locks[$this->name]['expiresAt'] ?? Carbon::now()->addSecond();
        $expiration = $this->expiresAt ?? $this->now + 1;

        // L35: if ($this->exists() && $expiration->isFuture()) { return false; }
        if ($this->exists && $expiration > $this->now) {
            return false;
        }

        if ($this->exists && !($expiration > $this->now)) {
            $this->sawReacquireOfExpired = true;
        }
        // L39-42: $this->store->locks[$this->name] = ['owner' => $this->owner,
        //         'expiresAt' => $this->seconds === 0 ? null : Carbon::now()->addSeconds($this->seconds)];
        $this->exists = true;
        $this->storedOwner = $owner;
        $this->expiresAt = $seconds === 0 ? null : $this->now + $seconds;

        return true;
    }

    /**
     * ArrayLock::refresh(), ArrayLock.php:63-80
     *
     * @param int<1, 2> $owner
     * @param int<0, 2> $seconds  (the original has `$seconds = null` -> `$this->seconds`; the model passes it explicitly)
     */
    public function refresh(int $owner, int $seconds): bool
    {
        // L65: if (! $this->isOwnedByCurrentProcess()) { return false; }
        if (!$this->isOwnedBy($owner)) {
            return false;
        }

        // L69-73: $expiresAt = $this->store->locks[$this->name]['expiresAt'];
        //         if ($expiresAt && ! $expiresAt->isFuture()) { return false; }
        $expiresAt = $this->expiresAt;
        if ($expiresAt !== null && !($expiresAt > $this->now)) {
            return false;
        }

        // L75-77: $seconds ??= $this->seconds; $this->store->locks[$this->name]['expiresAt'] = $seconds === 0 ? null : Carbon::now()->addSeconds($seconds);
        $this->expiresAt = $seconds === 0 ? null : $this->now + $seconds;
        $this->sawRefresh = true;

        return true;
    }

    /**
     * ArrayLock::release(), ArrayLock.php:87-100
     *
     * @param int<1, 2> $owner
     */
    public function release(int $owner): bool
    {
        // L89: if (! $this->exists()) { return false; }
        if (!$this->exists) {
            return false;
        }

        // L93: if (! $this->isOwnedByCurrentProcess()) { return false; }
        if (!$this->isOwnedBy($owner)) {
            return false;
        }

        // ghost, not in the original: was the lock already past its expiry when release() ran?
        if ($this->expiresAt !== null && $this->expiresAt <= $this->now) {
            $this->releasedAnExpiredLock = true;
        }

        // L97: $this->forceRelease();  -> L123: unset($this->store->locks[$this->name]);
        $this->exists = false;
        $this->storedOwner = null;
        $this->expiresAt = null;

        return true;
    }

    /** ArrayLock::forceRelease(), ArrayLock.php:121-124 */
    public function forceRelease(): void
    {
        $this->exists = false;
        $this->storedOwner = null;
        $this->expiresAt = null;
    }

    /** ArrayLock::getCurrentOwner(), ArrayLock.php:107-114: no look at expiresAt. */
    private function getCurrentOwner(): ?int
    {
        if (!$this->exists) {
            return null;
        }
        // FIX (not in the original): same as DatabaseLock::getCurrentOwner(), `where expiration > now`
        if ($this->expiresAt !== null && !($this->expiresAt > $this->now)) {
            return null;
        }

        return $this->storedOwner;
    }

    /** Lock::isLocked(), Lock.php:165-168 */
    public function isLocked(): bool
    {
        return $this->getCurrentOwner() !== null;
    }

    /**
     * Lock::isOwnedBy(), Lock.php:186-189 (isOwnedByCurrentProcess() passes $this->owner)
     *
     * @param int<1, 2> $owner
     */
    public function isOwnedBy(int $owner): bool
    {
        return $this->getCurrentOwner() === $owner;
    }

    private function expired(): bool
    {
        return $this->exists && $this->expiresAt !== null && $this->expiresAt <= $this->now;
    }

    /**
     * Contract: an expired lock is not locked.
     * Source: tests/Integration/Database/DatabaseLockTest.php::testExpiredLockIsNotLocked (the same test
     * exists for no other driver), CHANGELOG 13.x "Exclude expired locks in DatabaseLock::isLock" (#59948),
     * Redis/Cache/File/Memcached/DynamoDb locks (the key is gone when it expires).
     */
    #[Invariant]
    public function expiredLockIsNotLocked(): bool
    {
        return !($this->expired() && $this->isLocked());
    }

    /**
     * Contract: nobody owns an expired lock (the same drivers; ArrayLock::refresh() already says so:
     * tests/Cache/CacheArrayStoreTest.php::testExpiredLockCannotBeRefreshedByPreviousOwner).
     */
    #[Invariant]
    public function expiredLockIsOwnedByNobody(): bool
    {
        return !($this->expired() && ($this->isOwnedBy(1) || $this->isOwnedBy(2)));
    }

    /** Contract: release() of a lock that is no longer held returns false (Redis Lua script, CacheLock, Memcached, DynamoDb). */
    #[Invariant]
    public function releaseOfExpiredLockFails(): bool
    {
        return !$this->releasedAnExpiredLock;
    }

    #[Invariant]
    public function sanityRefreshNeverHappens(): bool
    {
        return !$this->sawRefresh;
    }

    #[Invariant]
    public function sanityReacquireOfExpiredNeverHappens(): bool
    {
        return !$this->sawReacquireOfExpired;
    }
}
