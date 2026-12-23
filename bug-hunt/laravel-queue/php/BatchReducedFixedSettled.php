<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Illuminate\Bus\Batch::recordSuccessfulJob()/recordFailedJob() together with
 * DatabaseBatchRepository::decrementPendingJobs()/incrementFailedJobs() and UpdatedBatchJobCounts.
 * Laravel 13.x commit 09afe3a, src/Illuminate/Bus/{Batch,DatabaseBatchRepository,UpdatedBatchJobCounts}.php
 *
 * Changes against the original (each next to the line it replaces):
 *  - table row `batches` -> properties $pending, $failed, $failedIds   (DatabaseBatchRepository.php:130-165)
 *  - the SQL transaction + lockForUpdate is one method call here (calls run one at a time in `tla php`)
 *  - callbacks are counters ($thenCalls, $finallyCalls, $catchCalls)
 *  - $state[] is a ghost: where each job is in the queue ('queued' | 'done' | 'failed'), needed to state the property
 *  - retryFailed() models `queue:retry` / `queue:retry-batch` (RetryBatchCommand.php:57-62)
 */
final class BatchReducedFixedSettled
{
    private int $pending;
    private int $failed = 0;
    /** @var list<int> */
    private array $failedIds = [];
    private bool $finished = false;
    private bool $cancelled = false;
    private int $thenCalls = 0;
    private int $finallyCalls = 0;
    private int $catchCalls = 0;
    /** @var list<string> */
    private array $state;
    private bool $earlyFinally = false;

    public function __construct(
        private readonly bool $allowFailures,
    ) {
        $this->pending = 3;                                      // Batch::add -> incrementTotalJobs (DatabaseBatchRepository.php:116-123); 3 jobs
        $this->state = array_fill(0, 3, 'queued');               // CHANGED: array_fill needs a literal count
    }

    /**
     * Batch::recordSuccessfulJob() (Batch.php:242-275), called by CallQueuedHandler::call() after the handler returned
     * (CallQueuedHandler.php:93-96).
     *
     * @param int<0, 2> $jobId
     */
    public function recordSuccessfulJob(int $jobId): void
    {
        if ($this->state[$jobId] !== 'queued') {
            throw new \LogicException('this job is not being run');
        }
        $this->state[$jobId] = 'done';

        // decrementPendingJobs(): DatabaseBatchRepository.php:132-143 -- failed_jobs is copied unchanged (line 135)
        $this->pending = $this->pending - 1;
        if (in_array($jobId, $this->failedIds, true)) {          // FIX (not in the original): a failed job that now succeeded is no longer failed
            $this->failed = $this->failed - 1;
        }
        $this->failedIds = array_values(array_filter($this->failedIds, fn (int $id): bool => $id !== $jobId));
        $pendingAfter = $this->pending;
        $failedAfter = $this->failed;

        if ($pendingAfter === 0) {                               // Batch.php:258
            $this->finished = true;
            if ($this->thenCalls < 2) { $this->thenCalls = $this->thenCalls + 1; }   // saturates at 2: keeps the state space finite             // Batch.php:268 (then)
        }

        if ($pendingAfter - $failedAfter === 0) {                // Batch.php:272 allJobsHaveRanExactlyOnce()
            if ($this->finallyCalls < 2) { $this->finallyCalls = $this->finallyCalls + 1; }   // saturates at 2: keeps the state space finite
            if (in_array('queued', $this->state, true)) {        // ghost: a job has not run yet
                $this->earlyFinally = true;
            }
        }
    }

    /**
     * Batch::recordFailedJob() (Batch.php:355-388), called by CallQueuedHandler::failed() (CallQueuedHandler.php:424).
     *
     * @param int<0, 2> $jobId
     */
    public function recordFailedJob(int $jobId): void
    {
        if ($this->state[$jobId] !== 'queued') {
            throw new \LogicException('this job is not being run');
        }
        $this->state[$jobId] = 'failed';

        // incrementFailedJobs(): DatabaseBatchRepository.php:153-164 -- failed_jobs + 1 unconditionally (line 156)
        if (!in_array($jobId, $this->failedIds, true)) {         // FIX: count a job once (the original increments always, line 156)
            $this->failed = $this->failed + 1;
            $this->failedIds[] = $jobId;
        }
        $pendingAfter = $this->pending;
        $failedAfter = $this->failed;

        if ($failedAfter === 1 && !$this->allowFailures) {       // Batch.php:367
            $this->cancelled = true;
            $this->finished = true;
        }

        if ($failedAfter === 1) {                                // Batch.php:381 (catch)
            if ($this->catchCalls < 2) { $this->catchCalls = $this->catchCalls + 1; }   // saturates at 2: keeps the state space finite
        }

        if ($pendingAfter - $failedAfter === 0) {                // Batch.php:385
            if ($this->finallyCalls < 2) { $this->finallyCalls = $this->finallyCalls + 1; }   // saturates at 2: keeps the state space finite
            if (in_array('queued', $this->state, true)) {
                $this->earlyFinally = true;
            }
        }
    }

    /**
     * An operator retries a failed job: the job goes back to the queue, nothing in the batch row changes
     * (RetryCommand::retryJob() only does pushRaw()).
     *
     * @param int<0, 2> $jobId
     */
    public function retryFailed(int $jobId): void
    {
        if ($this->state[$jobId] !== 'failed') {
            throw new \LogicException('this job did not fail');
        }
        if (in_array('queued', $this->state, true)) {            // restriction of this variant: retry only once the batch has settled
            throw new \LogicException('batch still running');
        }
        $this->state[$jobId] = 'queued';
    }

    #[Invariant]
    public function failedMatchesIds(): bool
    {
        return $this->failed === count($this->failedIds);
    }

    /**
     * PendingBatch::finally(): "Add a callback to be executed after the batch has finished executing" (PendingBatch.php:210-219).
     */
    #[Invariant]
    public function finallyNeverRunsEarly(): bool
    {
        return !$this->earlyFinally;
    }
}
