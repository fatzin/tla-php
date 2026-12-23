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

/** The `fields` option of newEntity()/patchEntity() and validation of what is left out. */
#[Scenario]
class T47MarshalFieldsOption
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
        $c = $customers->newEntity(['email' => 'a@example.com', 'active' => false], ['fields' => ['email']]);
        $this->same(['a@example.com', null], [$c->email, $c->active], 'only the fields listed');
        $saved = $customers->saveOrFail($c);
        $p = $customers->patchEntity($saved, ['email' => 'b@example.com', 'active' => false], ['fields' => ['active']]);
        $this->same(['a@example.com', false, ['active']], [$p->email, $p->active, $p->getDirty()], 'patch with fields');
        $p2 = $customers->patchEntity($customers->get(1), ['email' => 'a@example.com']);
        $this->same([], $p2->getDirty(), 'patching the same value changes nothing');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
