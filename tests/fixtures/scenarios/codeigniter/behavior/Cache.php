<?php

namespace Behavior;

use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** The cache with a ttl, its counters and its keys. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class CacheCheck
{
    protected function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    protected function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

#[Scenario]
final class CacheBasic extends CacheCheck
{
    #[Process]
    public function run(): void
    {
        $cache = service('cache');
        $this->same(true, $cache->save('k', 'v', 60), 'save returns true');
        $this->same('v', $cache->get('k'), 'get');
        $this->same(null, $cache->get('missing'), 'a missing key is null');
        $this->same(true, $cache->delete('k'), 'delete returns true');
        $this->same(null, $cache->get('k'), 'deleted');
        $this->same(false, $cache->delete('k'), 'delete of a missing key is false');
        $this->same('v', cache('x') ?? 'v', 'helper with a key');
        $this->same(true, cache()->save('h', 1), 'cache() without a key is the handler');
        $this->same(1, cache('h'), 'cache(key) reads');
        $cache->save('f', false);
        $this->same(false, $cache->get('f'), 'false is stored');
        $cache->save('z', 0);
        $this->same(0, $cache->get('z'), 'zero is stored');
        $cache->save('n', null);
        $this->same(null, $cache->get('n'), 'null reads as null');
        $cache->save('a', ['x' => [1, 2], 'y' => null]);
        $this->same(['x' => [1, 2], 'y' => null], $cache->get('a'), 'arrays');
        Model::record('done');
    }
}

#[Scenario]
final class CacheExpiry extends CacheCheck
{
    #[Process]
    public function run(): void
    {
        $cache = service('cache');
        $cache->save('k', 'v', 60);
        Model::passTime(59);
        $this->same('v', $cache->get('k'), 'before the time is up');
        Model::passTime(2);
        $this->same(null, $cache->get('k'), 'after it');
        $cache->save('forever', 'v', 0);
        Model::passTime(100000);
        $this->same('v', $cache->get('forever'), 'ttl 0 does not expire');
        $cache->save('default', 'v');
        Model::passTime(59);
        $this->same('v', $cache->get('default'), 'the default ttl is 60: still there');
        Model::passTime(2);
        $this->same(null, $cache->get('default'), 'the default ttl is 60: gone');
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        $this->same([1, 1], [$cache->remember('r', 10, $compute), $cache->remember('r', 10, $compute)], 'remember');
        Model::passTime(11);
        $this->same(2, $cache->remember('r', 10, $compute), 'remember computes again when it expired');
        $none = function () use (&$calls) { ++$calls; return null; };
        $cache->remember('nothing', 10, $none);
        $cache->remember('nothing', 10, $none);
        $this->same(4, $calls, 'a null result is computed every time');
        Model::record('done');
    }
}

#[Scenario]
final class CacheCounters extends CacheCheck
{
    #[Process]
    public function run(): void
    {
        $cache = service('cache');
        $this->same(1, $cache->increment('c'), 'increment of a missing key');
        $this->same(6, $cache->increment('c', 5), 'by five');
        $this->same(4, $cache->decrement('c', 2), 'decrement');
        $this->same(4, $cache->get('c'), 'value');
        $cache->save('ttl', 5, 10);
        Model::passTime(8);
        $cache->increment('ttl');
        Model::passTime(3);
        $this->same(6, $cache->get('ttl'), 'increment saves again, so the time starts again');
        $this->same(-2, $cache->decrement('d', 2), 'decrement of a missing key');
        Model::record('done');
    }
}

#[Scenario]
final class CacheIncrementText extends CacheCheck
{
    #[Process]
    public function run(): void
    {
        $cache = service('cache');
        $cache->save('t', 'text');
        $this->same(false, $cache->increment('t'), 'increment of a text');
        Model::record('done');
    }
}

#[Scenario]
final class CacheKeys extends CacheCheck
{
    #[Process]
    public function run(): void
    {
        $cache = service('cache');
        $this->throws(\CodeIgniter\Exceptions\InvalidArgumentException::class, fn () => $cache->save('user:1', 'x'), 'a colon in a key');
        $this->throws(\InvalidArgumentException::class, fn () => $cache->get('a/b'), 'a slash in a key');
        $this->throws(\InvalidArgumentException::class, fn () => $cache->get(''), 'an empty key');
        $this->same(true, $cache->save('user.1_x-y', 'x'), 'dots, dashes and underscores are fine');
        $this->same('x', $cache->get('user.1_x-y'), 'and read');
        Model::record('done');
    }
}
