<?php

namespace Scenarios;

use App\Probe\H;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too; what it answers there is in answers.json.

abstract class CacheChecks
{
    #[Process]
    public function run(): void
    {
        $answers = [];
        foreach (['k04e_clear', 'k06_ttl_forms', 'k07_locks', 'k07c_lock_is_locked', 'k08b_rate_limiter_available_in', 'k08c_rate_limiter_reset', 'k10_flexible_and_memo', 'k01_add_with_ttl', 'k02_increment', 'k03_remember', 'k04_basics', 'k04b_put_with_an_array', 'k04c_get_with_an_array', 'k04d_delete_multiple', 'k05_value_types', 'k07b_lock_expiry', 'k08_rate_limiter', 'k09_tags', 'k11_atomic_counter'] as $check) {
            Cache::flush();
            $answers[$check] = $this->{$check}();
        }
        H::answer($answers);
    }

    private function k04e_clear(): array
    {
        Cache::put('k1', 1);

        return ['clear' => Cache::clear(), 'k1' => Cache::get('k1')];
    }

    private function k06_ttl_forms(): array
    {
        $r = [];
        Cache::put('a', 1, now()->addSeconds(2));
        Cache::put('b', 1, new \DateInterval('PT2S'));
        Cache::put('c', 1, now()->subSecond());
        Cache::put('d', 1, 2.9);
        Cache::put('e', 1, '2');
        $r['now'] = [Cache::has('a'), Cache::has('b'), Cache::has('c'), Cache::has('d'), Cache::has('e')];
        sleep(1);
        $r['after 1 s'] = [Cache::has('a'), Cache::has('b'), Cache::has('d'), Cache::has('e')];
        sleep(2);
        $r['after 3 s'] = [Cache::has('a'), Cache::has('b'), Cache::has('d'), Cache::has('e')];

        return $r;
    }

    private function k07_locks(): array
    {
        $r = [];
        $lock = Cache::lock('k', 5);
        $r['get'] = $lock->get();
        $r['get again, same object'] = $lock->get();
        $r['other object'] = Cache::lock('k', 5)->get();
        $r['owned'] = $lock->isOwnedByCurrentProcess();
        $r['other releases'] = Cache::lock('k')->release();
        $r['restored owner releases'] = Cache::restoreLock('k', $lock->owner())->release();
        $r['release twice'] = $lock->release();
        $r['free now'] = Cache::lock('k', 5)->get();
        Cache::lock('k')->forceRelease();
        $r['after forceRelease'] = Cache::lock('k', 5)->get();
        $r['callback value'] = Cache::lock('c')->get(fn () => 'v');
        $r['callback throws'] = H::t(fn () => Cache::lock('c')->get(function () {
            throw new \RuntimeException('x');
        }));
        $r['free again'] = Cache::lock('c')->get();
        $r['callback when held'] = Cache::lock('c')->get(fn () => 'never');
        $r['owner length'] = strlen(Cache::lock('o')->owner());

        return $r;
    }

    private function k07c_lock_is_locked(): array
    {
        $lock = Cache::lock('l', 10);

        return ['before' => $lock->isLocked(), 'got' => $lock->get(), 'after' => $lock->isLocked()];
    }

    private function k08b_rate_limiter_available_in(): array
    {
        RateLimiter::hit('a', 30);
        sleep(5);

        return ['availableIn' => RateLimiter::availableIn('a'), 'retriesLeft' => RateLimiter::retriesLeft('a', 3)];
    }

    private function k08c_rate_limiter_reset(): array
    {
        RateLimiter::hit('a', 30);

        return ['resetAttempts' => RateLimiter::resetAttempts('a'), 'attempts' => RateLimiter::attempts('a')];
    }

    private function k10_flexible_and_memo(): array
    {
        $r = [];
        $r['flexible'] = H::t(fn () => Cache::flexible('f', [5, 10], fn () => 'v'));

        return $r;
    }

    private function k01_add_with_ttl(): array
    {
        $r = [];
        $r['add, ttl 0'] = Cache::add('a', 1, 0);
        $r['get after add with ttl 0'] = Cache::get('a');
        $r['add, negative ttl'] = Cache::add('b', 1, -5);
        $r['get after negative'] = Cache::get('b');
        $r['add, no ttl'] = Cache::add('c', 1);
        $r['add existing'] = Cache::add('c', 2);
        $r['value kept'] = Cache::get('c');
        Cache::add('d', 1, 1);
        sleep(2);
        $r['add after expiry'] = Cache::add('d', 2, 10);
        $r['value after expiry'] = Cache::get('d');
        $r['add with a past date'] = Cache::add('e', 1, now()->subMinute());
        $r['add with an interval'] = Cache::add('f', 1, new \DateInterval('PT1M'));

        return $r;
    }

