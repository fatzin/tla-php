<?php

namespace Scenarios;

use Illuminate\Support\Facades\Redis;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too, with Predis; what it answers there is in answers/RedisChecks.json.

/** What a Status of Predis comes to as text. */
function plain(mixed $value): mixed
{
    return $value instanceof \Predis\Response\Status ? (string) $value : $value;
}

#[Scenario]
final class RedisHashes
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['hset new field'] = Redis::hset('h', 'a', 1);
        $r['hset the same field'] = Redis::hset('h', 'a', 2);
        $r['hmset several'] = plain(Redis::hmset('h', ['b' => 'x', 'c' => 3]));
        $r['hmset'] = plain(Redis::hmset('h', ['d' => 4]));
        $r['hmset as a list'] = plain(Redis::hmset('h', 'e', 5, 'f', 6));
        $r['hget'] = Redis::hget('h', 'a');
        $r['hget missing'] = Redis::hget('h', 'zzz');
        $r['hget of a key that is not there'] = Redis::hget('nothing', 'a');
        $r['hmget'] = Redis::hmget('h', ['a', 'b', 'zzz']);
        $r['hmget as arguments'] = Redis::hmget('h', 'a', 'zzz');
        $r['hgetall'] = Redis::hgetall('h');
        $r['hgetall of nothing'] = Redis::hgetall('nothing');
        $r['hexists'] = [Redis::hexists('h', 'a'), Redis::hexists('h', 'zzz')];
        $r['hlen'] = Redis::hlen('h');
        $r['hkeys'] = Redis::hkeys('h');
        $r['hvals'] = Redis::hvals('h');
        $r['hincrby'] = [Redis::hincrby('h', 'n', 5), Redis::hincrby('h', 'n', -2), Redis::hincrby('new', 'n', 1)];
        $r['hincrbyfloat'] = [Redis::hincrbyfloat('h', 'f1', 0.1), Redis::hincrbyfloat('h', 'f1', 0.2), Redis::hincrbyfloat('h', 'f1', 1)];
        $r['hsetnx'] = [Redis::hsetnx('h', 'a', 9), Redis::hsetnx('h', 'fresh', 9)];
        $r['hdel'] = [Redis::hdel('h', 'a', 'b', 'zzz'), Redis::hlen('h')];
        $r['hincrby on a field that is text'] = H::m(function () { Redis::hset('t', 'text', 'abc'); return Redis::hincrby('t', 'text', 1); });
        $r['the key goes when the last field goes'] = (function () { Redis::hset('one', 'x', 1); Redis::hdel('one', 'x'); return [Redis::exists('one'), Redis::type('one')]; })();
        H::answer(array_map(plain(...), $r));
    }
}

#[Scenario]
final class RedisLists
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['lpush'] = [Redis::lpush('l', 'a'), Redis::lpush('l', 'b', 'c')];
        $r['rpush'] = [Redis::rpush('l', 'z'), Redis::rpush('l', 'y', 'x')];
        $r['llen'] = Redis::llen('l');
        $r['lrange'] = [Redis::lrange('l', 0, -1), Redis::lrange('l', 1, 2), Redis::lrange('l', -2, -1), Redis::lrange('l', 5, 9), Redis::lrange('nothing', 0, -1)];
        $r['lindex'] = [Redis::lindex('l', 0), Redis::lindex('l', -1), Redis::lindex('l', 99)];
        $r['lset'] = [plain(Redis::lset('l', 0, 'C')), H::m(fn () => Redis::lset('l', 99, 'x'))];
        $r['lpop and rpop'] = [Redis::lpop('l'), Redis::rpop('l')];
        $r['pop with a count'] = [Redis::lpop('l', 2), Redis::rpop('l', 5)];
        $r['pop of an empty list'] = [Redis::lpop('l'), Redis::rpop('l'), Redis::llen('l'), Redis::exists('l')];
        Redis::rpush('m', 'a', 'b', 'a', 'c', 'a');
        $r['lrem'] = [Redis::lrem('m', 2, 'a'), Redis::lrange('m', 0, -1), Redis::lrem('m', -1, 'a'), Redis::lrange('m', 0, -1), Redis::lrem('m', 0, 'zzz')];
        Redis::rpush('t', 1, 2, 3, 4, 5);
        $r['ltrim'] = [plain(Redis::ltrim('t', 1, 3)), Redis::lrange('t', 0, -1)];
        $r['rpoplpush'] = [Redis::rpoplpush('t', 'u'), Redis::rpoplpush('t', 'u'), Redis::lrange('u', 0, -1), Redis::lrange('t', 0, -1), Redis::rpoplpush('nothing', 'u')];
        $r['wrong type'] = H::m(function () { Redis::set('str', 'x'); return Redis::lpush('str', 'a'); });
        H::answer(array_map(plain(...), $r));
    }
}

