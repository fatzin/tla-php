<?php

namespace Scenarios;

use App\Jobs\{RebuildReport, RebuildReportFor, SendReceipt, SendReceiptAfterCommit};
use App\Models\Invoice;
use Illuminate\Support\Facades\{DB, RateLimiter};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/**
 * Expected: OK. hit() returns the number of hits, and only the process that gets 1 sends.
 * (The model is the one of Cache::add + Cache::increment.)
 */
#[Scenario]
class RateLimiterHitFirstMutant
{
    #[Process(times: 2)]
    public function send(): void
    {
        if (RateLimiter::hit('send-sms:1', 60) >= 1) {
            Model::record('sms', 1);
        }
    }

    #[Invariant]
    public function atMostOneSms(): bool
    {
        return count(Model::recorded('sms')) <= 1;
    }

    #[AtEnd]
    public function oneSms(): bool
    {
        return count(Model::recorded('sms')) === 1;
    }
}

/**
 * Expected: OK with uniqueFor = 60: both try again after a minute and the lock is gone, whichever of them died.
 * (My first version had only one of them retry: the tool found the order where that one is the process that dies.)
 */
#[Scenario(crashes: 1)]
class UniqueForMutantWithoutUniqueFor
{
    #[Process]
    public function scheduler(): void
    {
        RebuildReport::dispatch();
        sleep(61);
        RebuildReport::dispatch();
    }

    #[Process]
    public function ownerClicksRebuild(): void
    {
        RebuildReport::dispatch();
        sleep(61);
        RebuildReport::dispatch();
    }

    #[AtEnd]
    public function builtAtLeastOnce(): bool
    {
        return count(Model::recorded('built')) >= 1;
    }
}

