<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;

/**
 * One ShouldBeUnique / ShouldBeUniqueUntilProcessing job and its cache lock; each public method is one worker step
 * (calls run one at a time, which is what `tla php` checks).
 * Laravel 13.x commit 09afe3a:
 *   Foundation/Bus/PendingDispatch.php:204-224   dispatch acquires the lock
 *   Queue/Worker.php:621,726-743                 pop: markJobAsFailedIfAlreadyExceedsMaxAttempts (before the command is unserialized)
 *   Queue/CallQueuedHandler.php:144-149          then(): UntilProcessing lock released when the job passes the middleware
 *   Queue/CallQueuedHandler.php:89-91            call(): other jobs release the lock after the handler, unless released
 *   Queue/CallQueuedHandler.php:416-418          failed(): releases only if ! UntilProcessing
 *
 * Reductions: one job instance (the lock is a bool: "the cache lock exists"), a middleware that may release the job
 * is the method middlewareReleases(); the handler succeeding/throwing are handlerOk()/handlerThrows().
 */
final class UniqueUntilProcessingReducedFixed
{
    /** @var 'new'|'queued'|'reserved'|'running'|'gone' */
    private string $job = 'new';
    private bool $lockHeld = false;
    private int $attempts = 0;
    private bool $released = false;

    public function __construct(
        private readonly bool $untilProcessing,
    ) {
    }

    /** PendingDispatch::shouldDispatch -> UniqueLock::acquire; then Queue::push */
    public function dispatch(): void
    {
        if ($this->job !== 'new') {
            throw new \LogicException('already dispatched');
        }
        $this->lockHeld = true;
        $this->job = 'queued';
    }

    /** Queue::pop + Worker::process. $tries = 1 */
    public function pop(): void
    {
        if ($this->job !== 'queued') {
            throw new \LogicException('nothing to pop');
        }
        $this->attempts = $this->attempts + 1;
        $this->released = false;
        if ($this->attempts > 1) {
            // Worker.php:736-742 markJobAsFailedIfAlreadyExceedsMaxAttempts -> Job::fail(): delete(), then failed()
            $this->job = 'gone';
            // FIX (not in the original): release also for UntilProcessing; with the owner token UniqueLock::release() is
            // restoreLock($key, $owner)->release(), which cannot touch a lock taken by a newer dispatch
            $this->lockHeld = false;

            return;
        }
        $this->job = 'reserved';
    }

    /** A job middleware (WithoutOverlapping, RateLimited, ...) calls $job->release(): the lock stays (line 140 checks isReleased()) */
    public function middlewareReleases(): void
    {
        if ($this->job !== 'reserved') {
            throw new \LogicException('not reserved');
        }
        $this->released = true;
        $this->job = 'queued';
    }

    /** The job passes the middleware: then() closure, CallQueuedHandler.php:144-149 */
    public function middlewarePasses(): void
    {
        if ($this->job !== 'reserved') {
            throw new \LogicException('not reserved');
        }
        if ($this->untilProcessing) {
            $this->lockHeld = false;
        }
        $this->job = 'running';
    }

    /** The handler returns: call() lines 89-91 and 98-100 */
    public function handlerOk(): void
    {
        if ($this->job !== 'running') {
            throw new \LogicException('not running');
        }
        if (!$this->untilProcessing) {
            $this->lockHeld = false;
        }
        $this->job = 'gone';
    }

    /** The handler throws, tries exhausted: Worker::handleJobException -> Job::fail() -> failed() */
    public function handlerThrows(): void
    {
        if ($this->job !== 'running') {
            throw new \LogicException('not running');
        }
        $this->job = 'gone';
        if (!$this->untilProcessing) {
            $this->lockHeld = false;
        }
    }

    /**
     * Docs ("Unique Jobs"): the lock is released when the job finishes processing or fails all of its retry attempts;
     * UntilProcessing: when processing begins.  Either way, nothing may be left holding the lock once the job is gone.
     */
    #[Invariant]
    public function noLockWithoutJob(): bool
    {
        return !($this->job === 'gone' && $this->lockHeld);
    }
}
