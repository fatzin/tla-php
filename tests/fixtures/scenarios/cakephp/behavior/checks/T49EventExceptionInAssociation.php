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

/** An exception in afterSave comes after the children were saved: everything is undone. */
#[Scenario]
class T49EventExceptionInAssociation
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
        $a = $articles->newEntity(['title' => 'boom-after', 'comments' => [['body' => 'one'], ['body' => 'two']]]);
        $this->throws(\RuntimeException::class, fn () => $articles->save($a), 'afterSave throws');
        $this->same([0, 0], [$articles->find()->count(), $this->fetchTable('Comments')->find()->count()], 'parent and children are rolled back');
        $this->same(['beforeRules:create', 'afterRules:pass:create', 'beforeSave:new:title,comments,created,modified', 'afterSave:new:title,comments,created,modified,id:in'], Model::recorded('events'), 'events up to the failure');
        $this->same(false, $articles->getConnection()->inTransaction(), 'closed');
        $this->same([true, false], [$a->isNew(), $a->comments[0]->isNew()], 'the parent is new again? no: the entity is untouched by the rollback; the child was saved before');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
