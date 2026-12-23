<?php

namespace Behavior\Checks;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** DateTime: immutable arithmetic on a clock at 2026-01-01. */
#[Scenario]
class T54Datetime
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
        $now = DateTime::now();
        $this->same('2026-01-01 00:00:00', $now->toDateTimeString(), 'now is the start');
        $later = $now->addDays(1);
        $this->same([true, '2026-01-01 00:00:00', '2026-01-02 00:00:00'], [$later !== $now, $now->toDateTimeString(), $later->toDateTimeString()], 'addDays returns a new object');
        $this->same('2025-12-31 23:59:59', $now->subSeconds(1)->toDateTimeString(), 'subSeconds');
        $this->same('2026-01-01 01:30:00', $now->addHours(1)->addMinutes(30)->toDateTimeString(), 'chained');
        $this->same(true, $now->subSeconds(1)->isPast(), 'a second ago is past');
        $this->same([false, false], [$now->isPast(), $now->isFuture()], 'now is neither');
        $this->same(true, $now->addSeconds(1)->isFuture(), 'a second from now is future');
        $this->same([true, false], [$now->lessThan($later), $now->greaterThan($later)], 'comparison');
        $this->same('2026-03-01', DateTime::parse('2026-03-01 10:11:12')->toDateString(), 'parse');
        $this->same('2026-03-01 10:11:12', DateTime::parse('2026-03-01 10:11:12')->toDateTimeString(), 'parse keeps the time');
        $this->same(1767225600, $now->getTimestamp(), 'timestamp');
        $this->same('2026-01-01', (new \Cake\I18n\Date('2026-01-01 15:00:00'))->toDateString(), 'Date drops the time');
        $this->same('2026-01-02', \Cake\I18n\Date::now()->addDays(1)->toDateString(), 'Date::now()');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
