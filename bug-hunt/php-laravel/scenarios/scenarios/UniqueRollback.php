<?php

namespace Scenarios;

use App\Jobs\RebuildReportAfterCommit;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/**
 * Real source: Queue::enqueueUsing() (Queue/Queue.php:381-387) registers the push as an after-commit callback and
 * registerRollbackCallbacksForJobsThatDispatchAfterCommit() (:447-471) registers one that releases the unique lock when the
 * transaction rolls back. Decided before running: after the rollback the lock is free and the second dispatch builds the report.
 */
#[Scenario]
class UniqueAfterCommitJobInRolledBackTransaction
{
    #[Process]
    public function refresh(): void
    {
        try {
            DB::transaction(function () {
                RebuildReportAfterCommit::dispatch();
                throw new \RuntimeException('the report data could not be saved');
            });
        } catch (\RuntimeException) {
        }
        RebuildReportAfterCommit::dispatch();
    }

    #[AtEnd]
    public function builtOnce(): bool
    {
        return count(Model::recorded('built')) === 1;
    }
}

/** The same, with the rollback in a nested savepoint that the code catches, and the outer transaction committing. */
#[Scenario]
class UniqueAfterCommitJobInRolledBackSavepoint
{
    #[Process]
    public function refresh(): void
    {
        DB::transaction(function () {
            try {
                DB::transaction(function () {
                    RebuildReportAfterCommit::dispatch();
                    throw new \RuntimeException('no');
                });
            } catch (\RuntimeException) {
            }
            RebuildReportAfterCommit::dispatch();
        });
    }

    #[AtEnd]
    public function builtOnce(): bool
    {
        return count(Model::recorded('built')) === 1;
    }
}
