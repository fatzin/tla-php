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

/** beforeFind runs when the query runs, once per query, also for count(), get() and exists(). */
#[Scenario]
class T33BeforeFindEvent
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
        $notes = $this->fetchTable('Notes');
        $notes->saveManyOrFail($notes->newEntities([['text' => 'shown'], ['text' => 'hidden']]));
        $n = count(Model::recorded('events'));
        $q = $notes->find();
        $this->same(0, count(Model::recorded('events')) - $n, 'building a query sends nothing');
        $this->same(1, $q->count(), 'the listener added a condition');
        $this->same(1, count(Model::recorded('events')) - $n, 'count() ran the event once');
        $q->all();
        $this->same(2, count(Model::recorded('events')) - $n, 'all() on the same query: sent once more');
        $this->same(['shown'], $notes->find()->all()->extract('text')->toList(), 'filtered');
        $this->throws(\Cake\Datasource\Exception\RecordNotFoundException::class, fn () => $notes->get(2), 'get() of a hidden row');
        $this->same(false, $notes->exists(['id' => 2]), 'exists() of a hidden row');
        $this->same(1, $notes->updateAll(['text' => 'changed'], ['id' => 2]), 'updateAll does not run beforeFind');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
