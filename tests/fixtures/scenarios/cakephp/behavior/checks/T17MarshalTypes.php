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

/** How newEntity() turns input (forms: strings) into PHP values, by the type of the column. */
#[Scenario]
class T17MarshalTypes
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
        $make = fn (array $data) => $articles->newEntity($data + ['title' => 'x'], ['validate' => false]);
        $this->same([12, null, null, 0, 3], [$make(['views' => '12'])->views, $make(['views' => 'abc'])->views, $make(['views' => ''])->views, $make(['views' => '0'])->views, $make(['views' => 3.9])->views], 'integer');
        $this->same([true, false, false, true, false, null, true], [
            $make(['published' => '1'])->published, $make(['published' => '0'])->published, $make(['published' => 'false'])->published,
            $make(['published' => 'on'])->published, $make(['published' => 'off'])->published, $make(['published' => 'maybe'])->published, $make(['published' => true])->published,
        ], 'boolean');
        $this->same(['9.5', null, null, '9.50'], [$make(['score' => '9.5'])->score, $make(['score' => 'abc'])->score, $make(['score' => ''])->score, $make(['score' => '9.50'])->score], 'decimal');
        $this->same([true, true, null, null], [
            $make(['published_at' => '2026-02-03 04:05:06'])->published_at instanceof \Cake\I18n\DateTime,
            $make(['published_at' => ['year' => 2026, 'month' => 2, 'day' => 3, 'hour' => 4, 'minute' => 5, 'second' => 6]])->published_at instanceof \Cake\I18n\DateTime,
            $make(['published_at' => ''])->published_at,
            null,
        ], 'datetime');
        $this->same('2026-02-03 04:05:06', $make(['published_at' => '2026-02-03 04:05:06'])->published_at->toDateTimeString(), 'its value');
        $this->same([['a' => 1], null, 'text'], [$make(['meta' => ['a' => 1]])->meta, $make(['meta' => null])->meta, $make(['meta' => 'text'])->meta], 'json');
        $this->same(['x', ''], [$make(['body' => 'x'])->body, $make(['body' => ''])->body], 'text');
        $this->same([null, 'T'], [$make(['body' => null])->body, $make(['title' => 'T'])->title], 'null and string');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
