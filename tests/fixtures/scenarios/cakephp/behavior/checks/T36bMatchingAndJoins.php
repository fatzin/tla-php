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

/** matching() and the joins, with and without a related row. */
#[Scenario]
class T36bMatchingAndJoins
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
        $a = $articles->saveOrFail($articles->newEntity(['title' => 'alone']));
        $author = $this->fetchTable('Authors')->saveOrFail($this->fetchTable('Authors')->newEntity(['name' => 'Ann']));
        $a->author_id = $author->id;
        $articles->saveOrFail($a);
        $m = $articles->find()->matching('Authors')->first();
        $this->same(['Authors'], array_keys($m->_matchingData ?? []), '_matchingData');
        $this->same('Ann', ($m->_matchingData['Authors'] ?? null)?->name, 'its entity');
        $this->same(0, $articles->find()->matching('Authors', fn ($q) => $q->where(['Authors.name' => 'Bob']))->count(), 'matching nothing');
        $other = $articles->saveOrFail($articles->newEntity(['title' => 'no author']));
        $this->same(2, $articles->find()->count(), 'two articles');
        $this->same(1, $articles->find()->innerJoinWith('Authors')->count(), 'innerJoinWith drops the one without author');
        $this->same(2, $articles->find()->leftJoinWith('Authors')->count(), 'leftJoinWith keeps both');
        $this->same(null, $articles->find()->contain('Authors')->where(['Articles.id' => $other->id])->first()->author, 'contain keeps the one without author');
        $this->same([], $this->fetchTable('Authors')->find()->contain('Articles', fn ($q) => $q->where(['Articles.title' => 'zzz']))->first()->articles, 'hasMany filtered to nothing');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
