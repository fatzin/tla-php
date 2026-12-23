# Laravel queues, batches, scheduler: bug hunt with TLA-PHP

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

Target: Laravel 13.x, commit 09afe3a (`laravel`).
Tool: TLA-PHP as it was on 2026-12-21, before the changes this hunt led to, real TLC for cross-checks.
My directory: `bug-hunt/laravel-queue` (call it `$D`; `$T` = `bin/tla`).

**Nothing was executed**: the Laravel sources were only read and fed to the TLA-PHP parser. Every verdict below
is "by reading" + a model. None of it was reproduced by running Laravel.

Paths below are relative to `src/Illuminate/`.

Pieces I looked at: (1) batch counters and callbacks, (2) unique-job locks, (3) debounce, (4) `Batch::add()` racing the end of
a batch, (5) read-only: DatabaseQueue, RedisQueue + LuaScripts, Worker, middleware, FailoverQueue, scheduler mutexes/pause.

---------------------------------------------------------------------------------------------------------------------

## Findings

### F1. `ShouldBeUniqueUntilProcessing`: lock stays forever if the job fails before processing began
Verdict: **CONFIRMED BY READING** (every step traced in the real source; model + reduced PHP class agree; not reproduced by running).

Where: `Queue/CallQueuedHandler.php:416-418`
```php
if (! $this->commandShouldBeUniqueUntilProcessing($command)) {
    $this->ensureUniqueJobLockIsReleased($command);
}
```
(in `failed()`), together with `Queue/Worker.php:621-623,726-743` (job failed at pop, before it is fired) and `Queue/Jobs/Job.php:184-227`.

Scenario (`$tries = 1`, class implements `ShouldBeUniqueUntilProcessing`, `uniqueFor` not set, a middleware that may `release()`: `WithoutOverlapping`, `RateLimited`, `Skip`/custom):
1. `PendingDispatch::shouldDispatch()` (`Foundation/Bus/PendingDispatch.php:202-224`) -> `UniqueLock::acquire()` takes the lock, owner token stored in the job.
2. Attempt 1: `CallQueuedHandler::dispatchThroughMiddleware()` (129-159). The middleware releases the job and never calls `$next`, so the `then()` closure (the only place that releases an UntilProcessing lock, lines 144-149) does not run. The `finally` closure (139-143) correctly keeps the lock because `isReleased()`.
3. Attempt 2: `Worker::process()` line 621 -> `markJobAsFailedIfAlreadyExceedsMaxAttempts()` (726-743): attempts 2 > 1 -> `failJob()` -> `Job::fail()` -> `delete()` (219) -> `failed()` (221) -> `CallQueuedHandler::failed()`.
4. `failed()` skips the release because the command is UntilProcessing (416-418). Nobody else releases the lock (grep over `src/Illuminate`: `UniqueLock::release` is called from `CallQueuedHandler.php:249` (via `call()` and `failed()`), `PendingDispatch.php` (push failed), `Queue.php` (rollback), `Events/Dispatcher.php`, `Schedule.php`; there is no `JobFailed` listener that releases locks).
5. The job is gone, the lock is held. With `uniqueFor` = 0 (the default, `UniqueLock.php:39-41`) it never expires: every later `dispatch()` of the same unique id is silently skipped (`UniqueJobSkipped`).
The same end state is reached without middleware: a worker crash/timeout in attempt 1 *before* the middleware chain passes, then attempt 2 fails at pop.
Plain `ShouldBeUnique` does not have the problem (its `failed()` releases the lock): in the model it holds (`UP_FALSE_TRUE.cfg`, no error).

Property (source): after the job is gone nothing may hold its lock. The repo's tests show the intent: `tests/Integration/Queue/UniqueJobTest.php:104 testLockIsReleasedForFailedJobs`, `...:161 testLockCanBeReleasedBeforeProcessing`, and the changelog entries "Release the unique lock when pushing a job fails" (#62010, #62083...). No test covers "UntilProcessing job that never started processing and then fails": `tests/Integration/Queue/UniqueUntilProcessingJobTest.php` only has the release-once-then-succeed cases.
How likely: needs UntilProcessing + finite `$tries` + a middleware that releases (or a crash before the middleware) for more attempts than `$tries`. `RateLimited` + `$tries = 3` is a realistic combination. Consequence is silent: no job, no error, no future dispatch.
Fix: in `failed()` release also for UntilProcessing when the command has an owner token (`UniqueLock::release` then uses `restoreLock($key, $owner)->release()`, which cannot free a lock of a newer dispatch; that is why the ownerless case may stay skipped). My reduced class with that change holds (`php/UniqueUntilProcessingReducedFixed.php`).

