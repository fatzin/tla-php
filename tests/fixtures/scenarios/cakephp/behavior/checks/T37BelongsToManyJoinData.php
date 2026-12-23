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

/** belongsToMany: what the tags look like when read, and link()/unlink(). */
#[Scenario]
class T37BelongsToManyJoinData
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
        $products = $this->fetchTable('Products');
        $sofa = $products->saveOrFail($products->newEntity(['name' => 'Sofa', 'tags' => [['name' => 'soft'], ['name' => 'big']]]));
        $this->same([true, true], [$sofa->tags[0]->id !== null, $sofa->tags[0]->isNew() === false], 'tags saved with it');
        $read = $products->get($sofa->id, contain: ['Tags']);
        $this->same(['soft', 'big'], array_map(fn ($t) => $t->name, $read->tags), 'tags');
        $this->same(true, $read->tags[0]->_joinData instanceof \Cake\Datasource\EntityInterface, 'the tag has _joinData');
        $this->same([$sofa->id, $read->tags[0]->id], [$read->tags[0]->_joinData?->product_id, $read->tags[0]->_joinData?->tag_id], 'its columns');
        $tag = $this->fetchTable('Tags')->saveOrFail($this->fetchTable('Tags')->newEntity(['name' => 'new']));
        $this->same(true, $products->Tags->link($read, [$tag]), 'link');
        $this->same(3, count($products->get($sofa->id, contain: ['Tags'])->tags), 'linked');
        $products->Tags->unlink($read, [$tag]);
        $this->same(2, count($products->get($sofa->id, contain: ['Tags'])->tags), 'unlinked');
        $this->same(0, (int) ConnectionManager::get('default')->execute('SELECT COUNT(*) FROM tags WHERE name = ?', ['gone'])->fetchColumn(0), 'sanity');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
