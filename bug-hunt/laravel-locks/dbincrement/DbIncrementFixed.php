<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Illuminate\Cache\DatabaseStore (one key): get() via many(), putMany() via upsert, increment().
 * Laravel 13.x commit 09afe3a, src/Illuminate/Cache/DatabaseStore.php.
 *
 *  - SQL row of the `cache` table -> ($row exists, $value, $expiration); currentTime() -> $now moved by tick().
 *  - Method bodies keep each branch; the original line is quoted.
 *  - $incrementedExpiredRow is a ghost.
 */
final class DbIncrementFixed
{
    private int $now = 0;
    private bool $row = false;
    private int $value = 0;
    private int $expiration = 0;
    private bool $incrementedExpiredRow = false;

    public function tick(): void
    {
        if ($this->now < 3) {
            $this->now++;
        }
    }

    /**
     * DatabaseStore::put() -> putMany(): $expiration = $this->getTime() + $seconds; upsert(..., 'key')   (L143-158)
     *
     * @param int<0, 3> $value
     * @param int<1, 2> $seconds
     */
    public function put(int $value, int $seconds): void
    {
        $this->row = true;
        $this->value = $value;
        $this->expiration = $this->now + $seconds;
    }

    /**
     * DatabaseStore::get() -> many():  rows with `expiration > $currentTime` are live (L107-109), the others are
     * deleted by forgetManyIfExpired() (`where expiration <= getTime()`, L412-426) and read as null.
     */
    public function get(): ?int
    {
        if (!$this->row) {
            return null;
        }

        if ($this->expiration > $this->now) {
            return $this->value;
        }

        $this->row = false;

        return null;
    }

    /**
     * DatabaseStore::incrementOrDecrement(), L226-262 (the transaction/lockForUpdate only make it atomic; one thread here).
     * null stands for `false`.
     *
     * @param int<1, 2> $by
     */
    public function increment(int $by): ?int
    {
        // L231-232: $cache = $this->table()->where('key', $prefixed)->lockForUpdate()->first();   -- no `expiration` condition
        // L237:     if (is_null($cache)) { return false; }
        // FIX (not in the original): `->where('expiration', '>', $this->getTime())` in the query, as touch() has
        if (!$this->row || !($this->expiration > $this->now)) {
            return null;
        }

        // ghost: the row is past its expiration (many() and touch() would not see it)
        if (!($this->expiration > $this->now)) {
            $this->incrementedExpiredRow = true;
        }

        // L243-261: $current = unserialize($cache->value); $new = $current + $value;
        //           update(['value' => serialize($new)]); return $new;     (expiration is not touched)
        $this->value = $this->value + $by;

        return $this->value;
    }

    /**
     * Contract: an expired item is a missing item.  DatabaseStore::get() (L107-109) and touch() (L350,
     * `where expiration > now`) treat it so; ArrayStore::increment() (L120 get() first) and RedisStore (the key is gone)
     * too.  increment() of a missing key returns false (L237-239).
     */
    #[Invariant]
    public function incrementNeverUsesAnExpiredRow(): bool
    {
        return !$this->incrementedExpiredRow;
    }

    /** Keeps the search finite: values grow without bound otherwise. */
    #[Constraint]
    public function valueIsSmall(): bool
    {
        return $this->value <= 6;
    }
}
