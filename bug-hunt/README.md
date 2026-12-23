# Bug hunt in PHP frameworks

This page is about Laravel and Symfony. A third round looked at
[CakePHP, CodeIgniter, Laminas, Slim and Yii](more-frameworks/README.md), and there is a
[change with a test](pull-requests/README.md) for one bug of each project.

Coding agents (Claude Sonnet) were given TLA-PHP and the source of two frameworks, and
asked to look for bugs the way a developer's agent would: check the code, and follow
each counterexample back to the real lines. There were two rounds. In the first,
`tla php` could not read framework code yet, and four agents wrote models of it in
TLA+. In the second, two agents ran `tla php` on the real classes and on
applications written as the documentation teaches.

First round, models in TLA+:

- Laravel 13.x at commit 09afe3a: [cache, locks and limiters](laravel-locks/report.md),
  [queues and batches](laravel-queue/report.md)
- Symfony 8.3 at commit ceef123b: [RateLimiter, Lock and Semaphore](symfony-limits/report.md),
  [Messenger, Cache, Workflow and Scheduler](symfony-flow/report.md)

Second round, `tla php` on the PHP itself, same commits:

- Laravel: [11 classes and 30 scenarios](php-laravel/report.md)
- Symfony: [14 groups of classes and 24 scenarios](php-symfony/report.md)

