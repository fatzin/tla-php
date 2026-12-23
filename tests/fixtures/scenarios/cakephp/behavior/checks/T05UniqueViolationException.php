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

/** What a unique violation looks like to the application code. */
#[Scenario]
class T05UniqueViolationException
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
        $db->insert('customers', ['email' => 'ana@example.com']);
        $error = $this->throws(\PDOException::class, fn () => $db->insert('customers', ['email' => 'ana@example.com']), 'a PDOException');
        $this->same(\Cake\Database\Exception\QueryException::class, $error::class, 'its class');
        $this->same(23000, $error->getCode(), 'getCode() is an int');
        $this->same(true, $error->getPrevious() instanceof \PDOException, 'the PDOException is the previous one');
        $this->same(['23000', 1062], [$error->getPrevious()?->errorInfo[0] ?? null, $error->getPrevious()?->errorInfo[1] ?? null], 'errorInfo of the previous');
        $this->same(null, $error->errorInfo, 'errorInfo of the wrapper is not filled');
        $this->same(true, str_contains($error->getMessage(), 'Duplicate entry'), 'the message of MySQL');
        $this->same(true, str_contains($error->getMessage(), '1062'), 'its number');
        $this->same(false, $db->inTransaction(), 'nothing is open');
        // inside a transaction: thrown, and the transaction is still open
        $db->begin();
        $this->throws(\PDOException::class, fn () => $db->insert('customers', ['email' => 'ana@example.com']), 'inside a transaction too');
        $this->same(true, $db->inTransaction(), 'still open');
        $db->insert('customers', ['email' => 'bob@example.com']);
        $db->commit();
        $this->same(2, (int) $db->execute('SELECT COUNT(*) FROM customers')->fetchColumn(0), 'the statement alone was undone');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
