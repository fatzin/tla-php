<?php

namespace Scenarios;

use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/**
 * Expected: OK. Lock::block(30) keeps trying for 30 seconds (Lock.php: acquire, sleep 250 ms, until the time is up),
 * and the holder needs one step to finish, so both callbacks run.
 */
#[Scenario]
class BlockWaitsForTheHolder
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
