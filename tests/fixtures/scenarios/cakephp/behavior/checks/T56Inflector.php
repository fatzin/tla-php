<?php

namespace Behavior\Checks;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Utility\Inflector;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/**  */
#[Scenario]
class T56Inflector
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
        $words = ['person', 'child', 'category', 'box', 'status', 'bus', 'quiz', 'tomato', 'knife', 'mouse', 'order_item', 'OrderItem', 'sheep', 'equipment', 'data', 'news', 'series', 'movie', 'address', 'analysis', 'criterion', 'stock', 'tax', 'wish', 'day', 'toy', 'half', 'ox', 'man', 'woman', 'cactus', 'index', 'matrix', 'currency'];
        $plural = [];
        foreach ($words as $w) {
            $plural[$w] = Inflector::pluralize($w);
        }
        $this->same(['person' => 'people', 'child' => 'children', 'category' => 'categories', 'box' => 'boxes', 'status' => 'statuses', 'bus' => 'buses', 'quiz' => 'quizzes', 'tomato' => 'tomatoes', 'knife' => 'knives', 'mouse' => 'mice', 'order_item' => 'order_items', 'OrderItem' => 'OrderItems', 'sheep' => 'sheep', 'equipment' => 'equipment', 'data' => 'data', 'news' => 'news', 'series' => 'series', 'movie' => 'movies', 'address' => 'addresses', 'analysis' => 'analyses', 'criterion' => 'criteria', 'stock' => 'stocks', 'tax' => 'taxes', 'wish' => 'wishes', 'day' => 'days', 'toy' => 'toys', 'half' => 'halves', 'ox' => 'oxen', 'man' => 'men', 'woman' => 'women', 'cactus' => 'cacti', 'index' => 'indexes', 'matrix' => 'matrices', 'currency' => 'currencies'], $plural, 'pluralize');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
