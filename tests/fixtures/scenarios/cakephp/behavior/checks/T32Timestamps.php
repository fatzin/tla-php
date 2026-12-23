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

/** The Timestamp behavior against a moving clock. */
#[Scenario]
class T32Timestamps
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
        $a = $articles->saveOrFail($articles->newEntity(['title' => 'first']));
        $this->same(['2026-01-01 00:00:00', '2026-01-01 00:00:00'], [$a->created->toDateTimeString(), $a->modified->toDateTimeString()], 'both at the start');
        Model::passTime(3600);
        $a->title = 'second';
        $articles->saveOrFail($a);
        $this->same(['2026-01-01 00:00:00', '2026-01-01 01:00:00'], [$a->created->toDateTimeString(), $a->modified->toDateTimeString()], 'modified moved, created did not');
        $row = $articles->get($a->id);
        $this->same(['2026-01-01 00:00:00', '2026-01-01 01:00:00'], [$row->created->toDateTimeString(), $row->modified->toDateTimeString()], 'as stored');
        Model::passTime(3600);
        $articles->saveOrFail($row);
        $this->same('2026-01-01 01:00:00', $articles->get($a->id)->modified->toDateTimeString(), 'a save with nothing to write does not touch modified');
        $b = $articles->saveOrFail($articles->newEntity(['title' => 'given', 'created' => '2020-05-05 10:00:00']));
        $this->same(['2020-05-05 10:00:00', '2026-01-01 02:00:00'], [$b->created->toDateTimeString(), $b->modified->toDateTimeString()], 'a created that is given is kept');
        $this->same(false, $articles->get($a->id)->created->isFuture(), 'isFuture of the past');
        $this->same(true, $articles->get($a->id)->created->isPast(), 'isPast of the past');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
