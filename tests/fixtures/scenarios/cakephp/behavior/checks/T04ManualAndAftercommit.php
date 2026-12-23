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

/** begin/commit/rollback by hand, without savepoints, and afterCommit(). */
#[Scenario]
class T04ManualAndAftercommit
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
        $db = ConnectionManager::get('default');
        $count = fn () => (int) $db->execute('SELECT COUNT(*) FROM products')->fetchColumn(0);

        $this->same([false, false], [$db->commit(), $db->rollback()], 'nothing is open');
        $db->begin();
        $db->begin();
        $db->insert('products', ['name' => 'inner']);
        $this->same(true, $db->commit(), 'commit of the inner level');
        $this->same(true, $db->inTransaction(), 'still open');
        $this->same(true, $db->rollback(), 'rollback of the outer');
        $this->same([0, false], [$count(), $db->inTransaction()], 'the inner commit committed nothing');
        // rollback of an inner level without savepoints
        $db->begin();
        $db->begin();
        $db->insert('products', ['name' => 'x']);
        $this->same(true, $db->rollback(false), 'inner rollback');
        $this->throws(\Cake\Database\Exception\NestedTransactionRollbackException::class, fn () => $db->commit(), 'the outer cannot commit');
        $this->same(true, $db->inTransaction(), 'the exception leaves it open');
        $this->same(true, $db->rollback(), 'so one rolls back');
        $this->same([0, false], [$count(), $db->inTransaction()], 'clean');
        // afterCommit
        $log = [];
        $db->afterCommit(function () use (&$log) { $log[] = 'outside'; });
        $this->same(['outside'], $log, 'outside a transaction it runs at once');
        $db->begin();
        $db->afterCommit(function () use (&$log) { $log[] = 'committed'; });
        $this->same(['outside'], $log, 'waits');
        $db->commit();
        $this->same(['outside', 'committed'], $log, 'runs after the commit');
        $db->begin();
        $db->afterCommit(function () use (&$log) { $log[] = 'rolled back'; });
        $db->rollback();
        $this->same(['outside', 'committed'], $log, 'dropped on rollback');
        $db->begin();
        $db->begin();
        $db->afterCommit(function () use (&$log) { $log[] = 'inner'; });
        $db->commit();
        $this->same(['outside', 'committed'], $log, 'an inner commit does not run it');
        $db->commit();
        $this->same(['outside', 'committed', 'inner'], $log, 'the outer one does');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
