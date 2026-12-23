<?php

namespace Scenarios;

use App\Jobs\{RebuildReport, RebuildReportFor, SendReceipt, SendReceiptAfterCommit};
use App\Models\Invoice;
use Illuminate\Support\Facades\{DB, RateLimiter};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** A checkout whose payment is declined in a nested transaction that the code catches. */
abstract class CheckoutWithDeclinedPayment
{
    abstract protected function dispatchReceipt(Invoice $invoice): void;

    #[Process]
    public function checkout(): void
    {
        DB::transaction(function () {
            $invoice = Invoice::create(['status' => 'open']);
            try {
                DB::transaction(function () use ($invoice) {
                    $invoice->update(['status' => 'paid']);
                    $this->dispatchReceipt($invoice);
                    throw new \RuntimeException('card declined');
                });
            } catch (\RuntimeException) {
                // the invoice stays open, the outer transaction goes on
            }
        });
    }

    #[Invariant]
    public function noReceiptForAnInvoiceThatWasNotPaid(): bool
    {
        foreach (Model::recorded('receipt') as [$id, $status]) {
            if ($status !== 'paid') {
                return false;
            }
        }

        return true;
    }
}

/** Expected: OK. The job was registered in the savepoint that rolled back, so the manager drops it. */
#[Scenario]
class ReceiptAfterCommitInNestedRollback extends CheckoutWithDeclinedPayment
{
    protected function dispatchReceipt(Invoice $invoice): void
    {
        SendReceipt::dispatch($invoice)->afterCommit();
    }
}

/** Expected: OK, the same with the interface. */
#[Scenario]
class ReceiptShouldQueueAfterCommitInNestedRollback extends CheckoutWithDeclinedPayment
{
    protected function dispatchReceipt(Invoice $invoice): void
    {
        SendReceiptAfterCommit::dispatch($invoice);
    }
}

/** Expected: BUG. A queue that is not the database takes the job at once; a worker runs it while the invoice is open. */
#[Scenario]
class ReceiptNotAfterCommit extends CheckoutWithDeclinedPayment
{
    protected function dispatchReceipt(Invoice $invoice): void
    {
        SendReceipt::dispatch($invoice);
    }
}

/**
 * Expected: BUG when a process may die (crashes: 1): after the lock is taken and before the job is pushed
 * nobody gives the lock back, and the default uniqueFor is 0, which never expires.
 * No crash: OK (--crashes 0).
 */
#[Scenario(crashes: 1)]
class UniqueJobProcessDiesBeforePush
{
    #[Process]
    public function scheduler(): void
    {
        RebuildReport::dispatch();
    }

    #[Process]
    public function ownerClicksRebuild(): void
    {
        RebuildReport::dispatch();
    }

    #[AtEnd]
    public function builtAtLeastOnce(): bool
    {
        return count(Model::recorded('built')) >= 1;
    }
}

/**
 * Expected: OK with uniqueFor = 60: both try again after a minute and the lock is gone, whichever of them died.
 * (My first version had only one of them retry: the tool found the order where that one is the process that dies.)
 */
#[Scenario(crashes: 1)]
class UniqueForExpires
{
    #[Process]
    public function scheduler(): void
    {
        RebuildReportFor::dispatch();
        sleep(61);
        RebuildReportFor::dispatch();
    }

    #[Process]
    public function ownerClicksRebuild(): void
    {
        RebuildReportFor::dispatch();
        sleep(61);
        RebuildReportFor::dispatch();
    }

    #[AtEnd]
    public function builtAtLeastOnce(): bool
    {
        return count(Model::recorded('built')) >= 1;
    }
}

/**
 * Expected: BUG. attempt() checks the limit, runs the callback, and only then hits (RateLimiter.php:107-117):
 * two requests at once both pass the check.
 */
#[Scenario]
class RateLimiterAttemptRace
{
    #[Process(times: 2)]
    public function send(): void
    {
        RateLimiter::attempt('send-sms:1', 1, function () {
            Model::record('sms', 1);
        }, 60);
    }

    #[Invariant]
    public function atMostOneSms(): bool
    {
        return count(Model::recorded('sms')) <= 1;
    }
}

/**
 * Expected: OK. hit() returns the number of hits, and only the process that gets 1 sends.
 * (The model is the one of Cache::add + Cache::increment.)
 */
#[Scenario]
class RateLimiterHitFirst
{
    #[Process(times: 2)]
    public function send(): void
    {
        if (RateLimiter::hit('send-sms:1', 60) === 1) {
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
