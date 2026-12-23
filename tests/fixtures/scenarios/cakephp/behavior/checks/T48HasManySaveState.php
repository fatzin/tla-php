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

/** The state of the entities after a save with associations. */
#[Scenario]
class T48HasManySaveState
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
        $customers = $this->fetchTable('Customers');
        $orders = $this->fetchTable('Orders');
        $customers->saveOrFail($customers->newEntity(['email' => 'a@example.com']));
        $this->fetchTable('Products')->saveOrFail($this->fetchTable('Products')->newEntity(['name' => 'Lamp', 'stock' => 5]));
        $order = $orders->newEntity(['customer_id' => 1, 'order_items' => [['product_id' => 1, 'quantity' => 2], ['product_id' => 1, 'quantity' => 1]]]);
        $this->same([true, true], [$order->order_items[0]->isNew(), $order->isDirty('order_items')], 'before');
        $orders->saveOrFail($order);
        $items = $order->order_items;
        $this->same([[1, 1], [1, 2], [false, false], false], [[$items[0]->order_id, $items[0]->id], [$items[1]->order_id, $items[1]->id], [$items[0]->isNew(), $items[1]->isNew()], $order->isDirty('order_items')], 'children have ids and keys, nothing is dirty');
        $this->same([1, 2], [$orders->find()->count(), $orders->OrderItems->find()->count()], 'rows');
        $this->same('OrderItems', $items[0]->getSource(), 'source of a child');
        // saving the parent again with nothing changed: no query for children
        $this->same(true, $orders->save($order) === $order, 'a second save');
        $this->same(2, $orders->OrderItems->find()->count(), 'no duplicates');
        // a child that fails
        $bad = $orders->newEntity(['customer_id' => 1, 'order_items' => [['product_id' => 1, 'quantity' => 1], ['product_id' => 99, 'quantity' => 1]]]);
        $this->throws(\PDOException::class, fn () => $orders->save($bad), 'a foreign key of a child that does not exist');
        $this->same([1, 2, false], [$orders->find()->count(), $orders->OrderItems->find()->count(), $customers->getConnection()->inTransaction()], 'the parent was rolled back too');
        $this->same([true, 2], [$bad->isNew(), $bad->id], 'and is still new, but keeps the id it was given');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