**What this is worth.** The agents only read the frameworks. Afterwards every finding of
the two tables was reproduced on the real Laravel 13.48.0 and Symfony 8.2, with real
Redis and MySQL: [reproductions/](reproductions/README.md) has the scripts, a control for
nearly each, and [what they printed](reproductions/results.txt). That shows that it happens, not that
the maintainers see it as a bug. Some are [known to them](#known-upstream).
The names L1 to L14 and S1 to S6 are those of the scripts.

## Reproduced

| | Where | What happens |
| --- | --- | --- |
| L1 | Laravel `CallQueuedHandler::failed()` | A `ShouldBeUniqueUntilProcessing` job that fails before it starts (released by a middleware until its tries run out) keeps its unique lock. Without `uniqueFor` the lock never expires and later dispatches are dropped in silence. |
| L2 | Laravel `CallQueuedHandler`, missing model | When the command cannot be unserialized because its model was deleted, the exception comes before the unique lock is released. |
| L3 | Laravel `DatabaseBatchRepository::decrementPendingJobs()` | Retrying a failed job of a running batch does not lower `failed_jobs`, so `finally` runs while jobs are still pending. |
| L4 | Laravel `DebounceLock` | The timestamp behind `maxWait` expires with the lock's own lifetime, so a longer `maxWait` is never enforced. |
| L5 | Laravel `FileStore::getPayload()` | It deletes an expired file without a lock, and may delete the one that another process just wrote: two owners of one `FileLock`. |
| L6 | Laravel `RateLimiter::increment()` | Two first hits of a window at the same time: one overwrites the other, and the count is too low. |
| L7 | Laravel `ArrayLock` | An expired lock is still locked, owned and released with success, unlike with Redis. (A `DatabaseLock` says that it is not locked, but `release()` still answers true.) Tests use this driver. |
| L8 | Laravel `Cache::memo()->add()` | It reads the value remembered for the request, so it returns true over a value that another process added. |
| L9 | Laravel `DatabaseStore::increment()` | It counts on from an expired row that was not deleted yet. |
| L10 | Laravel limiters | `block($seconds)` compares whole seconds and may give up almost a second early; a Redis funnel with `limit(0)` lets two through; `availableIn()` may be 0 while the key is still blocked. |
| S1 | Symfony `DeduplicateMiddleware` with `BatchDispatcher` | A message that is collected but never sent, because a later one failed, keeps its lock. Sending it again is dropped in silence until the lock expires (300 seconds by default). |
| S2 | Symfony `DeduplicateMiddleware` with the outbox | A transaction that rolls back keeps the lock; and the worker that relays the message releases it while the message still waits in the real queue, so a duplicate gets in. |
| S3 | Symfony `AbstractTagAwareAdapter` | `deleteItem()` at the same time as a `save()` of the same key can leave an item that its tag does not list: `invalidateTags()` misses it until it expires. |
| S4 | Symfony `Lock::acquire()` | A failed attempt to take again, or promote, a lock that is held changes the lifetime that the key reports, which may then outlive the lock. |
| S5 | Symfony `Semaphore::acquire()`, `refresh()` | The lifetime starts after the store answered, and the store's before: the semaphore may report that it is held after its place was given to another. `RedisStore::exists()` ignores the expiry. |

Found by `tla php` in the second round:

| | Where | What happens |
| --- | --- | --- |
| L11 | Laravel `ArrayStore::touch()` | It rebuilds the storage with `array_merge()`, which renumbers integer keys. After `touch()` of any key, items stored under keys such as `'1'` are lost, or answer for each other. |
| L12 | Laravel `Container::bind()` | It drops the alias from one of two lists that must agree. A contextual binding may then still be found through the old alias. Minor. |
| L13 | Laravel `MessageBag::add()` | It compares loosely: after `'10'`, the message `'1e1'` is taken for a duplicate and dropped. Minor. |
| L14 | Laravel `DatabaseTransactionsManager` | Callbacks registered for after the commit inside a nested transaction run before those that the outer one registered earlier. Perhaps intended; its tests only promise an order within one transaction. |
| S6 | Symfony `Stopwatch::stopSection()` | Without an open section it fails with `Event "__section__" is not started.`; the message written for that case can never be reached. Cosmetic. |

`firstOrCreate()` inside a transaction at MySQL's default isolation (repeatable read)
throws `UniqueConstraintViolationException` although the row exists, when another request
created it after the transaction's first read. At read committed it returns the row.

The reports have more findings, less certain or by design, and what was checked
and found correct, with the bounds of each model.

## Known upstream

The issues and pull requests of both projects were searched on 23 December 2026. Others had
found many of the same bugs, before or after this hunt:

| | |
| --- | --- |
| Fixed | L1 (in Laravel 14, [#61986](https://github.com/laravel/framework/pull/61986)), the early release of S2 ([#70008](https://github.com/symfony/symfony/pull/70008)) |
| A change is open | S1 ([#70007](https://github.com/symfony/symfony/pull/70007)) |
| A change was closed without being merged | L2 ([#62947](https://github.com/laravel/framework/pull/62947), a similar case), L4 ([#61548](https://github.com/laravel/framework/pull/61548)), L7 ([#61557](https://github.com/laravel/framework/pull/61557)), L8 ([#61556](https://github.com/laravel/framework/pull/61556)), L9 ([#61795](https://github.com/laravel/framework/pull/61795)), L11 ([#59089](https://github.com/laravel/framework/pull/59089)), L13 ([#62085](https://github.com/laravel/framework/pull/62085)) |
| Nothing was found | L3, L5, L6, L10, L12, L14, S3, S4, S5, S6 |

There is a change for [L5](pull-requests/laravel.md) and for [S4](pull-requests/symfony.md).
For L3, to lower `failed_jobs` is not enough: `finally` would then run a second time when
a job is retried after the batch ended.

## Repeating it

Each folder has the models with their configurations. These scripts run them all;
`TLC_JAR` names a `tla2tools.jar` for those that compare with TLC.

```bash
bug-hunt/laravel-locks/reproduce.sh
sh bug-hunt/symfony-limits/run-all.sh quick
bug-hunt/symfony-flow/dedup/matrix.sh
```

`bug-hunt/run-php.sh` runs the second round and explains how to get the frameworks,
which are not in this repository.

The commands for the queues are in their report. Some state counts at a violation
differ from those in the reports, which were written with an older TLA-PHP.

## What the hunt changed in TLA-PHP

- The checks of names, arity and unary minus that SANY makes were missing.
- Finite sets such as `Nat \cap {1, 2}` were printed without computing them.
- `[f EXCEPT ![i] = e]` with an index outside the domain changed nothing in silence.
  It is now a warning, or an error when the types differ, as in TLC.
- A search that may never end now says that a CONSTRAINT is missing.
- Every real class was refused by `tla php` at first. The most common reasons set the
  order of part 3 in the [roadmap](../ROADMAP.md).
- The second round found wrong answers of `tla php` itself: errors of PHP that ended in
  "No error found", `array_push($a, ...$b)` that did nothing, and stand-ins that differed
  from the frameworks in nested `DispatchAfterCurrentBusStamp`, retries of messages,
  `$save = false`, after-commit callbacks, and `Lock::block()`. The reports describe the
  version before those were fixed, so some of their verdicts differ from today's.
