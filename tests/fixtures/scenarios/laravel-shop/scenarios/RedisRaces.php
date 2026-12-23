<?php

namespace Scenarios;

use Illuminate\Support\Facades\Redis;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** BUG: a seat is looked up in a set, and added in another step: both buyers get it. */
#[Scenario]
class SeatBySetLookup
{
    #[Process(times: 2)]
    public function buy(): void
    {
        if (!Redis::sismember('taken', 'A1')) {
            Redis::sadd('taken', 'A1');
            Model::record('got', 'A1');
        }
    }

    #[AtEnd]
    public function oneBuyer(): bool
    {
        return count(Model::recorded('got')) === 1;
    }
}

/** ok: SADD says whether it added. */
#[Scenario]
class SeatBySetAdd
{
    #[Process(times: 2)]
    public function buy(): void
    {
        if (Redis::sadd('taken', 'A1') === 1) {
            Model::record('got', 'A1');
        }
    }

    #[AtEnd]
    public function oneBuyer(): bool
    {
        return count(Model::recorded('got')) === 1;
    }
}

/** BUG: the count is read from a field of a hash and written back. */
#[Scenario]
class VisitsReadAndWrite
{
    #[Process(times: 2)]
    public function visit(): void
    {
        $visits = (int) Redis::hget('stats', 'visits');
        Redis::hset('stats', 'visits', $visits + 1);
    }

    #[AtEnd]
    public function bothCounted(): bool
    {
        return (int) Redis::hget('stats', 'visits') === 2;
    }
}

/** ok: HINCRBY is one step. */
#[Scenario]
class VisitsByIncrement
{
    #[Process(times: 2)]
    public function visit(): void
    {
        Redis::hincrby('stats', 'visits', 1);
    }

    #[AtEnd]
    public function bothCounted(): bool
    {
        return (int) Redis::hget('stats', 'visits') === 2;
    }
}

/** ok: two consumers take each item of a list once. */
#[Scenario]
class ListConsumed
{
    public function setUp(): void
    {
        Redis::rpush('jobs', 'a', 'b', 'c');
    }

    #[Process(times: 2)]
    public function consume(): void
    {
        while (($job = Redis::lpop('jobs')) !== null) {
            Model::record('done', $job);
        }
    }

    #[AtEnd]
    public function eachOnce(): bool
    {
        $done = Model::recorded('done');
        sort($done);

        return $done === ['a', 'b', 'c'];
    }
}

/** BUG: the length of the list is checked and the item is pushed in another step: the list grows past its limit. */
#[Scenario]
class ListCapped
{
    #[Process(times: 2)]
    public function push(): void
    {
        if (Redis::llen('recent') < 1) {
            Redis::lpush('recent', 'item');
        }
    }

    #[AtEnd]
    public function neverMore(): bool
    {
        return Redis::llen('recent') <= 1;
    }
}

/** BUG: a sliding window of a sorted set is counted and then added to: both requests are let in at the limit. */
#[Scenario]
class WindowLimit
{
    #[Process(times: 2)]
    public function request(): void
    {
        $now = time();
        Redis::zremrangebyscore('hits', '-inf', $now - 60);
        if (Redis::zcard('hits') < 1) {
            Redis::zadd('hits', $now, \TlaPhp\token());
            Model::record('let in');
        }
    }

    #[AtEnd]
    public function limitKept(): bool
    {
        return count(Model::recorded('let in')) <= 1;
    }
}

/** ok: the transaction does the count and the add in one step. */
#[Scenario]
class TransactionCounts
{
    #[Process(times: 2)]
    public function request(): void
    {
        [$count] = Redis::transaction(fn ($tx) => $tx->hincrby('stats', 'n', 1));
        if ($count === 1) {
            Model::record('first');
        }
    }

    #[AtEnd]
    public function oneFirst(): bool
    {
        return count(Model::recorded('first')) === 1;
    }
}
