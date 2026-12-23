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

/** contain(): what the properties are when nothing is associated; matching; the foreign key. */
#[Scenario]
class T36AssociationsNothingThere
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
        $read = $articles->get($a->id, contain: ['Authors', 'Comments']);
        $this->same([null, [], true, true], [$read->author, $read->comments, $read->has('author'), $read->has('comments')], 'null for belongsTo, [] for hasMany');
        $this->same([false, false], [$read->isDirty('author'), $read->isDirty('comments')], 'not dirty');
        $plain = $articles->get($a->id);
        $this->same([false, false], [$plain->has('author'), $plain->has('comments')], 'without contain: absent');
        $author = $this->fetchTable('Authors')->saveOrFail($this->fetchTable('Authors')->newEntity(['name' => 'Ann']));
        $a->author_id = $author->id;
        $articles->saveOrFail($a);
        $this->same('Ann', $articles->find()->contain('Authors')->first()->author->name, 'belongsTo found');
        $this->same(1, $articles->find()->matching('Authors', fn ($q) => $q->where(['Authors.name' => 'Ann']))->count(), 'matching');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
