<?php

namespace Scenarios;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too; what it answers there is in answers/CarbonChecks.json.

#[Scenario]
final class CarbonTestNow
{
    #[Process]
    public function run(): void
    {
        $r = [];
        Carbon::setTestNow('2026-03-15 12:00:00');
        $r['has it'] = Carbon::hasTestNow();
        $r['now'] = [Carbon::now()->toDateTimeString(), now()->toDateTimeString(), Carbon::today()->toDateTimeString(), Carbon::tomorrow()->toDateTimeString(), Carbon::yesterday()->toDateString()];
        $r['relative texts'] = [new Carbon('tomorrow noon'), new Carbon('+2 days'), new Carbon('next monday'), Carbon::parse('last day of this month 10:00'), Carbon::parse('2025-01-01')];
        $r['the clock of the world does not move it'] = (function () { sleep(5); return Carbon::now()->toDateTimeString(); })();
        $r['setTestNow with a Carbon'] = (function () { Carbon::setTestNow(Carbon::parse('2030-01-01 00:00:00')); return now()->toDateTimeString(); })();
        $r['getTestNow'] = Carbon::getTestNow()?->toDateTimeString();
        $r['time and date still say what the clock says'] = date('Y', time()) >= 2026;
        Carbon::setTestNow();
        $r['cleared'] = [Carbon::hasTestNow(), Carbon::getTestNow()];
        H::answer(array_map(fn ($v) => is_array($v) ? array_map(fn ($x) => $x instanceof \DateTimeInterface ? $x->format('Y-m-d H:i:s') : $x, $v) : $v, $r));
    }
}

#[Scenario]
final class CarbonDiffForHumans
{
    #[Process]
    public function run(): void
    {
        Carbon::setTestNow('2026-03-15 12:00:00');
        $r = [];
        foreach (['+0 seconds', '-1 second', '-45 seconds', '-1 minute', '-59 minutes', '-60 minutes', '-1 hour', '-23 hours', '-24 hours', '-1 day', '-6 days', '-7 days', '-8 days', '-13 days', '-14 days', '-29 days', '-30 days', '-45 days', '-59 days', '-60 days', '-11 months', '-1 year', '-18 months', '-2 years', '-10 years', '+1 second', '+90 seconds', '+2 hours', '+1 day', '+3 weeks', '+5 months', '+1 year'] as $change) {
            $r[$change] = now()->modify($change)->diffForHumans();
        }
        $past = now()->subHours(3);
        $r['absolute'] = [$past->diffForHumans(null, true), now()->addHours(3)->diffForHumans(null, true)];
        $r['to another date'] = [$past->diffForHumans(now()->subDay()), now()->diffForHumans(now()->addDays(2)), $past->diffForHumans(now()->subHours(5), CarbonInterface::DIFF_ABSOLUTE)];
        $r['short units'] = array_map(fn ($c) => now()->modify($c)->diffForHumans(['short' => true]), ['-1 second', '-30 seconds', '-1 minute', '-5 minutes', '-1 hour', '-3 hours', '-1 day', '-3 days', '-2 weeks', '-1 month', '-3 months', '-1 year', '-4 years', '+3 days']);
        $r['short'] = [now()->subDays(3)->diffForHumans(['short' => true]), now()->addMonths(2)->diffForHumans(null, false, true), now()->subYears(2)->diffForHumans(['short' => true, 'syntax' => CarbonInterface::DIFF_ABSOLUTE])];
        $r['parts'] = [now()->subDays(10)->subHours(5)->diffForHumans(['parts' => 2]), now()->subYears(1)->subMonths(2)->subDays(3)->diffForHumans(['parts' => 3, 'join' => true]), now()->subHours(5)->subMinutes(10)->diffForHumans(['parts' => 2, 'join' => ', '])];
        $r['options'] = [now()->diffForHumans(['options' => Carbon::JUST_NOW]), now()->subDay()->diffForHumans(['options' => Carbon::ONE_DAY_WORDS]), now()->addDay()->diffForHumans(['options' => Carbon::ONE_DAY_WORDS]), now()->subDays(2)->diffForHumans(['options' => Carbon::TWO_DAY_WORDS]), now()->subDays(14)->diffForHumans(['options' => Carbon::NO_ZERO_DIFF | Carbon::SEQUENTIAL_PARTS_ONLY])];
        $r['immutable'] = \Carbon\CarbonImmutable::now()->subMinutes(5)->diffForHumans();
        $r['a date from the table'] = Carbon::parse('2026-03-10 09:00:00')->diffForHumans();
        H::answer($r);
    }
}

#[Scenario]
final class CarbonIsoFormat
{
    #[Process]
    public function run(): void
    {
        $date = Carbon::parse('2026-03-05 14:07:09.123456');
        $morning = Carbon::parse('2026-12-25 00:05:00');
        $r = [];
        foreach (['YYYY-MM-DD HH:mm:ss', 'YYYY', 'YY', 'MMMM', 'MMM', 'MM', 'M', 'DD', 'D', 'Do', 'dddd', 'ddd', 'dd', 'd', 'E', 'e', 'HH', 'H', 'hh', 'h', 'mm', 'm', 'ss', 's', 'SSS', 'A', 'a', 'Q', 'Qo', 'W', 'WW', 'w', 'DDD', 'DDDD', 'X', 'x', 'Z', 'ZZ', 'z', 'L', 'LL', 'LLL', 'LLLL', 'LT', 'LTS', 'l', 'll', 'lll', 'llll', '[Today is] dddd', 'D MMM YYYY [at] h:mm A', 'gggg', 'GGGG', 'k', 'kk', 'N', 'NN'] as $format) {
            $r[$format] = [$date->isoFormat($format), $morning->isoFormat($format)];
        }
        $r['translatedFormat'] = [$date->translatedFormat('l j F Y'), $date->translatedFormat('D, d M')];
        $r['locale is english'] = [$date->locale(), $date->monthName, $date->dayName, $date->shortMonthName, $date->shortDayName];
        H::answer($r);
    }
}
