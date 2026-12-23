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

/** Shapes of the errors of rules, and which rule runs when. */
#[Scenario]
class T14RuleErrors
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
        $customers = $this->fetchTable('Customers');
        $orders = $this->fetchTable('Orders');
        $customers->saveOrFail($customers->newEntity(['email' => 'ana@example.com']));
        $e = $articles->newEntity(['title' => 'spam']);
        $this->same(false, $articles->save($e), 'application rule fails');
        $this->same(['title' => ['notSpam' => 'No spam']], $e->getErrors(), 'a named rule: keyed by its name');
        $e = $articles->newEntity(['title' => 'nocreate']);
        $this->same(false, $articles->save($e), 'create rule');
        $this->same(['title' => ['noCreate' => 'Not on create']], $e->getErrors(), 'error of a create rule');
        $ok = $articles->saveOrFail($articles->newEntity(['title' => 'noupdate']));
        $this->same(false, $ok->isNew(), 'the update rule is not for create');
        $ok->title = 'x';
        $articles->saveOrFail($ok);
        $ok->title = 'noupdate';
        $this->same(false, $articles->save($ok), 'update rule');
        $this->same(['title' => ['noUpdate' => 'Not on update']], $ok->getErrors(), 'error of an update rule');
        $del = $articles->saveOrFail($articles->newEntity(['title' => 'nodelete']));
        $this->same(false, $articles->delete($del), 'delete rule stops the delete');
        $this->same(['title' => ['noDelete' => 'Not on delete']], $del->getErrors(), 'error of a delete rule');
        $this->same(1, $articles->find()->where(['title' => 'nodelete'])->count(), 'still there');
        // built-in rules
        $dup = $customers->newEntity(['email' => 'ana@example.com']);
        $customers->save($dup);
        $this->same(['email' => ['_isUnique' => 'This value is already in use']], $dup->getErrors(), 'isUnique');
        $o = $orders->newEntity(['customer_id' => 99]);
        $orders->save($o);
        $this->same(['customer_id' => ['_existsIn' => 'This value does not exist']], $o->getErrors(), 'existsIn');
        // update: existsIn looks only at a field that changed
        $order = $orders->saveOrFail($orders->newEntity(['customer_id' => 1]));
        $order->status = 'paid';
        $this->same(true, $orders->save($order) === $order, 'update without touching customer_id');
        $order->customer_id = 55;
        $this->same(false, $orders->save($order), 'update with a customer that does not exist');
        // isUnique on update
        $bob = $customers->saveOrFail($customers->newEntity(['email' => 'bob@example.com']));
        $bob->email = 'ana@example.com';
        $this->same(false, $customers->save($bob), 'update to an address that is taken');
        $bob->setError('email', [], true);
        $bob->email = 'bob@example.com';
        $bob->setDirty('email', true);
        $this->same(true, $customers->save($bob) === $bob, 'update to its own address');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
