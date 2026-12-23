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

/** The patterns of an application that counts: a claim that "wins" when one row was changed. */
#[Scenario]
class T21CounterClaims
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
        $products->saveOrFail($products->newEntity(['name' => 'Lamp', 'stock' => 1]));
        $take = fn () => $products->updateAll(['stock = stock - 1'], ['id' => 1, 'stock >' => 0]);
        $this->same([1, 0, 0], [$take(), $take(), $take()], 'only the first one gets the last unit');
        $this->same(0, $products->get(1)->stock, 'the stock');
        // a claim that sets a column to a value another request may have set already
        $products->saveOrFail($products->newEntity(['name' => 'Desk', 'stock' => 0]));
        $claim = fn (int $id, int $by) => $products->updateAll(['stock' => $by], ['id' => $id, 'stock' => 0]);
        $this->same(1, $claim(2, 7), 'the first claim');
        $this->same(0, $claim(2, 7), 'a second claim of the same');
        $this->same(0, $products->updateAll(['stock' => 7], ['id' => 2]), 'a "claim" to the value the row has: 0 changed');
        // save() of an entity with a stale value writes without noticing
        $stale = $products->get(2);
        $products->updateAll(['stock' => 1], ['id' => 2]);
        $stale->stock = 1;
        $stale->setDirty('stock', true);
        $this->same(true, $products->save($stale) === $stale, 'writing the value that is there: still a success');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
