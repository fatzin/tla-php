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

/** The PHP types of what is read back, by column type. */
#[Scenario]
class T18TypesAfterRead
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
        $saved = $articles->saveOrFail($articles->newEntity(['title' => 'typed', 'views' => '7', 'published' => '1', 'score' => '9.5', 'meta' => ['k' => [1, 2]], 'published_at' => '2026-02-03 04:05:06'], ['validate' => false]));
        $this->same([false, false], [$saved->id === null, $saved->has('body')], 'the id is set; a column the entity did not set is not there');
        $a = $articles->get($saved->id);
        $this->same(['integer', 'integer', 'boolean', 'string', 'array', 'NULL', 'NULL'], [gettype($a->id), gettype($a->views), gettype($a->published), gettype($a->score), gettype($a->meta), gettype($a->body), gettype($a->author_id)], 'types');
        $this->same(['9.50', ['k' => [1, 2]], true, 7], [$a->score, $a->meta, $a->published, $a->views], 'values');
        $this->same([\Cake\I18n\DateTime::class, \Cake\I18n\DateTime::class, '2026-02-03 04:05:06', '2026-01-01 00:00:00'], [$a->published_at::class, $a->created::class, $a->published_at->toDateTimeString(), $a->created->toDateTimeString()], 'datetimes');
        $b = $articles->saveOrFail($articles->newEntity(['title' => 'defaults'], ['validate' => false]));
        $c = $articles->get($b->id);
        $this->same([0, false, null, null], [$c->views, $c->published, $c->score, $c->meta], 'database defaults, read back');
        $this->same(false, $b->has('views'), 'not filled in the saved entity');
        $rows = ConnectionManager::get('default')->execute('SELECT views, published, score, meta FROM articles WHERE id = ?', [$a->id])->fetch('assoc');
        $this->same(['integer', 'integer', 'string', 'string'], array_map('gettype', array_values($rows)), 'raw types of execute()');
        $this->same(['integer', 'string'], [gettype( ConnectionManager::get('default')->execute('SELECT COUNT(*) AS c FROM articles')->fetch('assoc')['c']), gettype(ConnectionManager::get('default')->execute('SELECT title FROM articles LIMIT 1')->fetchColumn(0))], 'fetch types');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
