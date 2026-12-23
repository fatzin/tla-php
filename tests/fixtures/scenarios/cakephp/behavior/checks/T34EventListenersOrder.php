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

/** A listener on the global manager and the method of the table: who runs first. */
#[Scenario]
class T34EventListenersOrder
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
        $articles = $this->fetchTable('Articles');
        \Cake\Event\EventManager::instance()->on('Model.beforeSave', function ($event, $entity, $options) {
            Model::record('events', 'global beforeSave');
        });
        \Cake\Event\EventManager::instance()->on('Model.afterSave', function ($event, $entity, $options) {
            Model::record('events', 'global afterSave');
        });
        $articles->saveOrFail($articles->newEntity(['title' => 'x']));
        $this->same(['beforeRules:create', 'afterRules:pass:create', 'global beforeSave', 'beforeSave:new:title,created,modified', 'global afterSave', 'afterSave:new:title,created,modified,id:in', 'afterSaveCommit:out'], Model::recorded('events'), 'the global listener comes first at equal priority');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
