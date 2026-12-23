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

/** newEntity() marshals the first level of associations by default; `associated` narrows it. */
#[Scenario]
class T65MarshalAssociatedOption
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
        $orders = $this->fetchTable('Orders');
        $data = ['customer_id' => 1, 'order_items' => [['product_id' => 1, 'quantity' => 2]], 'customer' => ['email' => 'new@example.com']];
        $all = $orders->newEntity($data);
        $this->same([\App\Model\Entity\Customer::class, \Cake\ORM\Entity::class, true], [$all->customer::class, $all->order_items[0]::class, $all->isDirty('order_items')], 'by default both are entities');
        $none = $orders->newEntity($data, ['associated' => []]);
        $this->same(['array', 'array'], [get_debug_type($none->order_items), get_debug_type($none->customer)], 'associated => [] leaves arrays');
        $one = $orders->newEntity($data, ['associated' => ['OrderItems']]);
        $this->same(['array', 'Cake\ORM\Entity'], [get_debug_type($one->customer), get_debug_type($one->order_items[0])], 'only the listed one is marshalled: the other stays an array');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
