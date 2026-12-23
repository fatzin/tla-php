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

/** Connection::execute() with placeholders and fetch modes. */
#[Scenario]
class T40ExecuteForms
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
        $db->insert('customers', ['email' => 'a@example.com', 'credit' => 5]);
        $db->insert('customers', ['email' => 'b@example.com', 'credit' => 7]);
        $this->same([['email' => 'a@example.com']], $db->execute('SELECT email FROM customers WHERE credit = :c', ['c' => 5])->fetchAll('assoc'), 'named placeholder');
        $this->same([['b@example.com']], $db->execute('SELECT email FROM customers WHERE credit = ?', [7])->fetchAll('num'), 'positional placeholder');
        $this->same(['email' => 'a@example.com'], $db->execute('SELECT email FROM customers ORDER BY id')->fetch('assoc'), 'fetch assoc');
        $this->same(false, $db->execute('SELECT email FROM customers WHERE id = 99')->fetch('assoc'), 'fetch of nothing is false');
        $this->same([], $db->execute('SELECT email FROM customers WHERE id = 99')->fetchAll('assoc'), 'fetchAll of nothing');
        $this->same(2, $db->execute('SELECT * FROM customers')->rowCount(), 'rowCount of a select');
        $this->same(['a@example.com', 'b@example.com'], array_column($db->execute('SELECT email FROM customers ORDER BY id')->fetchAll('assoc'), 'email'), 'rows');
        $this->same('2', (string) $db->execute('SELECT COUNT(*) FROM customers')->fetchColumn(0), 'fetchColumn');
        $this->same(false, $db->execute('SELECT email FROM customers WHERE id = 99')->fetchColumn(0), 'fetchColumn of nothing');
        $st = $db->insert('customers', ['email' => 'c@example.com']);
        $this->same(3, (int) $st->lastInsertId('customers', 'id'), 'lastInsertId');
        $this->same('0', (string) $db->execute('SELECT credit FROM customers WHERE id = 3')->fetchColumn(0), 'default of the migration');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
