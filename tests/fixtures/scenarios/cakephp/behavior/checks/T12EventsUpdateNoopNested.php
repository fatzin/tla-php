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

/** Events of an update, of a save with nothing to write, and of a save inside another transaction. */
#[Scenario]
class T12EventsUpdateNoopNested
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
        $db = $articles->getConnection();
        $a = $articles->saveOrFail($articles->newEntity(['title' => 'one']));
        $events = fn () => Model::recorded('events');
        $this->same(['beforeRules:create', 'afterRules:pass:create', 'beforeSave:new:title,created,modified', 'afterSave:new:title,created,modified,id:in', 'afterSaveCommit:out'], $events(), 'the first save');
        // nothing dirty: no events at all
        $n = count($events());
        $articles->save($a);
        $this->same($n, count($events()), 'a save of a clean entity sends no event');
        // update
        Model::passTime(60);
        Model::record('events', 'update');
        $a->title = 'two';
        $articles->save($a);
        $this->same(['update', 'beforeRules:update', 'afterRules:pass:update', 'beforeSave:old:title,modified', 'afterSave:old:title,modified:in', 'afterSaveCommit:out'], array_slice($events(), $n), 'an update');
        $this->same('2026-01-01 00:01:00', $a->modified->toDateTimeString(), 'modified moved');
        $this->same('2026-01-01 00:00:00', $a->created->toDateTimeString(), 'created did not');
        $n = count($events());
        // inside a transaction: afterSaveCommit never comes
        Model::passTime(60);
        $db->transactional(function () use ($articles, $a) {
            $a->title = 'three';
            $articles->save($a);
        });
        $this->same(['beforeRules:update', 'afterRules:pass:update', 'beforeSave:old:title,modified', 'afterSave:old:title,modified:in'], array_slice($events(), $n), 'in an outer transaction: no afterSaveCommit, not even later');
        $n = count($events());
        // atomic false outside a transaction
        Model::passTime(60);
        $a->title = 'four';
        $articles->save($a, ['atomic' => false]);
        $this->same(['beforeRules:update', 'afterRules:pass:update', 'beforeSave:old:title,modified', 'afterSave:old:title,modified:out', 'afterSaveCommit:out'], array_slice($events(), $n), 'atomic false: afterSave is outside any transaction');
        $n = count($events());
        // checkRules false: no rule events
        Model::passTime(60);
        $a->title = 'five';
        $articles->save($a, ['checkRules' => false]);
        $this->same(['beforeSave:old:title,modified', 'afterSave:old:title,modified:in', 'afterSaveCommit:out'], array_slice($events(), $n), 'checkRules false skips both rule events');
        // a failed rule: no beforeSave
        $n = count($events());
        $a->title = 'spam';
        $this->same(false, $articles->save($a), 'rule fails');
        $this->same(['beforeRules:update', 'afterRules:fail:update'], array_slice($events(), $n), 'afterRules says it failed, no beforeSave');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
