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
class T60CollectionGrouping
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
        $this->same(['x' => [1, 3], 'y' => [2]], array_map(fn ($rows) => array_column($rows, 'id'), $c->groupBy('g')->toArray()), 'groupBy');
        $this->same([1, 2, 3], array_keys($c->indexBy('id')->toArray()), 'indexBy');
        $this->same(['x' => 2, 'y' => 1], $c->countBy('g')->toArray(), 'countBy');
        $this->same([1 => 'b', 2 => 'a', 3 => 'c'], $c->combine('id', 'n')->toArray(), 'combine');
        $this->same(['x' => [1 => 'b', 3 => 'c'], 'y' => [2 => 'a']], $c->combine('id', 'n', 'g')->toArray(), 'combine with a group');
        $this->same([8, 5, 3], $c->sortBy('v')->extract('v')->toList(), 'sortBy is descending by default');
        $this->same([3, 5, 8], $c->sortBy('v', SORT_ASC)->extract('v')->toList(), 'ascending');
        $this->same(['b', 'a', 'c'], $c->sortBy('n')->extract('n')->toList(), 'sortBy a string column with the default SORT_NUMERIC: all equal, the order stays');
        $this->same([[['a' => ['b' => 1]]], [1]], [(new Collection([['a' => ['b' => 1]]]))->toList(), (new Collection([['a' => ['b' => 1]]]))->extract('a.b')->toList()], 'extract with a path');
        $this->same([6, 'abc'], [(new Collection([1, 2, 3]))->reduce(fn ($carry, $i) => $carry + $i, 0), (new Collection(['a', 'b', 'c']))->reduce(fn ($carry, $i) => $carry . $i, '')], 'reduce');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
