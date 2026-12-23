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

/** The errors API of an entity. */
#[Scenario]
class T44EntityErrorsApi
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
        $a = new \App\Model\Entity\Article(['title' => 'x']);
        $a->setError('title', 'one');
        $a->setError('title', 'two');
        $this->same(['title' => ['two']], $a->getErrors(), 'setError replaces by default');
        $a->setError('title', ['three'], false);
        $this->same(['three'], $a->getError('title'), 'with overwrite false the keys merge: index 0 is replaced');
        $a->setError('title', 'four');
        $this->same(['four'], $a->getError('title'), 'a string goes to index 0 as well');
        $a->setError('title', [], true);
        $this->same([[], false], [$a->getError('title'), $a->hasErrors()], 'an empty overwrite clears, and then there are no errors');
        $a->setErrors(['title' => ['a'], 'views' => ['b']]);
        $this->same(['title', 'views'], array_keys($a->getErrors()), 'setErrors');
        $this->same([['a'], []], [$a->getError('title'), $a->getError('nothing')], 'getError of unknown');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
