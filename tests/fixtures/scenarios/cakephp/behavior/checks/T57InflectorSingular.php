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
class T57InflectorSingular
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
        $words = ['people', 'children', 'categories', 'boxes', 'statuses', 'buses', 'quizzes', 'tomatoes', 'knives', 'mice', 'order_items', 'OrderItems', 'sheep', 'equipment', 'data', 'news', 'series', 'movies', 'addresses', 'analyses', 'criteria', 'stocks', 'taxes', 'wishes', 'days', 'toys', 'halves', 'oxen', 'men', 'women', 'cacti', 'indices', 'matrices', 'currencies', 'invoices', 'houses', 'status', 'process'];
        $singular = [];
        foreach ($words as $w) {
            $singular[$w] = Inflector::singularize($w);
        }
        $this->same(['people' => 'person', 'children' => 'child', 'categories' => 'category', 'boxes' => 'box', 'statuses' => 'status', 'buses' => 'bus', 'quizzes' => 'quiz', 'tomatoes' => 'tomato', 'knives' => 'knife', 'mice' => 'mouse', 'order_items' => 'order_item', 'OrderItems' => 'OrderItem', 'sheep' => 'sheep', 'equipment' => 'equipment', 'data' => 'data', 'news' => 'news', 'series' => 'series', 'movies' => 'movie', 'addresses' => 'address', 'analyses' => 'analysis', 'criteria' => 'criterion', 'stocks' => 'stock', 'taxes' => 'tax', 'wishes' => 'wish', 'days' => 'day', 'toys' => 'toy', 'halves' => 'half', 'oxen' => 'ox', 'men' => 'man', 'women' => 'woman', 'cacti' => 'cactus', 'indices' => 'index', 'matrices' => 'matrix', 'currencies' => 'currency', 'invoices' => 'invoice', 'houses' => 'house', 'status' => 'status', 'process' => 'proces'], $singular, 'singularize');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