    private function k02_increment(): array
    {
        $r = [];
        $r['increment missing'] = Cache::increment('n');
        $r['decrement missing'] = Cache::decrement('m');
        $r['get n'] = Cache::get('n');
        $r['increment by 5'] = Cache::increment('n', 5);
        $r['get after increment'] = Cache::get('n');
        $r['put then increment'] = [Cache::put('p', 10), Cache::increment('p', 2), Cache::get('p')];
        Cache::put('t', 10, 2);
        Cache::increment('t');
        sleep(3);
        $r['ttl is kept by increment'] = Cache::get('t');
        Cache::put('e', 7, 1);
        sleep(2);
        $r['increment after expiry'] = Cache::increment('e');
        $r['get after that'] = Cache::get('e');
        $r['increment again'] = Cache::increment('e');
        $r['add 0, increment, ttl'] = [Cache::add('w', 0, 2), Cache::increment('w'), Cache::increment('w')];
        sleep(3);
        $r['after the ttl of add'] = [Cache::get('w'), Cache::increment('w')];

        return $r;
    }

    private function k03_remember(): array
    {
        $r = [];
        $calls = 0;
        foreach ([0, false, '', [], '0'] as $i => $value) {
            Cache::remember("z{$i}", 60, function () use (&$calls, $value) {
                $calls++;

                return $value;
            });
            Cache::remember("z{$i}", 60, function () use (&$calls, $value) {
                $calls++;

                return 'again';
            });
        }
        $r['callbacks run for 5 falsy values, twice each'] = $calls;
        $calls = 0;
        Cache::remember('nul', 60, function () use (&$calls) {
            $calls++;

            return null;
        });
        Cache::remember('nul', 60, function () use (&$calls) {
            $calls++;

            return null;
        });
        $r['null result is not kept'] = $calls;
        $r['rememberForever'] = [Cache::rememberForever('rf', fn () => 'v'), Cache::rememberForever('rf', fn () => 'w')];
        $r['sear'] = Cache::sear('s', fn () => 'v');
        $r['remember ttl closure'] = Cache::remember('tc', fn () => 60, fn () => 'x');
        $r['value is kept after remember'] = Cache::get('z0');
        $r['remember with a throwing callback'] = H::t(fn () => Cache::remember('thr', 60, function () {
            throw new \RuntimeException('x');
        }));
        $r['and nothing stored'] = Cache::has('thr');

        return $r;
    }

    private function k04_basics(): array
    {
        $r = [];
        $r['put returns'] = Cache::put('a', 'x');
        $r['put with ttl returns'] = Cache::put('b', 'x', 60);
        $r['put with ttl 0 returns'] = Cache::put('c', 'x', 0);
        $r['c stored'] = Cache::has('c');
        $r['forever returns'] = Cache::forever('d', 'x');
        $r['forget existing'] = Cache::forget('a');
        $r['forget missing'] = Cache::forget('missing');
        $r['delete'] = Cache::delete('b');
        $r['set'] = Cache::set('s', 1, 60);
        $r['pull'] = [Cache::pull('s'), Cache::pull('s'), Cache::pull('s', 'dflt'), Cache::pull('s', fn () => 'lazy')];
        $r['get with closure default'] = Cache::get('nope', fn () => 'lazy');
        Cache::put('nul', null);
        $r['has a null'] = Cache::has('nul');
        $r['missing'] = Cache::missing('nul');
        Cache::put('k1', 1);
        Cache::put('k2', 2);
        $r['many'] = Cache::many(['k1', 'k2', 'k3']);
        $r['putMany returns'] = Cache::putMany(['m1' => 1, 'm2' => 2], 60);

        return $r;
    }

    private function k04b_put_with_an_array(): array
    {
        return ['put' => H::t(fn () => Cache::put(['p1' => 1, 'p2' => 2], 60)), 'p1' => Cache::get('p1'), 'p2' => Cache::get('p2')];
    }

    private function k04c_get_with_an_array(): array
    {
        Cache::put('k1', 1);

        return ['get with an array' => Cache::get(['k1', 'k3'])];
    }

    private function k04d_delete_multiple(): array
    {
        Cache::put('m1', 1);

        return ['deleteMultiple' => Cache::deleteMultiple(['m1', 'm2']), 'm1' => Cache::get('m1')];
    }

