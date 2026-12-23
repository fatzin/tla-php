<?php

namespace Scenarios;

use App\Jobs\{CreditWallet, StepJob};
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

abstract class WalletScenario
{
    protected int $how = 0;

    public function setUp(): void
    {
        Wallet::create(['balance' => 0]);
    }

    #[Process]
    public function webhook(): void
    {
        CreditWallet::dispatch($this->how);
    }

    #[Invariant]
    public function neverMoreThanOnce(): bool
    {
        return Wallet::find(1)->balance <= 10;
    }

    #[AtEnd]
    public function creditedExactlyOnce(): bool
    {
        return Wallet::find(1)->balance === 10;
    }
}

/** Expected: BUG. Queues deliver at least once: --redeliveries 1 runs the job twice, 20 is credited. */
#[Scenario(redeliveries: 1)]
class NaiveCreditIsRedelivered extends WalletScenario
{
    protected int $how = 0;
}

/** Expected: BUG. A worker that dies between creating the payment and crediting: the retry finds the payment and credits nothing. */
#[Scenario(crashes: 1, redeliveries: 1)]
class OnceWithoutTransaction extends WalletScenario
{
    protected int $how = 1;
}

/** Expected: OK, also when the worker dies and when the queue delivers twice. */
#[Scenario(crashes: 1, redeliveries: 1)]
class OnceInTransaction extends WalletScenario
{
    protected int $how = 2;
}

/**
 * Real source (Database/DatabaseTransactionsManager.php:99, commit() merges committed with the pending ones
 * and runs them in that order): a callback registered in the outer transaction before a nested transaction
 * runs after the callbacks of the nested one. Decided before running: the jobs are pushed Second, First.
 */
#[Scenario]
class AfterCommitOrderOfNestedTransactions
{
    #[Process]
    public function checkout(): void
    {
        DB::transaction(function () {
            StepJob::dispatch('First')->afterCommit();
            DB::transaction(function () {
                StepJob::dispatch('Second')->afterCommit();
            });
        });
    }

    #[AtEnd]
    public function inTheOrderOfTheCode(): bool
    {
        return Model::recorded('ran') === ['First', 'Second'];
    }
}

/**
 * Real source: the job is registered in a savepoint that commits. DatabaseTransactionsManager::commit(c, 2, 1)
 * moves its record to $committedTransactions (:75-117) and a later sibling savepoint that rolls back only
 * removes pending records above level 1 and the committed children of its own record (:131-146);
 * the first record stays, and the outermost commit runs its callbacks (tests/Database/DatabaseTransactionsManagerTest.php,
 * testPartialRollbackExecutesCallbacksForCommittedDescendantSavepoints, tests the same for rollback callbacks).
 * Decided before running: the job runs.
 */
#[Scenario]
class CommittedSavepointThenSiblingRollsBack
{
    #[Process]
    public function checkout(): void
    {
        DB::transaction(function () {
            DB::transaction(function () {
                StepJob::dispatch('A')->afterCommit();
            });
            try {
                DB::transaction(function () {
                    throw new \RuntimeException('no');
                });
            } catch (\RuntimeException) {
            }
        });
    }

    #[AtEnd]
    public function theJobOfTheCommittedSavepointRan(): bool
    {
        return Model::recorded('ran') === ['A'];
    }
}
