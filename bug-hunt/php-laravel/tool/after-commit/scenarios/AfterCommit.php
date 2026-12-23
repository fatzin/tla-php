<?php

namespace Scenarios;

use App\Jobs\StepJob;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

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
