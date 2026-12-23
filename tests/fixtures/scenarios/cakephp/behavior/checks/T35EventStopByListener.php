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

/** A listener that stops the event and returns false; one that returns a value. */
#[Scenario]
class T35EventStopByListener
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
        $stop = function ($event, $entity) {
            if ($entity->title === 'stopped') {
                $event->stopPropagation();
                $event->setResult(false);
            }
        };
        \Cake\Event\EventManager::instance()->on('Model.beforeSave', $stop);
        $e = $articles->newEntity(['title' => 'stopped']);
        $this->same(false, $articles->save($e), 'a listener stops the save');
        $this->same(0, $articles->find()->count(), 'nothing written');
        \Cake\Event\EventManager::instance()->on('Model.beforeSave', function ($event, $entity) {
            if ($entity->title === 'returns-false') {
                return false;
            }
        });
        $e = $articles->newEntity(['title' => 'returns-false']);
        $this->same(false, $articles->save($e), 'a listener that returns false stops the event');
        $this->same(0, $articles->find()->count(), 'nothing written either');
        $e = $articles->newEntity(['title' => 'fine']);
        $this->same(true, $articles->save($e) === $e, 'others are saved');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
