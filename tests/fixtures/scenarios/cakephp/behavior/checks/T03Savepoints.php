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

/** With savepoints an inner rollback undoes only the inner part. */
#[Scenario]
class T03Savepoints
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

        $this->same(true, $db->enableSavePoints(true)->isSavePointsEnabled(), 'enabled');
        $this->same('done', $db->transactional(function () use ($db) {
            $db->insert('products', ['name' => 'outer']);
            $inner = $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'inner']); return false; });
            $db->insert('products', ['name' => 'after']);

            return $inner === false ? 'done' : 'wrong';
        }), 'the outer goes on');
        $this->same(['outer', 'after'], array_column($db->execute('SELECT name FROM products ORDER BY id')->fetchAll('assoc'), 'name'), 'only the inner part is gone');
        // inner throws and the outer catches it: the outer commits
        $this->same('swallowed', $db->transactional(function () use ($db) {
            try {
                $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'lost']); throw new \RuntimeException('x'); });
            } catch (\RuntimeException) {
            }

            return 'swallowed';
        }), 'inner throws, outer swallows');
        $this->same(2, $count(), 'the inner row is gone, the committed ones stay');
        // begin / commit / rollback by hand
        $db->begin();
        $db->begin();
        $db->insert('products', ['name' => 'two']);
        $this->same(true, $db->rollback(), 'rollback of the inner level');
        $this->same(true, $db->inTransaction(), 'the outer is open');
        $this->same(true, $db->commit(), 'commit of the outer');
        $this->same([2, false], [$count(), $db->inTransaction()], 'nothing of the inner');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