    private function k05_value_types(): array
    {
        $r = [];
        foreach (['int' => 5, 'float' => 1.5, 'true' => true, 'false' => false, 'string' => 'abc', 'numeric string' => '7', 'zero' => 0, 'empty array' => [], 'array' => ['a' => 1, 'b' => [1, 2]], 'big' => 12345678901] as $name => $value) {
            Cache::put("t{$name}", $value, 60);
            $r[$name] = Cache::get("t{$name}");
        }
        $r['date'] = Cache::remember('dt', 60, fn () => Carbon::parse('2026-01-01 10:00:00'))->toDateTimeString();
        $r['date class'] = get_class(Cache::get('dt'));

        return $r;
    }

    private function k07b_lock_expiry(): array
    {
        $r = [];
        $a = Cache::lock('x', 1);
        $a->get();
        sleep(2);
        $r['owned after expiry'] = $a->isOwnedByCurrentProcess();
        $r['other gets it'] = Cache::lock('x', 10)->get();
        $r['old owner releases'] = $a->release();
        $r['still held by the new'] = Cache::lock('x', 10)->get();
        Cache::lock('z')->get();
        sleep(3);
        $r['lock without seconds after 3 s'] = Cache::lock('z')->get();

        return $r;
    }

    private function k08_rate_limiter(): array
    {
        $r = [];
        $r['attempts'] = [RateLimiter::attempt('k1', 2, fn () => 'did'), RateLimiter::attempt('k1', 2, fn () => 'did'), RateLimiter::attempt('k1', 2, fn () => 'did')];
        $r['tooManyAttempts'] = [RateLimiter::tooManyAttempts('k1', 2), RateLimiter::tooManyAttempts('k1', 3)];
        $r['attempts()'] = RateLimiter::attempts('k1');
        $r['remaining'] = RateLimiter::remaining('k1', 5);
        $r['max 0 on a fresh key'] = RateLimiter::tooManyAttempts('fresh', 0);
        $r['attempt with max 0'] = RateLimiter::attempt('zero', 0, fn () => 'ran');
        $r['callback returns false, null, 0'] = [RateLimiter::attempt('f', 5, fn () => false), RateLimiter::attempt('f', 5, fn () => null), RateLimiter::attempt('f', 5, fn () => 0)];
        $r['hits counted for those'] = RateLimiter::attempts('f');
        $r['hit returns'] = [RateLimiter::hit('h'), RateLimiter::hit('h'), RateLimiter::hit('h')];
        $r['increment by 5'] = RateLimiter::increment('i', 60, 5);
        $r['callback that throws'] = H::t(fn () => RateLimiter::attempt('t', 5, function () {
            throw new \RuntimeException('x');
        }));
        $r['hits after throw'] = RateLimiter::attempts('t');
        RateLimiter::hit('d', 1);
        sleep(2);
        $r['after decay: attempts, tooMany'] = [RateLimiter::attempts('d'), RateLimiter::tooManyAttempts('d', 1)];
        RateLimiter::hit('c');
        RateLimiter::clear('c');
        $r['after clear'] = RateLimiter::attempts('c');
        $r['the key in the cache'] = Cache::get('h');

        return $r;
    }

    private function k09_tags(): array
    {
        $r = [];
        $r['put'] = H::t(fn () => Cache::tags(['a', 'b'])->put('x', 1, 60));
        $r['get'] = H::t(fn () => Cache::tags(['a', 'b'])->get('x'));
        $r['one tag does not find it'] = H::t(fn () => Cache::tags(['a'])->get('x'));
        $r['flush one'] = H::t(fn () => Cache::tags(['a'])->flush());
        $r['gone for both'] = H::t(fn () => Cache::tags(['a', 'b'])->get('x'));

        return $r;
    }

    private function k11_atomic_counter(): array
    {
        $r = [];
        $r['add then increment'] = [Cache::add('c', 0, 60), Cache::increment('c'), Cache::increment('c'), Cache::decrement('c', 5)];
        $r['put string number then increment'] = [Cache::put('s', '5'), Cache::increment('s'), Cache::get('s')];

        return $r;
    }
}

#[Scenario]
final class ArrayStore extends CacheChecks
{
    public function boot(): void
    {
        config(['cache.default' => 'array']);
    }
}

#[Scenario]
final class DatabaseStore extends CacheChecks
{
    public function boot(): void
    {
        config(['cache.default' => 'database']);
    }
}

#[Scenario]
final class FileStore extends CacheChecks
{
    public function boot(): void
    {
        config(['cache.default' => 'file']);
    }
}

#[Scenario]
final class RedisStore extends CacheChecks
{
    public function boot(): void
    {
        config(['cache.default' => 'redis']);
    }
}
