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

/** Nested transactional() without savepoints: an inner failure cannot be undone alone. */
#[Scenario]
class T02NestedWithoutSavepoints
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

        // inner returns false, outer returns true: the outer cannot commit
        $this->throws(\Cake\Database\Exception\NestedTransactionRollbackException::class, fn () => $db->transactional(function () use ($db) {
            $db->insert('products', ['name' => 'outer']);
            $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'inner']); return false; });

            return true;
        }), 'inner false, outer true');
        $this->same([0, false], [$count(), $db->inTransaction()], 'everything is undone');
        // inner returns false and the outer passes it on: plain false, no exception
        $this->same(false, $db->transactional(function () use ($db) {
            $db->insert('products', ['name' => 'outer']);

            return $db->transactional(fn () => false);
        }), 'the outer returns the false of the inner');
        $this->same(0, $count(), 'undone');
        // inner throws, outer catches and carries on
        $this->throws(\Cake\Database\Exception\NestedTransactionRollbackException::class, fn () => $db->transactional(function () use ($db) {
            try {
                $db->transactional(function () { throw new \RuntimeException('inner'); });
            } catch (\RuntimeException) {
            }

            return 'carried on';
        }), 'inner throws, outer swallows');
        $this->same([0, false], [$count(), $db->inTransaction()], 'and nothing is left');
        // the exception is reported once; the next transaction is clean
        $this->same('ok', $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'fine']); return 'ok'; }), 'a later transaction works');
        $this->same(1, $count(), 'and commits');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
