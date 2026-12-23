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

/** Stopping and failing inside the events of save() and delete(). */
#[Scenario]
class T13EventsStopping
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
        $articles = $this->fetchTable('Articles');
        $rows = fn () => (int) $articles->getConnection()->execute('SELECT COUNT(*) FROM articles')->fetchColumn(0);
        $e = $articles->newEntity(['title' => 'stop-null']);
        $this->same(false, $articles->save($e), 'stopped without a result');
        $this->same([0, true], [$rows(), $e->isNew()], 'nothing written, still new');
        $e = $articles->newEntity(['title' => 'stop-false']);
        $this->same(false, $articles->save($e), 'stopped with false');
        $e = $articles->newEntity(['title' => 'stop-entity']);
        $this->same(true, $articles->save($e) === $e, 'stopped with the entity: that is the result');
        $this->same([0, false], [$rows(), $e->isNew()], 'nothing was written, and yet it is marked as saved (not new)');
        $this->same(false, $articles->getConnection()->inTransaction(), 'no transaction is left');
        // the event changes the entity before it is written
        $e = $articles->saveOrFail($articles->newEntity(['title' => 'fix-title']));
        $this->same(['fixed', 'fixed'], [$e->title, $articles->get($e->id)->title], 'a change in beforeSave is written');
        // exceptions
        $this->throws(\RuntimeException::class, fn () => $articles->save($articles->newEntity(['title' => 'boom'])), 'beforeSave throws');
        $this->same([1, false], [$rows(), $articles->getConnection()->inTransaction()], 'nothing written, closed');
        $this->throws(\RuntimeException::class, fn () => $articles->save($articles->newEntity(['title' => 'boom-after'])), 'afterSave throws');
        $this->same([1, false], [$rows(), $articles->getConnection()->inTransaction()], 'the insert was rolled back');
        // delete
        $saved = $articles->saveOrFail($articles->newEntity(['title' => 'stop-delete']));
        $n = count(Model::recorded('events'));
        $this->same(true, $articles->delete($saved), 'stopped with true: delete returns true');
        $this->same(2, $rows(), 'but the row is still there');
        $this->same(['beforeRules:delete', 'afterRules:pass:delete', 'beforeDelete', 'afterDeleteCommit'], array_slice(Model::recorded('events'), $n), 'no afterDelete, but afterDeleteCommit, and the rule events of delete');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
