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

/** What updateAll()/deleteAll() and Connection::update() report: rows CHANGED (MySQL's PDO), not rows matched. */
#[Scenario]
class T20UpdateallDeleteallCounts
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
        $products->saveManyOrFail($products->newEntities([['name' => 'Lamp', 'stock' => 3], ['name' => 'Desk', 'stock' => 3]]));
        $this->same(1, $products->updateAll(['stock' => 4], ['name' => 'Lamp']), 'a change');
        $this->same(0, $products->updateAll(['stock' => 4], ['name' => 'Lamp']), 'the same value again: matched but not changed');
        $this->same(2, $products->updateAll(['stock' => 5], ['stock >=' => 3]), 'two changed');
        $this->same(0, $products->updateAll(['stock' => 5], ['id' => 99]), 'no row matches');
        $this->same(1, $products->updateAll(['stock' => 6], ['id' => 1]), 'one');
        $this->same(1, $products->updateAll(['stock = stock + 1'], ['id' => 1]), 'a counter always changes');
        $this->same(0, $products->deleteAll(['id' => 99]), 'deleteAll: nothing matches');
        $this->same(1, $products->deleteAll(['id' => 2]), 'deleteAll: one');
        $db = ConnectionManager::get('default');
        $this->same(1, $db->update('products', ['stock' => 1], ['id' => 1])->rowCount(), 'Connection::update');
        $this->same(0, $db->update('products', ['stock' => 1], ['id' => 1])->rowCount(), 'Connection::update, same value');
        $this->same(0, $db->execute('UPDATE products SET stock = 1 WHERE id = 1')->rowCount(), 'execute(): same value');
        $this->same(1, $db->execute('UPDATE products SET stock = ? WHERE id = ?', [9, 1])->rowCount(), 'execute() with parameters');
        $this->same(1, $db->delete('products', ['id' => 1])->rowCount(), 'Connection::delete');
        $this->same(1, $db->insert('products', ['name' => 'New'])->rowCount(), 'Connection::insert');
        $this->same(1, $products->deleteAll([]), 'deleteAll with no condition deletes everything');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
