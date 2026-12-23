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

/** saveOrFail(): the exception and its message. */
#[Scenario]
class T42PersistenceFailed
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
        $customers->saveOrFail($customers->newEntity(['email' => 'ana@example.com']));
        $dup = $customers->newEntity(['email' => 'ana@example.com']);
        $error = $this->throws(\Cake\ORM\Exception\PersistenceFailedException::class, fn () => $customers->saveOrFail($dup), 'saveOrFail');
        $this->same(true, $error->getEntity() === $dup, 'getEntity');
        $this->same('Entity save failure. Found the following errors (email._isUnique: "This value is already in use").', $error->getMessage(), 'message with the errors');
        $bad = $customers->newEntity(['email' => 'nope']);
        $error = $this->throws(\Cake\ORM\Exception\PersistenceFailedException::class, fn () => $customers->saveOrFail($bad), 'saveOrFail of invalid input');
        $this->same(true, str_contains($error->getMessage(), 'email'), 'the field is in the message');
        $this->same(0, $error->getCode(), 'code');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
