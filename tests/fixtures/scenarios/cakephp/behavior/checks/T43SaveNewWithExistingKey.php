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

/** A "new" entity with a primary key: save() looks the row up first (checkExisting). */
#[Scenario]
class T43SaveNewWithExistingKey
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
        $notes = $this->fetchTable('Notes');
        $notes->saveOrFail($notes->newEntity(['text' => 'first']));
        $e = $notes->newEntity(['id' => 1, 'text' => 'second']);
        $this->same([true, true], [$e->isNew(), $e->isDirty('id')], 'new, with an id');
        $this->same(true, $notes->save($e) === $e, 'save');
        $this->same([1, 'second', false], [$notes->find()->count(), $notes->get(1)->text, $e->isNew()], 'it was an update');
        $f = $notes->newEntity(['id' => 9, 'text' => 'nine']);
        $notes->saveOrFail($f);
        $this->same([2, 'nine'], [$notes->find()->count(), $notes->get(9)->text], 'an insert with a given id');
        $g = $notes->newEntity(['id' => 9, 'text' => 'again']);
        $this->throws(\PDOException::class, fn () => $notes->saveOrFail($g, ['checkExisting' => false]), 'without the look-up the insert hits the primary key');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
