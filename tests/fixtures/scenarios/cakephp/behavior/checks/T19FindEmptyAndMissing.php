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

/** find(), get() and aggregates with nothing there. */
#[Scenario]
class T19FindEmptyAndMissing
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
        $this->same(null, $products->find()->first(), 'first() of nothing');
        $this->same(null, $products->find()->disableHydration()->first(), 'first() of nothing, as array');
        $this->same(0, $products->find()->count(), 'count of nothing');
        $this->same([true, []], [$products->find()->all()->isEmpty(), $products->find()->all()->toList()], 'all() of nothing');
        $this->same([], $products->find('list')->toArray(), 'list of nothing');
        $this->same(false, $products->exists(['id' => 1]), 'exists');
        $query = $products->find();
        $sum = $query->select(['total' => $query->func()->sum('stock'), 'biggest' => $query->func()->max('stock'), 'n' => $query->func()->count('*')])->first();
        $this->same([null, null, 0], [$sum->total, $sum->biggest, (int) $sum->n], 'aggregates of nothing: null, null, 0');
        $error = $this->throws(\Cake\Datasource\Exception\RecordNotFoundException::class, fn () => $products->get(9), 'get() of a missing row');
        $this->same('Record not found in table `products`.', $error->getMessage(), 'its message');
        $this->throws(\Cake\Datasource\Exception\RecordNotFoundException::class, fn () => $products->find()->firstOrFail(), 'firstOrFail');
        $this->throws(\Cake\Datasource\Exception\InvalidPrimaryKeyException::class, fn () => $products->get(null), 'get(null)');
        $this->throws(\InvalidArgumentException::class, fn () => $products->get('abc'), 'get() of a string that is not a number');
        $products->saveOrFail($products->newEntity(['name' => 'Lamp', 'stock' => 1]));
        $this->same('Lamp', $products->get('1')->name, 'get() of the string "1"');
        $this->same(1, $products->get(1.0)->id, 'get() of 1.0');
        $error = $this->throws(\Cake\Database\Exception\DatabaseException::class, fn () => $products->find()->where(['id IN' => []])->all(), 'an empty IN is an error when the query runs');
        $this->same(true, $products->find()->where(['id IN' => []]) instanceof \Cake\ORM\Query\SelectQuery, 'building the query does not throw');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
