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

/** saveMany(): one bad entity undoes all; what is returned. */
#[Scenario]
class T39SaveMany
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
        $list = $customers->newEntities([['email' => 'a@example.com'], ['email' => 'b@example.com']]);
        $result = $customers->saveMany($list);
        $this->same(true, $result === $list, 'success: the entities');
        $this->same([1, 2], [$list[0]->id, $list[1]->id], 'with ids');
        $bad = $customers->newEntities([['email' => 'c@example.com'], ['email' => 'a@example.com'], ['email' => 'd@example.com']]);
        $this->same(false, $customers->saveMany($bad), 'a bad one: false');
        $this->same(2, $customers->find()->count(), 'the first one was rolled back too');
        $this->same([true, true], [$bad[0]->isNew(), $bad[2]->isNew()], 'entities of a failed batch');
        $this->same(true, $bad[1]->hasErrors(), 'the bad one has its errors');
        $this->throws(\Cake\ORM\Exception\PersistenceFailedException::class, fn () => $customers->saveManyOrFail($bad), 'saveManyOrFail');
        $this->same(2, $customers->find()->count(), 'nothing was written');
        $this->same(false, $customers->getConnection()->inTransaction(), 'no transaction is left');
        $ok = $customers->newEntities([['email' => 'e@example.com']]);
        $this->same(true, $customers->saveMany($ok, ['atomic' => false]) === $ok, 'atomic false');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
