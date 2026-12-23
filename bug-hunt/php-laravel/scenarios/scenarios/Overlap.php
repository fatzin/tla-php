<?php

namespace Scenarios;

use App\Jobs\{ImportFile, ImportFileExpiring};
use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/**
 * Expected: BUG. The worker dies inside handle() with the WithoutOverlapping lock (no expiry) in the cache;
 * the job comes back, finds the lock, is released again and again, and runs out of its 4 tries.
 * The documentation of expireAfter() says this.
 */
#[Scenario(crashes: 1, workers: 1)]
class WithoutOverlappingWorkerDies
{
    #[Process]
    public function upload(): void
    {
        ImportFile::dispatch();
    }

    #[AtEnd]
    public function theFileWasImported(): bool
    {
        return count(Model::recorded('imported')) >= 1;
    }
}

/** Expected: OK. The lock expires, the job is released for 20 seconds and finds the lock gone. */
#[Scenario(crashes: 1, workers: 1)]
class WithoutOverlappingWorkerDiesWithExpiry
{
    #[Process]
    public function upload(): void
    {
        ImportFileExpiring::dispatch();
    }

    #[AtEnd]
    public function theFileWasImported(): bool
    {
        return count(Model::recorded('imported')) >= 1;
    }
}

/** Expected: BUG (a process throws): a lock without a time to live, and its holder dies; block() gives up. */
#[Scenario(crashes: 1)]
class CacheLockWithoutTtlHolderDies
{
    #[Process(times: 2)]
    public function work(): void
    {
        Cache::lock('nightly')->block(30, function () {
            Model::step('works');
            Model::record('done', 1);
        });
    }

    #[AtEnd]
    public function somebodyFinished(): bool
    {
        return count(Model::recorded('done')) >= 1;
    }
}

/** Expected: OK. The lock lives 10 seconds, so the survivor gets it within block(30). */
#[Scenario(crashes: 1)]
class CacheLockWithTtlHolderDies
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
    public function somebodyFinished(): bool
    {
        return count(Model::recorded('done')) >= 1;
    }
}