#[Scenario]
final class RedisSets
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['sadd'] = [Redis::sadd('s', 'a'), Redis::sadd('s', 'a', 'b', 'c'), Redis::sadd('s', ['d', 'e'])];
        $r['scard'] = Redis::scard('s');
        $members = Redis::smembers('s');
        sort($members);
        $r['smembers'] = $members;
        $r['sismember'] = [Redis::sismember('s', 'a'), Redis::sismember('s', 'zzz'), Redis::sismember('nothing', 'a')];
        $r['srem'] = [Redis::srem('s', 'a', 'zzz'), Redis::scard('s')];
        Redis::sadd('x', 1, 2, 3);
        Redis::sadd('y', 2, 3, 4);
        $sorted = function (array $values) { sort($values); return $values; };
        $r['sinter'] = $sorted(Redis::sinter('x', 'y'));
        $r['sunion'] = $sorted(Redis::sunion('x', 'y'));
        $r['sdiff'] = $sorted(Redis::sdiff('x', 'y'));
        $r['spop of one member'] = (function () { Redis::sadd('one', 'only'); return [Redis::spop('one'), Redis::spop('one'), Redis::exists('one')]; })();
        $r['numbers are texts'] = (function () { Redis::sadd('n', 1, 2); $m = Redis::smembers('n'); sort($m); return $m; })();
        $r['wrong type'] = H::m(function () { Redis::hset('hash', 'a', 1); return Redis::sadd('hash', 'a'); });
        H::answer(array_map(plain(...), $r));
    }
}

#[Scenario]
final class RedisSortedSets
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['zadd'] = [Redis::zadd('z', ['a' => 1, 'b' => 2]), Redis::zadd('z', ['a' => 5, 'c' => 3]), Redis::zadd('z', 4, 'd')];
        $r['zcard'] = Redis::zcard('z');
        $r['zscore'] = [Redis::zscore('z', 'a'), Redis::zscore('z', 'nobody'), Redis::zscore('nothing', 'a')];
        $r['zrank'] = [Redis::zrank('z', 'b'), Redis::zrank('z', 'a'), Redis::zrank('z', 'nobody'), Redis::zrevrank('z', 'a')];
        $r['zrange'] = [Redis::zrange('z', 0, -1), Redis::zrange('z', 0, 1), Redis::zrange('z', 0, -1, ['withscores' => true])];
        $r['zrevrange'] = [Redis::zrevrange('z', 0, 1), Redis::zrevrange('z', 0, -1, ['withscores' => true])];
        $r['zrangebyscore'] = [Redis::zrangebyscore('z', 2, 4), Redis::zrangebyscore('z', '(2', '+inf'), Redis::zrangebyscore('z', '-inf', 3, ['limit' => ['offset' => 1, 'count' => 1]]), Redis::zrangebyscore('z', 2, 4, ['withscores' => true])];
        $r['zrevrangebyscore'] = Redis::zrevrangebyscore('z', 4, 2);
        $r['zcount'] = [Redis::zcount('z', 2, 4), Redis::zcount('z', '(2', 4)];
        $r['zincrby'] = [Redis::zincrby('z', 2.5, 'b'), Redis::zincrby('z', 1, 'new')];
        $r['zadd options'] = [Redis::zadd('z', 'NX', ['a' => 100]), Redis::zadd('z', 'XX', ['ghost' => 1]), Redis::zadd('z', 'CH', ['a' => 6]), Redis::zadd('z', 'INCR', 1, 'a')];
        $r['same score, by member'] = (function () { Redis::zadd('same', ['b' => 1, 'a' => 1, 'c' => 1]); return Redis::zrange('same', 0, -1); })();
        $r['zrem'] = [Redis::zrem('z', 'a', 'nobody'), Redis::zcard('z')];
        $r['zremrangebyscore'] = [Redis::zremrangebyscore('z', '-inf', 3), Redis::zrange('z', 0, -1)];
        $r['zpopmin and zpopmax'] = (function () { Redis::zadd('p', ['a' => 1, 'b' => 2, 'c' => 3]); return [Redis::zpopmin('p'), Redis::zpopmax('p'), Redis::zcard('p')]; })();
        $r['a sliding window'] = (function () { for ($i = 1; $i <= 5; $i++) { Redis::zadd('w', $i * 10, "e{$i}"); } Redis::zremrangebyscore('w', '-inf', 25); return Redis::zcard('w'); })();
        $r['wrong type'] = H::m(function () { Redis::set('str', 'x'); return Redis::zadd('str', 1, 'a'); });
        H::answer(array_map(plain(...), $r));
    }
}

