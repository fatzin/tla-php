<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Illuminate\Redis\Limiters\ConcurrencyLimiter (Redis::funnel($name)->limit($maxLocks)).
 * Laravel 13.x commit 09afe3a, src/Illuminate/Redis/Limiters/ConcurrencyLimiter.php.
 *
 *  - The Redis keys name1..nameN -> $held[slot] (1 = the key exists).  Expiry and release by id are left out:
 *    only the number of slots matters here.
 *  - acquire(): L86-98 builds the KEYS with  array_map(fn ($i) => $prefix.$i, range(1, $this->maxLocks))  (L88-92)
 *    and the Lua script of L112-118 takes the first slot whose MGET value is nil:
 *        for index, value in pairs(redis.call('mget', unpack(KEYS))) do if not value then set; return end end
 */
final class RedisFunnelModelFrom1
{
    /** @var array<int, int> */
    private array $held = [];

    public function __construct(#[Range(1, 2)] private readonly int $maxLocks)
    {
    }

    public function acquire(): bool
    {
        // L90-92: $slots = array_map(..., range(1, $this->maxLocks));   (PHP's range(1, 0) is [1, 0], range(1, -1) is [1, 0, -1])
        foreach (range(1, $this->maxLocks) as $slot) {
            // Lua L113-117: if not value then redis.call('set', KEYS[index], ...); return ARGV[1]..index
            if (!isset($this->held[$slot])) {
                $this->held[$slot] = 1;

                return true;
            }
        }

        return false;
    }

    /** @param int<0, 2> $slot  Redis ConcurrencyLimiter::release() L129-132 (the compare-and-delete Lua script of L142-151) */
    public function release(int $slot): void
    {
        unset($this->held[$slot]);
    }

    /**
     * Contract: "The allowed number of concurrent tasks" (Redis/Limiters/ConcurrencyLimiter.php:29, @param $maxLocks);
     * Cache/Limiters/ConcurrencyLimiterBuilder.php:112 "The maximum number of entities that can hold the lock at the same time".
     */
    #[Invariant]
    public function neverMoreThanTheLimit(): bool
    {
        return count($this->held) <= $this->maxLocks;
    }
}
