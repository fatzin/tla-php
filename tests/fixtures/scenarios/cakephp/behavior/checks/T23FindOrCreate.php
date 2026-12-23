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

/** findOrCreate(). */
#[Scenario]
class T23FindOrCreate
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
        $a = $products->findOrCreate(['name' => 'Chair']);
        $this->same([1, 'Chair', false], [$a->id, $a->name, $a->isNew()], 'created');
        $b = $products->findOrCreate(['name' => 'Chair']);
        $this->same([1, 1], [$b->id, $products->find()->count()], 'found, not created twice');
        $c = $products->findOrCreate(['name' => 'Table'], function ($entity) { $entity->stock = 4; });
        $this->same([2, 4], [$c->id, $products->get(2)->stock], 'the callback sets more fields');
        $d = $products->findOrCreate(['name' => 'Table'], function ($entity) { $entity->stock = 99; });
        $this->same(4, $d->stock, 'the callback does not run for a row that exists');
        $e = $products->findOrCreate(['name' => 'Sofa', 'stock >' => 3], fn ($entity) => $entity->set('stock', 5));
        $this->same(['Sofa', 5], [$e->name, $e->stock], 'a condition with an operator is not a value');
        $this->same(3, $products->find()->count(), 'three products');
        // inside a failing transaction
        $db = $products->getConnection();
        $db->transactional(function () use ($products) { $products->findOrCreate(['name' => 'Rolled']); return false; });
        $this->same(false, $products->exists(['name' => 'Rolled']), 'rolled back with the transaction');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