#[Scenario]
final class RedisKeysAndTexts
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['mset and mget'] = [plain(Redis::mset(['a' => 1, 'b' => 2])), Redis::mget(['a', 'b', 'nothing'])];
        $r['mset as a list'] = [plain(Redis::mset('c', 3, 'd', 4)), Redis::mget('c', 'd')];
        $r['getset'] = [Redis::getset('a', 10), Redis::get('a'), Redis::getset('fresh', 'x')];
        $r['incrbyfloat'] = [Redis::incrbyfloat('f', 0.1), Redis::incrbyfloat('f', 0.2), Redis::incrbyfloat('f', -0.3)];
        $r['type'] = (function () { Redis::set('s', 1); Redis::hset('h', 'a', 1); Redis::rpush('l', 1); Redis::sadd('st', 1); Redis::zadd('z', 1, 'a'); return array_map(fn ($k) => plain(Redis::type($k)), ['s', 'h', 'l', 'st', 'z', 'nothing']); })();
        $r['keys'] = (function () { $sorted = function ($k) { sort($k); return $k; }; return [$sorted(Redis::keys('*')), $sorted(Redis::keys('h*')), $sorted(Redis::keys('?')), $sorted(Redis::keys('[sz]')), $sorted(Redis::keys('nothing*'))]; })();
        $r['exists and del on structures'] = [Redis::exists('h'), Redis::exists('h', 'l', 'nothing'), Redis::del('h', 'l', 'nothing'), Redis::exists('h')];
        $r['expire on a structure'] = (function () { Redis::hset('e', 'a', 1); $r = [Redis::expire('e', 100), Redis::ttl('e')]; Redis::hset('e', 'b', 2); $r[] = Redis::ttl('e'); Redis::persist('e'); $r[] = Redis::ttl('e'); return $r; })();
        $r['the time of a key goes with the key'] = (function () { Redis::rpush('gone', 1); Redis::expire('gone', 10); Redis::lpop('gone'); Redis::rpush('gone', 2); return Redis::ttl('gone'); })();
        $r['rename'] = [plain(Redis::rename('s', 's2')), Redis::get('s2'), Redis::exists('s'), H::m(fn () => Redis::rename('nothing', 'x'))];
        $r['get of a hash'] = H::m(fn () => Redis::get('z'));
        $r['dbsize'] = Redis::dbsize() > 0;
        $r['flushdb'] = [plain(Redis::flushdb()), Redis::dbsize()];
        H::answer(array_map(plain(...), $r));
    }
}

#[Scenario]
final class RedisBatches
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['pipeline'] = Redis::pipeline(function ($pipe) { $pipe->set('a', 1); $pipe->incr('a'); $pipe->get('a'); $pipe->hset('h', 'f', 'v'); $pipe->hgetall('h'); });
        $r['transaction'] = Redis::transaction(function ($tx) { $tx->set('b', 5); $tx->incrby('b', 2); $tx->get('b'); $tx->rpush('l', 'x', 'y'); $tx->lrange('l', 0, -1); $tx->zadd('z', 1, 'm'); $tx->zscore('z', 'm'); });
        $r['transaction chained'] = Redis::transaction(fn ($tx) => $tx->sadd('s', 'a', 'b')->scard('s')->expire('s', 50)->ttl('s'));
        $r['an empty transaction'] = Redis::transaction(function ($tx) {});
        $r['what a transaction changed'] = [Redis::get('b'), Redis::lrange('l', 0, -1)];
        H::answer(array_map(fn ($one) => is_array($one) ? array_map(plain(...), $one) : plain($one), $r));
    }
}

#[Scenario]
final class RedisLimiters
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $call = fn () => Redis::throttle('api')->allow(2)->every(60)->block(0)->then(fn () => 'in', fn () => 'out');
        $r['throttle: two let in, the third out'] = [$call(), $call(), $call()];
        $r['the window is a hash that goes after twice its time'] = [Redis::hget('api', 'count'), Redis::ttl('api'), Redis::type('api') instanceof \Predis\Response\Status ? (string) Redis::type('api') : Redis::type('api')];
        $r['throttle without a failure callback'] = H::t(fn () => Redis::throttle('api')->allow(2)->every(60)->block(0)->then(fn () => 'in'));
        $r['throttle with another name'] = Redis::throttle('other')->allow(1)->every(60)->block(0)->then(fn () => 'in', fn () => 'out');
        $inside = null;
        $r['funnel: the slot is taken inside the callback'] = Redis::funnel('jobs')->limit(1)->block(0)->then(function () use (&$inside) {
            $inside = Redis::funnel('jobs')->limit(1)->block(0)->then(fn () => 'in', fn () => 'out');

            return 'outer';
        }, fn () => 'out');
        $r['funnel: and the inner one was refused'] = $inside;
        $r['funnel: the slot is free again'] = [Redis::funnel('jobs')->limit(1)->block(0)->then(fn () => 'in', fn () => 'out'), Redis::exists('jobs1')];
        $r['funnel: a callback that throws gives the slot back'] = (function () {
            $thrown = H::t(fn () => Redis::funnel('jobs')->limit(1)->block(0)->then(function () { throw new \RuntimeException('x'); }));

            return [$thrown, Redis::exists('jobs1')];
        })();
        $r['funnel of two slots'] = (function () {
            $out = [];
            Redis::funnel('two')->limit(2)->block(0)->then(function () use (&$out) {
                $out[] = Redis::exists('two1', 'two2');
                $out[] = Redis::funnel('two')->limit(2)->block(0)->then(fn () => Redis::exists('two1', 'two2'), fn () => 'out');
                $out[] = Redis::funnel('two')->limit(2)->block(0)->then(fn () => 'third', fn () => 'out');
            }, fn () => 'out');

            return $out;
        })();
        H::answer(array_map(plain(...), $r));
    }
}
