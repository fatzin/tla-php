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

/** Ordering, limiting and counting. */
#[Scenario]
class T26OrderLimitPageCount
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
        $products = $this->fetchTable('Products');
        $products->saveManyOrFail($products->newEntities([['name' => 'C', 'stock' => 1], ['name' => 'A', 'stock' => 2], ['name' => 'B', 'stock' => 2], ['name' => 'D', 'stock' => 3]]));
        $names = fn ($q) => $q->all()->extract('name')->toList();
        $this->same(['A', 'B', 'C', 'D'], $names($products->find()->orderBy('name')), 'default direction is ascending');
        $this->same(['D', 'C', 'B', 'A'], $names($products->find()->orderBy(['name' => 'desc'])), 'lowercase direction');
        $this->same(['D', 'A', 'B', 'C'], $names($products->find()->orderBy(['stock' => 'DESC', 'name' => 'ASC'])), 'two columns');
        $this->same(['D', 'C', 'B', 'A'], $names($products->find()->orderByDesc('name')), 'orderByDesc');
        $this->same(['B', 'C'], $names($products->find()->orderBy('name')->limit(2)->offset(1)), 'limit and offset');
        $this->same(['C', 'D'], $names($products->find()->orderBy('name')->limit(2)->page(2)), 'page 2 of 2');
        $this->same(4, $products->find()->limit(2)->count(), 'count() ignores limit');
        $this->same(4, $products->find()->orderBy('name')->count(), 'count() with an order');
        $this->same([1 => 'C', 2 => 'A', 3 => 'B', 4 => 'D'], $products->find('list')->toArray(), 'list uses the display field (name)');
        $this->same([1 => 1, 2 => 2], $products->find('list', keyField: 'id', valueField: 'stock')->limit(2)->toArray(), 'list with fields');
        $this->same([1 => ['C'], 2 => ['A', 'B'], 3 => ['D']], array_map(fn ($c) => array_values($c), $products->find('list', keyField: 'id', valueField: 'name', groupField: 'stock')->orderBy('stock')->toArray()), 'list grouped') ;
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
