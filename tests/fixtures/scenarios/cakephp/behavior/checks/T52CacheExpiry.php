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

/** A cache configuration with a duration of one second. */
#[Scenario]
class T52CacheExpiry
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
        Cache::setConfig('short', ['className' => 'Array', 'duration' => '+1 seconds']);
        Cache::write('soon', 'here', 'short');
        $this->same('here', Cache::read('soon', 'short'), 'at once');
        sleep(2);
        $this->same(null, Cache::read('soon', 'short'), 'after two seconds it is gone');
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        Cache::remember('r', $compute, 'short');
        sleep(2);
        Cache::remember('r', $compute, 'short');
        $this->same(2, $calls, 'remember computes again after the expiry');
        $this->same(true, Cache::add('soon', 'again', 'short'), 'add after the expiry');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
