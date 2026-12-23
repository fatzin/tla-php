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

/** A save that fails in the database, inside a transaction of the application which swallows the exception. */
#[Scenario]
class T45SaveFailureInsideOuterTransaction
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
        $db = $customers->getConnection();
        $customers->saveOrFail($customers->newEntity(['email' => 'ana@example.com']));
        $this->throws(\Cake\Database\Exception\NestedTransactionRollbackException::class, fn () => $db->transactional(function () use ($customers) {
            try {
                $customers->save($customers->newEntity(['email' => 'ana@example.com']), ['checkRules' => false]);
            } catch (\PDOException) {
            }
            $customers->save($customers->newEntity(['email' => 'bob@example.com']));

            return true;
        }), 'the swallowed failure poisons the outer commit');
        $this->same([1, false], [$customers->find()->count(), $db->inTransaction()], 'nothing of the outer transaction is left');
        // with savepoints the same code works
        $db->enableSavePoints(true);
        $this->same(true, $db->transactional(function () use ($customers) {
            try {
                $customers->save($customers->newEntity(['email' => 'ana@example.com']), ['checkRules' => false]);
            } catch (\PDOException) {
            }
            $customers->save($customers->newEntity(['email' => 'bob@example.com']));

            return true;
        }), 'with savepoints the outer commits');
        $this->same(2, $customers->find()->count(), 'and Bob is in');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
