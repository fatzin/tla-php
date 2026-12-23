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

/** Shapes of conditions that applications write. */
#[Scenario]
class T25WhereShapes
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
        $products->saveManyOrFail($products->newEntities([['name' => 'Lamp', 'stock' => 5], ['name' => 'Desk', 'stock' => 0], ['name' => 'Sofa', 'stock' => 2]]));
        $names = fn ($q) => $q->orderBy('Products.id')->all()->extract('name')->toList();
        $this->same(['Desk'], $names($products->find()->where(['stock' => 0])), 'zero is a value, not null');
        $this->same(['Lamp', 'Sofa'], $names($products->find()->where(['stock !=' => 0])), 'not equal');
        $this->same(['Lamp', 'Sofa'], $names($products->find()->where(['stock <>' => 0])), 'not equal, the other way');
        $this->same(['Lamp', 'Desk'], $names($products->find()->where(['name IN' => ['Lamp', 'Desk']])), 'IN');
        $this->same(['Sofa'], $names($products->find()->where(['name NOT IN' => ['Lamp', 'Desk']])), 'NOT IN');
        $this->same(['Lamp', 'Sofa'], $names($products->find()->where(['OR' => [['name' => 'Lamp'], ['name' => 'Sofa']]])), 'OR');
        $this->same(['Desk'], $names($products->find()->where(['NOT' => ['OR' => [['name' => 'Lamp'], ['name' => 'Sofa']]]])), 'NOT of an OR');
        $this->same(['Lamp'], $names($products->find()->where(['stock >' => 1])->where(['stock <' => 6])->where(['name LIKE' => '%am%'])), 'chained where() are ANDed');
        $this->same(['Lamp', 'Desk', 'Sofa'], $names($products->find()->where(['name IS NOT' => null])), 'IS NOT null');
        $this->same([], $names($products->find()->where(['name IS' => null])), 'IS null');
        $this->same(['Sofa'], $names($products->find()->where(fn ($exp) => $exp->between('stock', 1, 3))), 'between');
        $this->same(['Lamp', 'Sofa'], $names($products->find()->where(['stock >' => 0])->whereNotNull('name')), 'whereNotNull');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
