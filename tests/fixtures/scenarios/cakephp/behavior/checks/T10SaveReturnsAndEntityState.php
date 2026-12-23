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

/** What save() returns and what is left of the entity, on success, on failure and when nothing changed. */
#[Scenario]
class T10SaveReturnsAndEntityState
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
        $a = $customers->newEntity(['email' => 'a@example.com']);
        $saved = $customers->save($a);
        $this->same(true, $saved === $a, 'save() returns the same entity');
        $this->same([false, false, 1], [$a->isNew(), $a->isDirty(), $a->id], 'clean and not new');
        $this->same([], $a->getDirty(), 'no dirty fields');
        $this->same(true, $customers->save($a) === $a, 'nothing changed: the entity again');
        $a->email = 'a@example.com';
        $this->same(false, $a->isDirty('email'), 'the same value is not dirty');
        $a->email = 'b@example.com';
        $this->same(['email'], $a->getDirty(), 'dirty');
        $this->same('a@example.com', $a->getOriginal('email'), 'original');
        $this->same(true, $customers->save($a) === $a, 'update');
        $this->same(['email' => 'b@example.com'], $customers->get(1)->extract(['email']), 'written');
        $this->same('b@example.com', $a->getOriginal('email'), 'after a save getOriginal gives the current value');
        // failure leaves the entity as it was
        $dup = $customers->newEntity(['email' => 'b@example.com']);
        $this->same(false, $customers->save($dup), 'rule fails: false');
        $this->same([true, true, null, ['email']], [$dup->isNew(), $dup->isDirty('email'), $dup->id, array_keys($dup->getErrors())], 'still new and dirty, with errors');
        $this->same(false, $customers->save($dup), 'a second save: still false (the errors are still there)');
        $dup->setError('email', [], true);
        $dup->email = 'c@example.com';
        $this->same(true, $customers->save($dup) === $dup, 'after the fix');
        $this->same([2, false], [$dup->id, $dup->isNew()], 'saved');
        // patch and save with a field that is not dirty
        $customers->saveOrFail($customers->get(1));
        $this->same(2, $customers->find()->count(), 'nothing changed');
        // setNew(true) makes everything dirty
        $b = $customers->get(2);
        $b->setNew(true);
        $this->same([true, ['id', 'email', 'credit', 'active']], [$b->isDirty(), $b->getDirty()], 'setNew marks all fields dirty');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
