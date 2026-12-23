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

/** delete(), deleteOrFail(), and what goes with a deleted row. */
#[Scenario]
class T22DeleteSemantics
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
        $articles = $this->fetchTable('Articles');
        $a = $customers->saveOrFail($customers->newEntity(['email' => 'a@example.com']));
        $this->same(true, $customers->delete($a), 'delete');
        $this->same(false, $customers->delete($a), 'deleting a row that is gone: false');
        $this->same(false, $customers->delete($customers->newEntity(['email' => 'new@example.com'])), 'an entity that was never saved: false');
        $error = $this->throws(\Cake\ORM\Exception\PersistenceFailedException::class, fn () => $customers->deleteOrFail($a), 'deleteOrFail');
        $this->same(true, $error->getEntity() === $a, 'the exception carries the entity');
        $this->same(true, str_starts_with($error->getMessage(), 'Entity delete failure.'), 'its message');
        // dependents go with the row, without their events
        $art = $articles->saveOrFail($articles->newEntity(['title' => 'with comments']));
        $comments = $this->fetchTable('Comments');
        $comments->saveManyOrFail($comments->newEntities([['article_id' => $art->id, 'body' => 'one'], ['article_id' => $art->id, 'body' => 'two']]));
        $n = count(Model::recorded('events'));
        $this->same(true, $articles->delete($art), 'delete with dependent comments');
        $this->same(0, $comments->find()->count(), 'the comments are gone');
        $this->same(['beforeRules:delete', 'afterRules:pass:delete', 'beforeDelete', 'afterDelete', 'afterDeleteCommit'], array_slice(Model::recorded('events'), $n), 'events of the article only');
        // the foreign key does the rest
        $c = $customers->saveOrFail($customers->newEntity(['email' => 'b@example.com']));
        $o = $orders->saveOrFail($orders->newEntity(['customer_id' => $c->id]));
        $this->same(true, $customers->delete($c), 'customer with an order');
        $this->same(0, $orders->find()->count(), 'its orders are gone');
        // delete inside a failing transaction
        $d = $customers->saveOrFail($customers->newEntity(['email' => 'd@example.com']));
        $db = $customers->getConnection();
        $this->same(false, $db->transactional(function () use ($customers, $d) {
            $customers->delete($d);

            return false;
        }), 'rolled back');
        $this->same(1, $customers->find()->count(), 'still there');
        $this->same(false, $d->isNew(), 'and the entity is still a saved one');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
