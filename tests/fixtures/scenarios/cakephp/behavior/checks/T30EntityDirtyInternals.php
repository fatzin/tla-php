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

/** The dirty/original bookkeeping of entities, away from the database. */
#[Scenario]
class T30EntityDirtyInternals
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
        $a = new \App\Model\Entity\Article(['title' => 'one', 'views' => 1]);
        $this->same(true, $a->isNew(), 'a new entity is new');
        $this->same(['title', 'views'], $a->getDirty(), 'fields set in the constructor are dirty');
        $a->clean();
        $this->same([[], false], [$a->getDirty(), $a->isDirty()], 'clean');
        $a->title = 'one';
        $this->same(false, $a->isDirty('title'), 'same scalar: not dirty');
        $a->title = 'two';
        $this->same([true, 'one'], [$a->isDirty('title'), $a->getOriginal('title')], 'changed');
        $a->title = 'one';
        $this->same(true, $a->isDirty('title'), 'set back to the original: stays dirty');
        $a->clean();
        $a->meta = ['k' => 1];
        $a->clean();
        $a->meta = ['k' => 1];
        $this->same(true, $a->isDirty('meta'), 'an array equal to the old one is dirty');
        $a->clean();
        $d1 = new \Cake\I18n\DateTime('2026-01-01 00:00:00');
        $a->published_at = $d1;
        $a->clean();
        $a->published_at = new \Cake\I18n\DateTime('2026-01-01 00:00:00');
        $this->same(false, $a->isDirty('published_at'), 'an equal date object is not dirty');
        $a->published_at = new \Cake\I18n\DateTime('2026-01-01 00:00:01');
        $this->same(true, $a->isDirty('published_at'), 'a different one is');
        $a->setDirty('views', false);
        $this->same(false, $a->isDirty('views'), 'setDirty false');
        $this->same([null, true, false], [$a->get('nothing'), $a->has('title'), $a->has('nothing')], 'get/has of unknown');
        $a->unset('title');
        $this->same([false, null], [$a->has('title'), $a->title], 'unset');
        $this->same([false, null], [isset($a->nothing), $a->nothing], 'isset of unknown');
        $this->same(['views' => 1, 'title' => null], $a->extract(['views', 'title']), 'extract');
        $a->set('body', '');
        $this->same([true, false], [$a->has('body'), $a->hasValue('body')], 'has() true, hasValue() false for an empty string');
        $this->same(true, $a->hasValue('views'), 'hasValue of a number');
        $b = new \App\Model\Entity\Article(['title' => '  padded  ']);
        $this->same('padded', $b->title, 'setter on construct');
        $b->clean();
        $b->title = '  padded ';
        $this->same(true, $b->isDirty('title'), 'the comparison is made on the raw value, before the setter');
        $b->setNew(true);
        $this->same(['title'], $b->getDirty(), 'setNew(true) marks every field dirty');
        $this->same([null, 'TWO'], [(new \App\Model\Entity\Article())->title_upper === '' ? null : 'x', (new \App\Model\Entity\Article(['title' => 'two']))->title_upper], 'accessor of a computed field');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
