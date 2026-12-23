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

/** Calendar arithmetic of Chronos. */
#[Scenario]
class T55DatetimeCalendar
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
        $d = DateTime::parse('2026-01-31 10:00:00');
        $this->same('2026-02-28', $d->addMonths(1)->toDateString(), 'January 31 plus a month stops at the end of February (no overflow)');
        $this->same('2026-01-01 00:00:00', $d->startOfMonth()->toDateTimeString(), 'startOfMonth');
        $this->same('2026-01-31 00:00:00', $d->startOfDay()->toDateTimeString(), 'startOfDay');
        $this->same('2026-01-31 23:59:59', $d->endOfDay()->toDateTimeString(), 'endOfDay');
        $this->same(30, DateTime::parse('2026-01-01')->diffInDays(DateTime::parse('2026-01-31')), 'diffInDays');
        $this->same('2026-02-07', $d->addWeeks(1)->toDateString(), 'addWeeks');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
