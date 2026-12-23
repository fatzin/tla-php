<?php

namespace Scenarios;

use App\Models\{Seat, Wallet};
use Illuminate\Support\Facades\{Cache, DB};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** Two people book the one seat. */
abstract class SeatScenario
{
    public function setUp(): void
    {
        Seat::create([]);
    }

    abstract protected function book(string $who): void;

    #[Process]
    public function ana(): void
    {
        $this->book('ana');
    }

    #[Process]
    public function bob(): void
    {
        $this->book('bob');
    }

    #[Invariant]
    public function oneWinner(): bool
    {
        return count(Model::recorded('booked')) <= 1;
    }

    #[AtEnd]
    public function theWinnerHoldsTheSeat(): bool
    {
        return Seat::first()->holder === (Model::recorded('booked')[0] ?? null);
    }
}

/** Expected: BUG. In autocommit the row lock ends with the SELECT; nothing is held while the model is saved. */
#[Scenario]
class LockForUpdateOutsideTransaction extends SeatScenario
{
    protected function book(string $who): void
    {
        $seat = Seat::lockForUpdate()->find(1);
        if ($seat->holder === null) {
            $seat->holder = $who;
            $seat->save();
            Model::record('booked', $who);
        }
    }
}

/** Expected: OK. The lock is held until the commit. */
#[Scenario]
class LockForUpdateInsideTransaction extends SeatScenario
{
    protected function book(string $who): void
    {
        DB::transaction(function () use ($who) {
            $seat = Seat::lockForUpdate()->find(1);
            if ($seat->holder === null) {
                $seat->holder = $who;
                $seat->save();
                Model::record('booked', $who);
            }
        });
    }
}

/**
 * Expected: OK for the money (the counts are by UPDATE), and one of the interleavings is a deadlock that
 * DB::transaction(..., 3) retries. Model::record is outside the database: a retried closure records twice,
 * as the documentation of the attempts argument says ("the closure may run more than once").
 */
#[Scenario]
class OppositeOrderWithRetries
{
    public function setUp(): void
    {
        Wallet::create(['balance' => 10]);
        Wallet::create(['balance' => 10]);
    }

    private function move(int $from, int $to): void
    {
        DB::transaction(function () use ($from, $to) {
            Wallet::lockForUpdate()->find($from);
            Wallet::lockForUpdate()->find($to);
            Wallet::whereKey($from)->decrement('balance', 1);
            Wallet::whereKey($to)->increment('balance', 1);
            Model::record('moved', "{$from}>{$to}");
        }, 3);
    }

    #[Process]
    public function there(): void
    {
        $this->move(1, 2);
    }

    #[Process]
    public function back(): void
    {
        $this->move(2, 1);
    }

    #[Invariant]
    public function noMoneyIsLost(): bool
    {
        return (int) Wallet::sum('balance') === 20;
    }

    #[AtEnd]
    public function eachMoveIsRecordedOnce(): bool
    {
        return count(Model::recorded('moved')) === 2;
    }
}

/** Expected: violation, in the documented way: remember() has no lock, both callbacks run. */
#[Scenario]
class RememberStampede
{
    #[Process(times: 2)]
    public function report(): void
    {
        Cache::remember('report', 60, function () {
            Model::record('computed', 1);

            return 42;
        });
    }

    #[AtEnd]
    public function computedOnce(): bool
    {
        return count(Model::recorded('computed')) === 1;
    }
}

/** Expected: OK. add() is one atomic operation. */
#[Scenario]
class CacheAddOnce
{
    #[Process(times: 3)]
    public function work(): void
    {
        if (Cache::add('done:1', true, 60)) {
            Model::record('work', 1);
        }
    }

    #[AtEnd]
    public function once(): bool
    {
        return count(Model::recorded('work')) === 1;
    }
}

/** Expected: BUG. has() and put() are two steps. */
#[Scenario]
class CacheHasThenPut
{
    #[Process(times: 2)]
    public function work(): void
    {
        if (! Cache::has('done:1')) {
            Cache::put('done:1', true, 60);
            Model::record('work', 1);
        }
    }

    #[AtEnd]
    public function once(): bool
    {
        return count(Model::recorded('work')) === 1;
    }
}
