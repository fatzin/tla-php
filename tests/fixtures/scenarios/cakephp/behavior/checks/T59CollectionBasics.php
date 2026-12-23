<?php

namespace Behavior\Checks;

use Cake\Cache\Cache;
use Cake\Collection\Collection;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/**  */
#[Scenario]
class T59CollectionBasics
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
        $c = new Collection([['id' => 1, 'n' => 'b', 'g' => 'x', 'v' => 5], ['id' => 2, 'n' => 'a', 'g' => 'y', 'v' => 3], ['id' => 3, 'n' => 'c', 'g' => 'x', 'v' => 8]]);
        $this->same([1, 2, 3], $c->extract('id')->toList(), 'extract');
        $this->same([0 => 1, 2 => 3], $c->filter(fn ($r) => $r['v'] !== 3)->extract('id')->toArray(), 'filter keeps the keys in toArray()');
        $this->same([1, 3], $c->filter(fn ($r) => $r['v'] !== 3)->extract('id')->toList(), 'toList() renumbers');
        $this->same([2], $c->reject(fn ($r) => $r['v'] !== 3)->extract('id')->toList(), 'reject');
        $this->same([8, 'c'], [$c->max('v')['v'], $c->max('v')['n']], 'max returns the item');
        $this->same([3, 'a'], [$c->min('v')['v'], $c->min('v')['n']], 'min returns the item');
        $this->same(16, $c->sumOf('v'), 'sumOf');
        $this->same([true, true, false], [$c->every(fn ($r) => $r['v'] > 2), $c->some(fn ($r) => $r['v'] > 7), $c->every(fn ($r) => $r['v'] > 3)], 'every / some');
        $this->same([true, false], [(new Collection([1, 2, 3]))->contains(2), (new Collection([1, 2, 3]))->contains('2')], 'contains is strict');
        $this->same([null, null, true, 0], [(new Collection([]))->first(), (new Collection([]))->last(), (new Collection([]))->isEmpty(), (new Collection([]))->count()], 'empty');
        $this->same(['a', 'c'], [$c->extract('n')->take(2, 1)->first(), $c->extract('n')->last()], 'take with an offset');
        $this->same(['a', 'b', 'c'], $c->extract('n')->sortBy(fn ($n) => $n, SORT_ASC, SORT_STRING)->toList(), 'sortBy ascending, as strings');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
