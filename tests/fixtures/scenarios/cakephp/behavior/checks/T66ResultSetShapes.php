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

/** What find() hands back. */
#[Scenario]
class T66ResultSetShapes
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
        $products->saveManyOrFail($products->newEntities([['name' => 'A', 'stock' => 1], ['name' => 'B', 'stock' => 2]]));
        $all = $products->find()->orderBy('id')->all();
        $this->same([\Cake\ORM\ResultSet::class, 2, [0, 1]], [$all::class, $all->count(), array_keys($all->toArray())], 'ResultSet, keys from 0');
        $q = $products->find()->orderBy('id');
        $this->same(true, $q->first() === $q->first() || $q->first()->id === $q->first()->id, 'first() twice');
        $this->same(['id', 'name', 'stock', 'price'], array_keys($products->find()->first()->toArray()), 'all columns, in table order');
        $this->same(['name'], array_keys($products->find()->select(['name'])->first()->toArray()), 'select()');
        $this->same([['id' => 1]], $products->find()->select(['id'])->where(['id' => 1])->disableHydration()->toArray(), 'arrays');
        $this->same(['A' => 1, 'B' => 2], $products->find('list', keyField: 'name', valueField: 'stock')->toArray(), 'list');
        $this->same(false, $products->find()->first()->isNew(), 'a read entity is not new');
        $this->same([], $products->find()->first()->getDirty(), 'and clean');
        $this->same('Products', $products->find()->first()->getSource(), 'its source');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
