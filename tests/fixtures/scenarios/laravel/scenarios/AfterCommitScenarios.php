<?php

namespace Scenarios;

use App\Jobs\BuildReport;
use App\Jobs\Tell;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** What is asked for inside of a nested transaction runs first, though it was asked for later. */
#[Scenario]
class NestedOrder
{
    #[Process]
    public function save(): void
    {
        DB::transaction(function () {
            Tell::dispatch('outer');
            DB::transaction(function () { Tell::dispatch('inner'); });
            DB::transaction(function () { Tell::dispatch('last'); });
        });
    }

    #[AtEnd]
    public function innerFirst(): bool
    {
        return Model::recorded('told') === ['inner', 'last', 'outer'];
    }
}

/** A nested transaction that is rolled back takes what was committed inside of it, and not what its sibling committed. */
#[Scenario]
class SiblingRollsBack
{
    #[Process]
    public function save(): void
    {
        DB::transaction(function () {
            DB::transaction(function () { Tell::dispatch('kept'); });
            try {
                DB::transaction(function () {
                    DB::transaction(function () { Tell::dispatch('dropped'); });
                    DB::afterRollBack(fn () => Model::record('undone', 1));
                    throw new \RuntimeException('no');
                });
            } catch (\RuntimeException) {
            }
        });
    }

    #[AtEnd]
    public function onlyTheSibling(): bool
    {
        return Model::recorded('told') === ['kept'] && Model::recorded('undone') === [1];
    }
}

/** The rollback gives back the lock of a unique job that was never pushed. */
#[Scenario]
class UniqueRolledBack
{
    #[Process]
    public function save(): void
    {
        try {
            DB::transaction(function () {
                BuildReport::dispatch();
                throw new \RuntimeException('no');
            });
        } catch (\RuntimeException) {
        }
        BuildReport::dispatch();
    }

    #[AtEnd]
    public function builtOnce(): bool
    {
        return Model::recorded('built') === [1];
    }
}

/** A job that took longer than its lock lasts does not give back the lock of the next one. */
#[Scenario(workers: 2)]
class UniqueExpired
{
    #[Process]
    public function save(): void
    {
        BuildReport::dispatch(5, 10);
        sleep(20);
        BuildReport::dispatch(100, 0);
    }

    #[AtEnd]
    public function builtTwice(): bool
    {
        return count(Model::recorded('built')) === 2;
    }
}

/** The lock runs out before the wait does. */
#[Scenario]
class WaitsLongEnough
{
    #[Process(times: 2)]
    public function work(): void
    {
        Cache::lock('nightly', 10)->block(30, function () {
            Model::step('works');
            Model::record('done', 1);
        });
    }

    #[AtEnd]
    public function bothFinished(): bool
    {
        return count(Model::recorded('done')) === 2;
    }
}

/** Whoever has the lock may be slow, and the lock lasts longer than the wait. */
#[Scenario]
class WaitsTooShort
{
    #[Process(times: 2)]
    public function work(): void
    {
        try {
            Cache::lock('nightly', 30)->block(5, fn () => Model::step('works'));
            Model::record('done', 1);
        } catch (LockTimeoutException) {
        }
    }

    #[AtEnd]
    public function bothFinished(): bool
    {
        return count(Model::recorded('done')) === 2;
    }
}
