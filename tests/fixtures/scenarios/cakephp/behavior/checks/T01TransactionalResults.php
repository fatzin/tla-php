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

/** Connection::transactional(): what it returns and what it does with the data, by what the callback returns or throws. */
#[Scenario]
class T01TransactionalResults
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
        $products = $this->fetchTable('Products');
        $count = fn () => (int) $db->execute('SELECT COUNT(*) FROM products')->fetchColumn(0);

        $this->same('x', $db->transactional(fn () => 'x'), 'returns the callback result');
        $this->same(null, $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'A']); }), 'null is a success');
        $this->same(1, $count(), 'null committed');
        $this->same(0, $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'B']); return 0; }), '0 is a success');
        $this->same('', $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'C']); return ''; }), 'empty string is a success');
        $this->same([], $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'D']); return []; }), 'empty array is a success');
        $this->same(4, $count(), 'all four committed');
        $this->same(false, $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'E']); return false; }), 'false rolls back and is returned');
        $this->same(4, $count(), 'false rolled back');
        $this->same(true, $db->transactional(fn ($connection) => $connection === $db), 'the callback gets the connection');
        $error = $this->throws(\RuntimeException::class, fn () => $db->transactional(function () use ($db) { $db->insert('products', ['name' => 'F']); throw new \RuntimeException('no'); }), 'an exception is rethrown');
        $this->same('no', $error->getMessage(), 'the same exception');
        $this->same([4, false], [$count(), $db->inTransaction()], 'rolled back, nothing left open');
        $this->throws(\Error::class, fn () => $db->transactional(function () { throw new \Error('an Error'); }), 'Errors too');
        $this->same(false, $db->inTransaction(), 'and nothing is open');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
