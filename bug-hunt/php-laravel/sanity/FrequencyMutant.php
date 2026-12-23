<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Console\Scheduling\ManagesFrequencies;
use TlaPhp\Php\Attribute\{Invariant, Values};

/**
 * The real trait Illuminate\Console\Scheduling\ManagesFrequencies, in a class of mine that has what it needs
 * ($expression, $repeatSeconds, $timezone, when(), skip()). Each operation says which cron fields the documentation
 * of the method fixes (docs "Schedule Frequency Options"); $fixed holds them for the last operation.
 * Fields: 1 minute, 2 hour, 3 day of month, 4 month, 5 day of week.
 */
final class FrequencyMutant
{
    use ManagesFrequencies {
        cron as protected;
        between as protected;
        unlessBetween as protected;
        everySecond as protected;
        everyTwoSeconds as protected;
        everyFiveSeconds as protected;
        everyTenSeconds as protected;
        everyFifteenSeconds as protected;
        everyTwentySeconds as protected;
        everyThirtySeconds as protected;
        everyMinute as protected;
        everyTwoMinutes as protected;
        everyThreeMinutes as protected;
        everyFourMinutes as protected;
        everyFiveMinutes as protected;
        everyTenMinutes as protected;
        everyFifteenMinutes as protected;
        everyThirtyMinutes as protected;
        hourly as protected;
        hourlyAt as protected;
        everyOddHour as protected;
        everyTwoHours as protected;
        everyThreeHours as protected;
        everyFourHours as protected;
        everySixHours as protected;
        daily as protected;
        at as protected;
        dailyAt as protected;
        twiceDaily as protected;
        twiceDailyAt as protected;
        weekdays as protected;
        weekends as protected;
        mondays as protected;
        tuesdays as protected;
        wednesdays as protected;
        thursdays as protected;
        fridays as protected;
        saturdays as protected;
        sundays as protected;
        weekly as protected;
        weeklyOn as protected;
        monthly as protected;
        monthlyOn as protected;
        twiceMonthly as protected;
        lastDayOfMonth as protected;
        daysOfMonth as protected;
        quarterly as protected;
        quarterlyOn as protected;
        yearly as protected;
        yearlyOn as protected;
        days as protected;
        timezone as protected;
    }

    public string $expression = '* * * * *';
    public $repeatSeconds = null;
    public $timezone = null;
    /** @var array<int, string|int> */
    private array $fixed = [];

    public function when($callback) { return $this; }
    public function skip($callback) { return $this; }

    public function everyFiveMinutesOp(): void { $this->everyFiveMinutes(); $this->fixed = [1 => '*/5']; }
    public function hourlyOp(): void { $this->hourly(); $this->fixed = [1 => '0']; }
    public function hourlyAtOp(#[Values(0, 17, 59)] int $minute): void { $this->hourlyAt($minute); $this->fixed = [1 => (string) $minute, 2 => '*']; }
    public function dailyOp(): void { $this->daily(); $this->fixed = [1 => '0', 2 => '0']; }
    public function dailyAtOp(#[Values('13:00', '8:05', '0:0', '23:59')] string $time): void
    {
        $this->dailyAt($time);
        [$hour, $minute] = explode(':', $time);
        $this->fixed = [1 => (string) (int) $minute, 2 => (string) (int) $hour];
    }
    public function twiceDailyOp(): void { $this->twiceDaily(1, 13); $this->fixed = [1 => '0', 2 => '1,13']; }
    public function twiceDailyAtOp(#[Values(15)] int $minute): void { $this->twiceDailyAt(1, 13, $minute); $this->fixed = [1 => (string) $minute, 2 => '1,13']; }
    public function weeklyOp(): void { $this->weekly(); $this->fixed = [1 => '0', 2 => '0', 5 => '0']; }
    public function weeklyOnOp(#[Values(1, 5)] int $day): void { $this->weeklyOn($day, '8:00'); $this->fixed = [1 => '0', 2 => '8', 5 => (string) ($day + 1)]; }
    public function monthlyOp(): void { $this->monthly(); $this->fixed = [1 => '0', 2 => '0', 3 => '1']; }
    public function monthlyOnOp(#[Values(4, 31)] int $day): void { $this->monthlyOn($day, '15:00'); $this->fixed = [1 => '0', 2 => '15', 3 => (string) $day]; }
    public function twiceMonthlyOp(): void { $this->twiceMonthly(1, 16, '13:00'); $this->fixed = [1 => '0', 2 => '13', 3 => '1,16']; }
    public function quarterlyOp(): void { $this->quarterly(); $this->fixed = [1 => '0', 2 => '0', 3 => '1', 4 => '1-12/3']; }
    public function quarterlyOnOp(): void { $this->quarterlyOn(4, '14:00'); $this->fixed = [1 => '0', 2 => '14', 3 => '4', 4 => '1-12/3']; }
    public function yearlyOp(): void { $this->yearly(); $this->fixed = [1 => '0', 2 => '0', 3 => '1', 4 => '1']; }
    public function yearlyOnOp(#[Values(6)] int $month): void { $this->yearlyOn($month, 1, '17:00'); $this->fixed = [1 => '0', 2 => '17', 3 => '1', 4 => (string) $month]; }
    public function weekdaysOp(): void { $this->weekdays(); $this->fixed = [5 => '1-5']; }

    #[Invariant]
    public function fiveFieldsNoneEmpty(): bool
    {
        $segments = preg_split('/\s+/', $this->expression);
        return count($segments) === 5 && !in_array('', $segments, true);
    }

    #[Invariant]
    public function theLastCallFixedItsFields(): bool
    {
        $segments = preg_split('/\s+/', $this->expression);
        foreach ($this->fixed as $position => $value) {
            if ($segments[$position - 1] !== (string) $value) {
                return false;
            }
        }
        return true;
    }
}