Files / commands:
```
cd $D/unique
XDEBUG_MODE=off php ../../tla-php/bin/tla check UniqueJobUP.tla -config UP_TRUE_TRUE.cfg -deadlock   # violated, depth 8
XDEBUG_MODE=off php ../../tla-php/bin/tla check UniqueJobUP.tla -config UP_TRUE_FALSE.cfg -deadlock  # holds (201 states)
XDEBUG_MODE=off php ../../tla-php/bin/tla check UniqueJobUP.tla -config UP_crash.cfg -deadlock       # crash variant, violated
cd $D/php
XDEBUG_MODE=off php ../../tla-php/bin/tla php UniqueUntilProcessingReduced.php        # violated, 5 steps
XDEBUG_MODE=off php ../../tla-php/bin/tla php UniqueUntilProcessingReducedFixed.php   # No error found
```
TLC agrees with TLA-PHP on all four `.cfg` (same trace, 71/54, 201/109, 179/122, 63/46 states).

### F2. `debounce maxWait` longer than the cache TTL is never enforced
Verdict: **CONFIRMED BY READING** (+ model, TLC cross-checked; not reproduced by running).

Where: `Bus/DebounceLock.php:152` (`$ttl = max($debounceFor * 10, 300)`), `:154` (owner key `put` with that ttl on every dispatch), `:167-191` `maxWaitExceeded()`: the `first_dispatched_at` key is written **only when absent** (`:177-180`), with the same `$ttl`.
Scenario: `#[DebounceFor(30, maxWait: 600)]` (the shape used in the framework's own test `tests/Integration/Queue/DebouncedJobTest.php:562`). Events keep arriving every <30 s.
1. t=0 first dispatch: timestamp key written, expires at t=300.
2. Each later dispatch finds the key, `elapsed < 600` -> no force.
3. At t>=300 the key is gone; the next dispatch takes the `is_null` branch (`:177`), writes a new timestamp and returns false. `elapsed` can never exceed 299, so `elapsed >= 600` never holds.
4. The job keeps being superseded forever (starvation) although the attribute says "maximum number of seconds the job can be deferred before it is forced to run" (`Queue/Attributes/DebounceFor.php:11-14`).
It also fails for `maxWait == ttl` and above (model: `Mw20.cfg` violated with ttl 20, `Short.cfg` maxWait 12 holds). In real units: any `maxWait >= max(10 * debounceFor, 300)` seconds, i.e. for `debounceFor <= 30` any `maxWait >= 5 minutes`.
How likely: realistic ("debounce 10 s, but at least once every 15 minutes"). Same code serves queued listeners (`Events/Dispatcher.php:705-712`).
Fix: store `first_dispatched_at` with `max($ttl, $maxWait + $debounceFor)`; the model with that change holds (`LongFixed.cfg`).

Files / commands:
```
cd $D/debounce
XDEBUG_MODE=off php ../../tla-php/bin/tla check Debounce.tla -config Long.cfg -deadlock       # violated (maxWait 25 > ttl 20), depth 59
XDEBUG_MODE=off php ../../tla-php/bin/tla check Debounce.tla -config Short.cfg -deadlock      # holds (3,723 states)
XDEBUG_MODE=off php ../../tla-php/bin/tla check Debounce.tla -config LongFixed.cfg -deadlock  # holds with the longer ttl (10,252 states)
```
(TLC: identical results and counts, e.g. 11978/10453 for `Long.cfg`.) `San.cfg` (claim "nothing ever runs") is violated, so jobs do run in the model.

### F3. `finally`/`failed_jobs` are wrong when a failed batch job is retried while the batch is still running
Verdict: **CONFIRMED BY READING** for the counters; the early `finally` needs the retry to happen while other jobs are still unprocessed (not reproduced by running).

Where: `Bus/DatabaseBatchRepository.php:130-144` (`decrementPendingJobs`: line 135 copies `failed_jobs` unchanged, line 136 removes the id from `failed_job_ids`), `:151-165` (`incrementFailedJobs`: line 156 `failed_jobs + 1` unconditionally, line 157 de-duplicates only the id list), `Bus/UpdatedBatchJobCounts.php:35-38` (`pending - failed === 0` is "all jobs have run exactly once"), `Bus/Batch.php:272,385` (finally), `Queue/Console/RetryBatchCommand.php:57-62` and `RetryCommand::retryJob` (only `pushRaw`, the batch row is not touched).
Scenario (batch A, B, C; `allowFailures()` or not):
1. A fails for good: `recordFailedJob` -> `failed_jobs=1, failed_job_ids=[A], pending=3`.
2. Operator runs `queue:retry-batch`. A runs again and succeeds: `recordSuccessfulJob` -> `pending=2`, `failed_jobs` still 1, ids `[]`.
3. B succeeds: `pending=1`, `failed_jobs=1` -> `1 - 1 === 0` -> `finally` callbacks run while C has not run.
Variant: A fails, is retried and fails again: `failed_jobs=2` but `failed_job_ids=[A]`; the next success makes `pending - failed` hit 0 early.
Also certain: after a retried job succeeds, `failed_jobs` (`Batch::failedJobs`, `hasFailures()`) stays > 0 while `failedJobIds` is empty.
Because `pending - failed` falls by exactly 1 on every recorded event, `finally` fires exactly once, at the N-th event, so a retry event that happens before every job has been recorded once makes it early; it is never lost (model: `FinallyNotMissed`, `FinallyAtMostOnce` hold).
Property (source): `PendingBatch.php:210-216` "Add a callback to be executed after the batch has finished executing"; `UpdatedBatchJobCounts.php:31-38`. `failed_jobs` should equal `count(failed_job_ids)` (the code removes ids on success, so it plainly means "currently failed").
How likely: retry while the batch is still running (`queue:retry-batch`, Horizon retry button) on a long batch: occasional. The stale `failed_jobs` after a retry is certain.
Fix: keep `failed_jobs = count(failed_job_ids)` (increment only if the id is new, decrement when it leaves the list). My reduced class `php/BatchReducedFixedSettled.php` holds. A retry *mid-flight* needs one more thing: that class with retries allowed at any time still fails (`php/BatchReducedFixed.php`: A fails, retry A, C succeeds -> finally while A is queued), because nothing tells the batch that A is back in the queue; `queue:retry` of a batched job would have to remove its id from `failed_job_ids` at push time.

Files / commands:
```
cd $D/batch
XDEBUG_MODE=off php ../../tla-php/bin/tla check BatchCounters.tla -config RetryOkOnlyA.cfg      # NoEarlyFinally violated, 17 steps
XDEBUG_MODE=off php ../../tla-php/bin/tla check BatchCounters.tla -config inv_FailedCountMatchesIds.cfg -deadlock
cd $D/php
XDEBUG_MODE=off php ../../tla-php/bin/tla php BatchReduced.php               # finallyNeverRunsEarly violated, 5 calls
XDEBUG_MODE=off php ../../tla-php/bin/tla php BatchReducedSettled.php        # retry only after the batch settled: failedMatchesIds violated
XDEBUG_MODE=off php ../../tla-php/bin/tla php BatchReducedFixedSettled.php   # No error found
```
TLC agrees on the trace (same 17 actions).

### F4. `failed()` cannot release a unique lock when the command cannot be unserialized (missing model)
Verdict: **CONFIRMED BY READING** for the code path; needs a deleted model (not reproduced by running).

Where: `Queue/CallQueuedHandler.php:404-410`: `getCommand($data)` throws `ModelNotFoundException`; the catch records the batch failure and rethrows; it does not call `ensureUniqueJobLockIsReleasedViaContext()` (that exists, lines 341-365, but is called only from `handleModelNotFound()` at 323, i.e. only on the `call()` path).
Scenario: unique job with `SerializesModels`; the job reaches `failed()` without having been unserialized in this attempt (fails at pop because attempts are used up by crashes/timeouts, `Worker.php:621`; or the model is deleted while the last attempt runs and the handler then throws, `Worker.php:680-691` -> `Job::fail`). `failed()` -> `getCommand()` -> exception -> lock never released.
Property: same as F1. `tests/Integration/Queue/UniqueJobTest.php:212 testLockIsReleasedOnModelNotFoundException` covers only the `call()` path; `CallQueuedHandlerTest.php:177-196` tests `failed()` + missing model for the batch only.
How likely: low impact when the unique id is derived from the deleted model (the stuck lock then guards nothing); real when the id is shared (per user, per tenant).
Fix: call `ensureUniqueJobLockIsReleasedViaContext()` in that catch (the context is hydrated from the payload by the `JobProcessing` listener, `Log/Context/ContextServiceProvider.php:53-55`, which `Worker::process()` raises first, line 619, so it is available on the pop-time failure path too).
Files: `unique/UniqueJob.tla`, `unique/Vanish.cfg` (`ModelMayVanish = TRUE`):
`cd $D/unique; XDEBUG_MODE=off php ../../tla-php/bin/tla check UniqueJob.tla -config Vanish.cfg -deadlock` -> `NoStuckLock` violated (depth 8). TLC same.

### F5. A `ShouldBeUnique` job queued without `UniqueLock::acquire` force-releases somebody else's lock
Verdict: LIKELY (code path traced; consequence depends on mixing dispatch styles).

Where: `Bus/UniqueLock.php:67-85` (no owner -> `$cache->lock($key)->forceRelease()`), `Bus/Batch.php:190-197` + `Queue/DatabaseQueue.php:356-408` (`bulk()` takes no lock; `Queueable::$uniqueLockOwner` stays `''`), `Queue/CallQueuedHandler.php:89-91,246-251`.
Scenario: class `X implements ShouldBeUnique`. `X::dispatch(id)` holds the lock (owner o). `Bus::batch([new X(id)])` (or `Bus::dispatch`, `Queue::push`) queues a second instance without taking the lock. When the batched instance finishes, `ensureUniqueJobLockIsReleased()` calls `forceRelease()` on the key held by o -> a third `dispatch` succeeds while the first instance is still queued. Two instances then run for the same unique id.
Property: with owner tokens, "a job never frees a lock it does not hold" (`NoForeignRelease`). It holds for token holders (3 instances, TTL, 1 crash, vanishing model: 76,117 states, no error, `Foreign_FALSE.cfg`) and fails for the ownerless case (`Foreign_TRUE.cfg`, depth 6).
How likely: needs mixed dispatch of the same unique class. The `#61234` changelog item ("Don't force release a unique lock the job never acquired") appears to have fixed only the rollback callback in `Queue.php:447-461` (the `$owner === ''` early return); the worker-side release still force-releases.
Fix: release only when the owner token is non-empty (the ownerless branch exists for payloads queued before owner tokens).

### F6. Batch bookkeeping is not idempotent: crash or exception after the decrement loses `then`/`finally`
Verdict: LIKELY / by design (at-least-once), model-confirmed.

Where: `Queue/CallQueuedHandler.php:93-100` (record success, *then* `delete()`), `Bus/Batch.php:242-275`, `DatabaseBatchRepository.php:130-144` (decrement does not remember which job ids were counted).
Scenario: last job of the batch: `decrementPendingJobs` commits (`pending=0`); the worker dies or an exception is thrown before `then`/`finally` ran: `markAsFinished` (`Batch.php:259`), the `BatchStarted`/`BatchFinished` events (`:250,264`, not wrapped in try/catch, unlike the user callbacks in `invokeHandlerCallback`), or `fresh()` (`:292`). The job was not deleted, so it is released/redelivered, runs again, decrements again: `pending=-1`. `then` needs `=== 0`, `finally` needs `pending - failed === 0`: neither fires, `finished_at` is null forever. Same effect for any job run twice because `retry_after` < runtime (documented requirement).
In the failure path the order is the reverse (`Job::fail` deletes at `Job.php:219` before `failed()` at `:221`), so a crash in between loses the batch failure record, the chain `catch` callbacks and the unique lock release (F-note).
Fix idea: have the decrement remember counted job uuids (it already receives `$jobId`), or make `recordSuccessfulJob` the last step before `delete()` with idempotent callbacks.
Files: `cd $D/batch; XDEBUG_MODE=off php ../../tla-php/bin/tla check BatchCounters.tla -config Crash.cfg -deadlock` -> `FinallyNotMissed` violated, 17 steps (TLC same).

### F7. Empty batch never finishes; a `ChainedBatch` with no jobs silently stops the chain
Verdict: LIKELY (reading only; I found no test or guard in the repo).
Where: `Bus/PendingBatch.php:355-376` (`dispatch()` -> `store` + `add([])`), `Bus/Batch.php:158-201`, `Bus/ChainedBatch.php:123-127` (the rest of the chain is dispatched from the nested batch's `finally`). With zero jobs no job ever calls `recordSuccessfulJob`, so no callback runs; `pending_jobs=0`, `finished_at=NULL`.
Likelihood: when the job list is built dynamically (`Bus::chain([Bus::batch($items), $next])` with `$items = []`).
Fix: in `dispatch()` mark an empty batch finished and run `then`/`finally`, or dispatch the continuation directly.

### F8 (minor). Smaller observations, by reading
* `Console/Scheduling/CallbackEvent.php:74-83` + `Event.php:142-148`: a repeat skipped because of `withoutOverlapping` returns early from `Event::run()` without resetting `$this->exception`/`$this->result`; `CallbackEvent::run()` then rethrows the **previous run's** exception, so a skipped run is reported as `ScheduledTaskFailed`. Needs a sub-minute callback event, an earlier failure in the same process and a mutex held by another process. (`skippedBecauseOverlapping` is meant for listeners; that part is by design.)
* `Console/Scheduling/CacheEventMutex.php:75-86` `forget()` is `forceRelease()` (no owner). A run that outlives `expiresAt` frees the lock of the run that replaced it. Documented trade-off of the `expiresAt` argument; the SIGTERM handler installed by `Event::ensureMutexIsReleasedOnSignal()` (`Event.php:893-910`) is never removed, so a late SIGTERM in the same process also force-releases it. Tiny window.
* `Queue/FailoverQueue.php:253-256`: `pop()` only reads `connections[0]`; jobs pushed to a later connection are never popped by a worker on the failover connection. Probably intended (the default list ends with `deferred`), flagged for completeness.
* `Queue/Middleware/RateLimitedWithRedis.php:25-37`: with several limits, the first `acquire` is consumed even if the second fails (job released without running). Cache version (`RateLimited::handleJob`) is check-then-hit, not atomic (documented cache-limiter behaviour).
* `Queue/Worker.php:298-300` vs `:374-376`: the `SIGALRM` timer stays armed during `--rest` sleeps; if `job time + rest >= timeout` the worker is killed after the job finished and a `JobTimedOut` event is raised for a deleted job (guarded: `Job::fail` returns if `isDeleted()`).

---------------------------------------------------------------------------------------------------------------------

## Checked and found correct (bounds)

* Batch counters (`batch/BatchCounters.tla`, 3 jobs, any success/failure outcome, up to 1 operator retry per job, no crashes, `AllowFailures` TRUE): `ThenAtMostOnce`, `FinallyAtMostOnce`, `NoEarlyThen`, `FinallyNotMissed` hold: 644,576 states generated / 248,064 distinct, depth 40, identical to TLC. `NoEarlyFinally` and `FailedCountMatchesIds` fail (F3).
* `Batch::add()` vs end of batch (`batchadd/BatchAdd.tla`): add from *inside* a running batch job is safe (`FinishedMeansNothingPending`, `ThenAtMostOnce`, `ThenNotEarly` hold, 29 distinct states); add from outside breaks all three (known: docs allow adding only from inside a job of the batch; I did not re-read the docs, I rely on memory for that sentence).
* Unique lock lifecycle without crash/TTL/ownerless/vanishing model (`UniqueJob.tla`, 2 instances, `Tries` 1 and 2): lock released on success, retry, release, failure; owner tokens never free another dispatch's lock (F5 file, 76,117 states).
* Redis `LuaScripts` by reading: `pop` stores the attempt-incremented copy in `reserved`, `RedisJob::attempts()` adds 1 to the original payload, `release`/`migrateExpiredJobs` move that copy, so attempts are counted once per pop; a stale worker's `zrem` of an old reserved string cannot delete a re-reserved copy (unlike `DatabaseQueue::deleteReserved`, which deletes by id, `DatabaseQueue.php:629-636`; harmless unless `retry_after` < runtime, which is documented).
* `DatabaseQueue`/`Worker` attempts: at most `$tries` executions even with crashes (attempt counted at pop, `markJobAsFailedIfAlreadyExceedsMaxAttempts` before `fire()`), by reading. `retry_after` must be strictly greater than the effective timeout (`reserved_at` is an integer second); nothing validates it (`config/queue.php` defaults 90 vs 60).
* `Batch::recordSuccessfulJob/recordFailedJob` ordering of `cancel`/`catch`: `catch` only on the first failure (`failedJobs === 1`) holds in the model.
* Scheduler: `onOneServer` key = event mutex name + `Hi` with a 3600 s lock, memoised per process (`Schedule.php:445-448`), so sub-minute repeats of the winner are not blocked; `schedule:pause` flag read per run/loop (`ScheduleRunCommand.php:114,246`). No bug found by reading.

## TLA-PHP problems

**Refused real files (`tla php` on 32 files of my area; `raw/*.txt` has every message).** Total 170 messages. Not a single file was accepted, so the PHP route needed hand reductions (`php/*.php`).
* "Declare the native type of property $x: the translation needs to know what it holds": 99 (+7 for parameters). Laravel declares most properties with PHPDoc only (`@var Foo`).
* "The static property $x is not supported: it is shared by every object": 13 (all in `Worker.php`).
* "The type Illuminate\...\X of parameter $x is not supported: no enum with this name was found": 12; "...only enums are, not other objects": 4 (constructor-injected collaborators in every class).
* "Traits are not supported": 11 files. "X extends Y: inheritance is not supported": 8 (DatabaseQueue, RedisJob, DatabaseJob, FailoverQueue, DeferredQueue, ...).
* "The translation needs to know what the array in property holds": 3; "type mixed of parameter": 2; "X::__get()/__wakeup()/__unserialize() is not supported": 4; "has no properties" / "is abstract": 4 (`LuaScripts`, `SkipIfBatchCancelled`, `Job`).
* Declaration-level refusals hide everything below them: I never got to see which statement-level constructs `Batch.php` or `CallQueuedHandler.php` would be refused for. With `php/Probe.php` I measured those: `try/catch/finally` ("An exception ends the call in the model; it cannot be caught inside the class"), closures with `use`, `array_diff`, `array_unique`, `sprintf`, string concatenation ("Strings can be compared and stored, not built"), `instanceof`, `?:`, order-dependent `foreach` over a map. Accepted: `??=`, `match`, `array_values`, `self::` static calls, spread `[...$a, 1]`.
* Only the **first** problem of each method is reported (`Probe.php:49` hides `array_unique` on line 50): fix-one-see-next cycles.

**Modelling limits that mattered.** `tla php` runs calls one at a time, so crashes between two statements, two workers interleaved inside one method, TTL expiry and clocks cannot be expressed on a real class; I had to cut each method into one method per statement group by hand (as `UniqueUntilProcessingReduced`) or go to TLA+. A step/interleave mode (`#[Atomic]` boundaries or `--interleave`) and an environment-action attribute (`#[Environment]` for tick/expire/crash) would remove most of that work. Try/catch/finally is the core of queue code (`Job::fail`, `Worker::handleJobException`) and is refused.

**Bugs / doubts about results**
* Early-stopped runs have other state counts than TLC, same trace and depth. `batch/BatchCounters.tla -config RetryOkOnlyA.cfg`: TLA-PHP 4294 generated / 1817 distinct / 224 left; TLC 4402 / 1853 / 200. Complete runs match exactly (`Full.cfg`: 644,576 / 248,064 for both; `unique/*`, `debounce/*`: all equal). DieHard (shipped fixture) matches at the violation too. Not reduced further; probably the order in which successors of a level are enumerated.
* No bug in verdicts: all 20+ runs I compared (violations and complete) agree with TLC.

**Confusing messages**
* `tla php`: "The property $state is array<int, string>, but gets list<string>" for `array_fill(0, 3, 'x')` does not say the fix is to declare `@var list<string>` (`php/BatchReduced.php`). "Only array_fill(0, <a literal count>, ...) is supported" is clear.
* `tla check` with a misparenthesised `IF c THEN a ELSE b /\ x'` gives "Successor state is not completely specified ... variable is not defined: pc1": same text as TLC, but it points at the action, not at the ELSE that swallowed the conjunct.

**Missing**
* No warning for unbounded counters: `php/BatchReducedFixedSettled.php` before I made the call counters saturate ran past 1,982,202 states generated in 120 s with only `Progress(...)` lines and was killed by `timeout`. A hint like "int property grows without bound; add a cap or #[Range]" would help. (Properties are checked only for ranges from PHPDoc; an unbounded `+ 1` is not noticed.)
* `array_fill` with a non-literal count, `array_diff`, `array_unique`, `sprintf`, string building, `try/catch`, traits.

**Slow cases**
* `batch/BatchCounters.tla -config Full.cfg -deadlock`: 644,576 states generated, 248,064 distinct, 1 worker: TLA-PHP 16.9 s, TLC (SerialGC) about 2 s (8x). `unique/Foreign_FALSE.cfg`: 358,926 / 76,117 in 4.0 s. Everything else under 1 s.

## What to support next (from this area)
1. Object-typed properties/constructor params as opaque "ports" (repository, cache, queue) with a declared abstract model; 99+16 of the 170 messages are this.
2. try/catch/finally; static properties as constants; traits and single inheritance by flattening.
3. Statement-level atomicity control + crash/expiry environment actions (see above).
4. Report all problems of a file at once, not one per method.
