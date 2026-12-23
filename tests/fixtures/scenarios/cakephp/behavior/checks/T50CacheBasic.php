<?php

namespace Behavior\Checks;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Cache::write/read/add/delete and what they return. */
#[Scenario]
class T50CacheBasic
{
    use LocatorAwareTrait;

    // BEGIN HELPERS
    private function show(mixed $value): string
    {
        if (is_object($value)) {
            return 'object ' . $value::class;
        }
        if (is_array($value)) {
            $shown = [];
            foreach ($value as $key => $one) {
                $shown[$key] = is_object($one) ? 'object ' . $one::class : (is_array($one) ? $this->show($one) : $one);
            }

            return var_export($shown, true);
        }

        return var_export($value, true);
    }

    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . $this->show($expected) . ' expected, got ' . $this->show($actual));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            if (!($error instanceof $class)) {
                throw new \Error("{$what}: expected {$class}, got " . $error::class . ': ' . $error->getMessage());
            }

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }
    // END HELPERS

    #[Process]
    public function run(): void
    {
        $this->same(true, Cache::write('k', 'v'), 'write returns true');
        $this->same('v', Cache::read('k'), 'read');
        $this->same(null, Cache::read('missing'), 'a missing key is null');
        $this->same(false, Cache::add('k', 'other'), 'add of a key that exists');
        $this->same(true, Cache::add('fresh', 'x'), 'add of a new key');
        $this->same(['a' => [1, 2]], (function () { Cache::write('arr', ['a' => [1, 2]]); return Cache::read('arr'); })(), 'arrays come back');
        Cache::write('f', false);
        $this->same(false, Cache::read('f'), 'false is kept');
        Cache::write('zero', 0);
        $this->same(0, Cache::read('zero'), 'zero is kept');
        $this->same(true, Cache::delete('k'), 'delete returns true');
        $this->same(null, Cache::read('k'), 'deleted');
        $this->same(false, Cache::delete('k'), 'delete of a missing key');
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        $this->same([1, 1, 1], [Cache::remember('n', $compute), Cache::remember('n', $compute), $calls], 'remember computes once');
        $this->same(false, Cache::remember('no', fn () => false), 'remember of false');
        $this->same(false, Cache::read('no'), 'false was kept by remember');
        $other = 0;
        $this->same(5, Cache::remember('n2', fn () => 5, 'counter'), 'another config');
        $this->same(null, Cache::read('n2'), 'is not in the default one');
        $this->same(5, Cache::read('n2', 'counter'), 'but in its own');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
