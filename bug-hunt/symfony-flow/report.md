# Symfony flow hunt (Workflow, Messenger, Cache, Scheduler) with TLA-PHP

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

> Files named below in `refusals/`, `tla-php-problems/` and `diff/`, and the edited copies of
> Symfony's `Marking.php` (`MarkingReal*.php`, `MarkingMutant.php`), were left out of this repository.

Sources: Symfony 8.3 at ceef123b (`symfony`), paths below are
relative to `src/Symfony/Component/`. TLA-PHP is the version of 2026-12-21, before the changes this hunt led to.
**Nothing was executed: no framework code was run. Every "CONFIRMED BY READING" means that I replayed the steps on the
real lines, "not reproduced by running".** All models are in `bug-hunt/symfony-flow`
(called `$D` below), checked with TLA-PHP and, for every run, with the real TLC (same verdict, same state counts).

`T=bin/tla` and `XDEBUG_MODE=off timeout 120 php $T ...`.

## Summary of findings

| # | Finding | Verdict | Likelihood / impact |
|---|---------|---------|---------------------|
| F1 | `DeduplicateMiddleware` + `BatchDispatcher`: locks of messages that were deferred but never sent are never released; the re-dispatch is silently dropped | CONFIRMED BY READING | plausible, silent message loss for the TTL (300 s default) |
| F2 | `DeduplicateMiddleware` + outbox: (a) a rolled back transaction leaves the lock, the retry is silently dropped; (b) the relay worker releases the lock while the message is still waiting in the target queue | CONFIRMED BY READING | (a) plausible, silent loss; (b) duplicates; no test mixes them |
| F3 | `onlyDeduplicateInQueue` + retry: a retried message waits in the queue without a lock | CONFIRMED BY READING, intent unclear | duplicates in the queue |
| F4 | `AbstractTagAwareAdapter` family (Redis, Pdo, ...): `deleteItem()` racing with `save()` of the same key leaves an item that its tag set does not know; `invalidateTags()` never removes it | CONFIRMED BY READING | rare window (one round trip), long effect (Redis default TTL is 100 days) |
| F5 | `TagAwareAdapter`: a value computed before `invalidateTags()` and saved after it is valid again | LIKELY (inherent to the design, not documented in this checkout) | any slow callback on data that changes |
| F6 | Redis transport: only the oldest pending entry is examined for claiming, so a long running live message blocks the recovery of messages of dead consumers | LIKELY, tested as intended | low severity, a delay |
| F7 | Workflow: a marking with no token means "new subject": a transition with no output (component API) restarts the subject at the next `can()` | CONFIRMED BY READING | very low: the bundle config forbids a transition without `to` |
| F8 | Scheduler + dedup: dedup covers a message only while it waits or is handled; a crash between send and checkpoint save after the message was handled runs it twice | KNOWN/DOCUMENTED (tests assert at-least-once) | by design |

Also: 5 divergences of TLA-PHP from SANY (it accepts specs that SANY rejects), see "TLA-PHP problems".

---

## F1. Dedup lock leaks with `BatchDispatcher` (silent loss on re-dispatch)

- Where: `Messenger/Middleware/DeduplicateMiddleware.php:37-45,50-60`; `Messenger/Middleware/SendMessageMiddleware.php:91` (`BatchStamp::defer()`);
  `Messenger/Transport/Sender/BatchCollector.php:49-66,94-160`; `Messenger/BatchDispatcher.php:64-76`.
- Scenario (3 steps in the model `batch_*`):
  1. `BatchDispatcher::dispatch([m1, m2])`, each with `new DeduplicateStamp('k1')`. `BatchCollector::dispatch()` (:58) runs the whole bus: `DeduplicateMiddleware`
     acquires the lock (:43), then `SendMessageMiddleware` sees the `BatchStamp`, `defer()` returns true (:91) and the envelope returns **without being sent**.
     The middleware treats a normal return as "sent" and keeps the lock (:50-71).
  2. Either a later message of the batch throws in the bus (`BatchCollector::dispatch` only unsets the failing id, :59-62; `BatchDispatcher::run` does not call `flush()`
     when the callback throws, :68-75, documented at :35 "none of the messages is sent"), or `flush()` throws `BatchSendFailedException` (:153-157; transport down).
  3. Nobody releases the locks of the unsent messages. `ReleaseDeduplicationLockOnFailureListener` only listens to worker failures.
     The caller fixes the problem and dispatches again (the exception tells which ones failed): `DeduplicateMiddleware.php:43-45`
     `if (!$lock->acquire()) return $envelope;` drops the message, no exception, no log.
- Consequence: the message is never sent, until the TTL of the stamp (300 s default; a `null` TTL depends on the store).
- Property and source: the docblock of `ReleaseDeduplicationLockOnFailureListener` says that the lock is held so that a message that is still queued or retried is not enqueued again: a held lock must mean a copy exists
  (model invariant `NoLeakedLock`); `DeduplicateMiddlewareTest::testLockIsReleasedWhenTheMessageCannotBeSent` shows that the author wants the lock released when sending fails.
  No test combines the dedup middleware with the batch dispatcher (`grep -i dedup Tests/BatchDispatcherTest.php` is empty).
- Fix: let the collector hand the locks back, e.g. `BatchCollector` releases the `DeduplicateStamp` keys of the pending envelopes that were not sent (callback failure and failed indexes of `BatchSendFailedException`).
  Model: with `FixBatch = TRUE` the three invariants hold in mode `batch` (file `dedup/matrix_fixed.txt`).
- Files: `$D/dedup/DedupFlows.tla`, runs `cd $D/dedup && ./matrix.sh FALSE FALSE` (result in `matrix_original.txt`, rows `batch ... NoLeakedLock`, `NoSilentLoss`: violated in 3 and 4 states).
  Single run: `php $T check -deadlock -config cfg/batch_FALSE_NoLeakedLock_fbFALSE_frFALSE.cfg DedupFlows.tla`.

## F2. Dedup lock and the outbox

- Where: `DeduplicateMiddleware.php:34-48,67-69`; `SendMessageMiddleware.php:54-56` (relay branch); `Transport/Sender/OutboxSender.php:68-88`;
  test of intent: `Bridge/Doctrine/Tests/Transport/DoctrineOutboxIntegrationTest.php:99` (`testTheStoredMessageIsRolledBackWithTheBusinessTransaction`).
- (a) Rollback. Step 1: the application dispatches with a `DeduplicateStamp` inside its DB transaction: lock acquired (:43), `OutboxSender::send()` inserts the row
  (:87) and returns normally, the lock stays. Step 2: the transaction rolls back: the row is gone, the lock (in Redis, outside the transaction) stays. Step 3: the business retry dispatches the
  same key: dropped silently (:43-45). Model: `outbox_*  NoLeakedLock`, trace `Dispatch, Rollback` (3 states), `NoSilentLoss` (4 states).
  This one is inherent when the lock is taken at dispatch time; the cure is to take the lock when the relay forwards the message (model: not implemented, see "not modelled").
- (b) Relay releases the lock too early. The relay worker receives the outbox message (`ReceivedStamp`), `isReceived` is true and `isRedispatch` false (:34-35), so the
  consumer branch applies: `SendMessageMiddleware` forwards it to the target transport and returns (the envelope keeps its `ReceivedStamp`), then `DeduplicateMiddleware.php:67-68`
  `elseif ($envelope->last(ReceivedStamp::class) && !onlyDeduplicateInQueue) release`. The message is only in the target queue, not handled.
  A second dispatch of the key acquires the lock and enqueues a duplicate. Model: `outbox_FALSE NoDuplicateInFlight`, trace `Dispatch, Commit, Relay, Dispatch` (5 states).
  The code treats `RedispatchStamp` explicitly (:62-66) but not `OutboxStamp`.
- Fix for (b): do not release in the middleware when the envelope was forwarded (test `OutboxStamp`/`SentStamp` on the returned envelope, like the `RedispatchStamp` test at :64);
  model `FixRelay = TRUE`: `NoDuplicateInFlight` holds in mode `outbox` (`dedup/matrix_fixed.txt`), (a) stays.
- Files: same model and commands as F1 (rows `outbox`).

## F3. `onlyDeduplicateInQueue` and retries

- Where: `DeduplicateMiddleware.php:46-48` releases the lock before the handlers run; `EventListener/SendFailedMessageForRetryListener.php:60-73` re-sends the message for retry; the docblock of `ReleaseDeduplicationLockOnFailureListener` says that the lock is kept during retries.
- Scenario: dispatch m with `onlyDeduplicateInQueue`, the worker takes it (lock released), the handler throws, the retry strategy re-sends it (it waits in the queue with a delay, unlocked), a new dispatch of the same key acquires the lock and enqueues a second copy.
- Model: `direct_TRUE NoDuplicateInFlight` (4 states). Whether a retry counts as "in the queue" is not stated anywhere I found: this may be intended, hence "intent unclear".

## F4. Orphan item after `deleteItem()` racing with `save()` (tag aware adapters)

- Where: `Cache/Adapter/AbstractTagAwareAdapter.php:266-316` (`deleteItems`: step 1 `doDeleteYieldTags` :283, step 2 `doDeleteTagRelations` :293), `:196-264` (`commit`);
  Redis: `RedisTagAwareAdapter.php:186-208` (`pipeline`: `SETEX` then `SADD`), `:224-239` (Lua GET+UNLINK), `:268-281` (`SREM`), `RedisTrait::pipeline` uses `multi(PIPELINE)`, not `MULTI`;
  Pdo: `PdoTagAwareAdapter.php:123-215` (item upsert, then tag rows) and the default `doDeleteYieldTags` (:187-194, fetch then delete).
- Scenario (Redis, K tagged `t`): 1. P `deleteItem(K)`: the script reads the tags of K and unlinks K. 2. Q `save(K, tags t)`: `SETEX K`, `SADD set(t) K`.
  3. P `SREM set(t) K` (it still believes K had tag t). Now K exists, is tagged `t`, and is not in `set(t)`. `invalidateTags(['t'])` (`doInvalidate`, :283-320) only deletes the members of the set.
  The comment at `AbstractTagAwareAdapter.php:128-130` shows that the authors considered a removal racing before a save; the removal racing after the `SADD` is not covered.
- Consequence: the item survives all later invalidations until its TTL; `RedisTagAwareAdapter::DEFAULT_CACHE_TTL` is 100 days (:59) for items without lifetime.
- Likelihood: needs `delete` and `save` of the same key within one round trip (write-through plus delete in two requests); low, but the effect is long and invisible.
- Model: `cache/TagOrphan.tla`, invariant `IndexComplete` (when no operation is in progress every item tagged t is in set(t)); violated for both variants
  (`Atomic=TRUE` = Redis, 7 states; `Atomic=FALSE` = default `doDeleteYieldTags`). With `GuardedSrem=TRUE` (SREM only when K does not exist, one script) it holds. Sanity invariants (`SanityNever*`) are violated as they must.
  Command: `cd $D/cache && php $T check -deadlock -config TagOrphan_TRUE_IndexComplete.cfg TagOrphan.tla`.
- Fix: make step 2 a conditional script (remove K from the set only if K does not exist any more / has no tag t), for Pdo delete the relation only `WHERE NOT EXISTS (item)`.

## F5. Stale value saved after invalidation (`TagAwareAdapter`)

- Where: `Cache/Adapter/TagAwareAdapter.php:122-132` (invalidate = delete the tag version), `:282-305` and `:372-436` (versions are read at commit, a missing one gets a fresh random version :418-424),
  `Traits/ContractsTrait.php:62-124` (miss, callback at :105, save at :119). The same applies to the SADD of the other family.
- Scenario: P misses and runs the callback, which reads the database; Q updates the database and calls `invalidateTags(['t'])` (nothing to delete or a version to delete);
  P saves: `commit()` reads the tag version now, finds none, creates a new one and stores the old value with it. The value is valid until the next invalidation or expiry.
- Model: `cache/TagStale.tla`, `NoStaleRead`: violated (4 steps: `PCompute, QUpdate, QInvalidate, PCommit`); with `CaptureAtStart=TRUE` (versions captured before the callback)
  it holds (73 states). A real fix needs the tags before the callback, but `ItemInterface::tag()` is called inside it, so the design cannot do it simply: this is why I say LIKELY inherent. Not documented in the checkout (`grep -ri "race\|stale"` finds nothing about it).
- Related, documented: `knownTagVersionsTtl = 0.15` makes another process serve an invalidated item for up to 150 ms (constructor argument, :60).

## F6. Redis: claim looks at the oldest pending entry only

- Where: `Messenger/Bridge/Redis/Transport/Connection.php:431-479`: `xpending(stream, group, '-', '+', 1)` (:436), then `owner === this consumer` (:451) or `idle < redeliverTimeout` (:457) returns.
- Scenario: consumer A holds the oldest pending message m1 (long handler with keepalive, so its idle time keeps resetting); consumer D died holding m2 (newer). B and C look at m1, find it
  foreign but not idle, and return: m2 is not claimed until m1 is acknowledged. Tests assert exactly this oldest-only logic (`ConnectionTest::testClaimAdvancesIntervalWhenOldestPendingBelongsToOwnConsumer`), so I did not model it.
- Related (not a code bug): the default `consumer` name is `consumer` for every worker; a second worker with the same name re-reads the pending list of the first one at start (`lastPendingMessageId = '0'`, :85); `inflightIds` only protects one process. The README of the bridge says nothing about it.

## F7. Workflow: empty marking means "not started"

- Where: `Workflow/Workflow.php:117-138` (`if (!$marking->getPlaces())` at :122 puts the initial places and calls `setMarking` and `entered`), `can()` :156-159 calls it. `Transition.php:176-177` accepts a transition with no output;
  `WorkflowBundle.php:393-400` requires at least one `to` for the bundle, the component API does not.
- Scenario (`workflow/EmptyMarking.php`): `go` (a to b), `finish` (b to nothing) leaves an empty marking; the next `can()` re-initialises the subject on the initial place and returns true.
  `tla php` trace: `new, go(), finish(), can() returned true`, invariant `aFinishedSubjectStaysFinished` violated.
- Also: `WorkflowValidator` only rejects a transition with two arcs from the same place, and two transitions of the same name with a common input place, through the message
  "All transitions for a place must have an unique name" (`Validator/WorkflowValidator.php:30-40`): the message is misleading for a single transition with two arcs from `a`, and without the validator (a plain `new Workflow($definition)`) `apply()` enables
  such a transition (`isMarkingEnablingTransition` :358-367 tests each arc alone) and then `Marking::unmark` throws in the middle of `apply()` after the first of two same-name transitions was stored
  (model `workflow/WorkflowApply.php`, `validated: false`: invariant `applyNeverFailsInsideUnmark` violated in 3 steps; with the validator rule, `WorkflowApplyValidated.php`: 13,824 states, all hold).

## F8. Scheduler, checkpoint and dedup

- Model `scheduler/SchedulerDedup.tla` (generator yield, send under dedup lock, checkpoint saved when the generator resumes `MessageGenerator.php:99-109`, crash, restart, consumer releases the lock).
  `NoLoss` (checkpoint saved implies the message is queued or handled) holds, 42 states. `AtMostOnce` is violated: send, consumer handles and releases, crash before the save, restart re-sends (8 states).
  That is the documented at-least-once contract (`Tests/Generator/MessageGeneratorTest.php:454 testRunIsDispatchedAgainWhenStateCannotBeSavedAfterDispatching`).

---

## TLA-PHP problems

### Bugs (TLA-PHP accepts what SANY rejects; each file is minimal and in `tla-php-problems/`, not kept here: they are fixed and tested now)

Run with `php $T check -deadlock X.tla` (TLA-PHP: "No error has been found") and
`java -XX:+UseSerialGC -cp .../tlc/tla2tools.jar tlc2.TLC -noTE -deadlock -metadir m X.tla` (SANY: error).

1. `PrefixMinusPrecedence.tla`: `Init == x = 2 * -3`. SANY: "Precedence conflict between ops * ... and -." (same for `\div`, `%`, `^`, e.g. `Len(<<1>>) * -1`). TLA-PHP parses it (`tla parse` exit 0) and computes -6; `2 % -3` and `2 ^ -1` pass the parser and fail at evaluation.
   `2 + -3`, `3 - -3`, `2 = -3`, `2 .. -1` are accepted by both. The README says SANY's precedence rules are implemented; this case is missing.
2. `DuplicateOperator.tla`: `A == 1` then `A == 2`. SANY: "Operator A already defined or declared." TLA-PHP: no error.
3. `BoundVarShadowsConstant.tla`: `\E K \in {1, 2} : K > 1` with `CONSTANT K`. SANY: "Multiply-defined symbol 'K'". TLA-PHP: accepts (same for a bound variable named like a `VARIABLE` or like an operator; I tested all three: constant, variable, operator).
4. `ParamShadowsConstant.tla`: `F(K) == K + 1` with `CONSTANT K`. SANY: "Multiply-defined symbol". TLA-PHP: accepts.
5. `RecursionWithoutRecursive.tla`: `H(n) == IF n = 0 THEN 0 ELSE H(n - 1)` without `RECURSIVE H(_)`. SANY: "Unknown operator: `H'." TLA-PHP: evaluates it.
Impact: a spec checked with TLA-PHP can be rejected by TLC and the Toolbox; for shadowing, the meaning silently depends on the tool.
Verified identical in both tools (not bugs): `\` with `\cap` needs parentheses, `1 < 2 = TRUE`, `2^3^2`, `SUBSET S \cup T` are rejected by both.

Cosmetic differences (from a differential run of ~60 expressions with `PrintT`, all values equal):
- Lazy sets that have a finite side print unevaluated: `Nat \cap {1, 2, -1}` prints `(Nat \cap {-1, 1, 2})`, TLC prints `{1, 2}` (also `(Nat \ {0}) \cap {0, 1}`, `{...} \cap Seq(S)`). Equality, membership, `Cardinality` and state identity are right
  (`tla-php-problems/LazySetStates.tla`: 1 distinct state in both), but a counterexample state would show the expression, not the elements.
- `DOMAIN F` for `[i \in {1,2,3} |-> ...]` prints `1..3`, TLC `{1, 2, 3}`.
- Wording: "should be a integer" (TLC: "an integer"); "Attempted to check equality of function <<>> with set {}" (TLC: "of the function <<>> with the value:").
- Liveness: the same verdicts as TLC on `LockEventuallyReleased` (3 runs); the counterexample is shorter in TLA-PHP (stuttering at state 4, TLC at state 8). Both valid.

Agreement with TLC: 36 safety runs of `DedupFlows` (`dedup/tlc_matrix.sh`: 0 differences in verdict and in "states generated / distinct / left on queue"), 6 of `Tag*`, 2 of `SchedulerDedup`, 3 liveness runs.

### Refused constructs (`tla php` on 36 real files of my area; every file is refused; exit 255)

Messages, with the number of times seen (a file lists all its signature problems at once):
- 28x `The translation needs to know what the array in property/parameter $x holds: add @var/@param with list<T> or array<K, V>` (Definition, Transition, Marking `$context`, DefinitionBuilder, BatchCollector, MultiplierCooldownStrategy, ...)
- 21x `The type X of property/parameter $y is not supported: no enum with this name was found` (PSR `LoggerInterface`, `ContainerInterface`, `DateTimeImmutable`, `Lock\Key`, `LockFactory`, DBAL `Connection`)
- 18x `The type X ... is not supported: only enums are, not other objects` (classes of the component: `MarkingStoreInterface`, `Definition`, `WorkerMetadata`, `Schedule`, `MessageBusInterface`)
- 12x `The type float ... is not supported; use int, bool, string, an enum or an array` (MultiplierRetryStrategy, Doctrine `queueEmptiedAt`, PeriodicalTrigger) and the union/nullable object types of the Redis connection
- 13x `The static property $x is not supported: it is shared by every object` (LockRegistry, TagAwareAdapter closures)
- 7x `Traits are not supported` (TagAwareAdapter, ChainAdapter, ProxyAdapter, ...)
- 2x `X has no properties, so it has no state to check` (RetryDecider, StateMachineValidator); 1x `X is abstract, so it has no objects to check`; 2x `inheritance is not supported` (StateMachine, TriggerHeap extends SplHeap)
- `__destruct()`/`__unserialize()` "PHP calls it in places the translation does not see" (TagAwareAdapter)
- `$place is string, which has no finite set of values to try. Use #[Values(...)]` (Arc, Marking)
- `tla php takes one file.` (an enum in its own file cannot be given)
- `This loop over a map changes properties and calls methods that may see them half changed; the order of the keys would matter, and the model does not keep it` (the real `Marking::__construct`, a `foreach` over a map that calls `mark()`)
- `Not supported: $this->a += $n. Assign in a statement of its own, not inside an expression` (in a `match` arm; clear message)
Full list per file: `$D/refusals/summary.tsv`, one `.txt` per file; generate again with `$D/refusals/run_all.sh`.

What came out of it: only the real `Marking.php` could be checked, after 5 edits (listed in `workflow/MarkingReal4.php`: drop `$context`, PHPDoc on the array parameter, `#[Values]`/PHPDoc literals for the place names, `@return` for `getPlaces()`,
drop the constructor loop, add a `#[Constraint]` and two invariants). Result: `noNegative`, `noZeroEntry` and the PHPDoc `array<string, int<0, max>>` hold (10 states, 0.19 s); the mutant without the `unset` at 0 (`MarkingMutant.php`) is caught in 3 steps.
To support next, by frequency: collaborators typed with an interface/class (the model could treat them as an environment that returns any value of a declared finite set), arrays inferred from the default value, floats as integers or rationals,
a clock, `static` properties as globals, `foreach` over a map when the body does not depend on the order of keys (the refused constructor loop is order independent), several files.

### Confusing messages / missing features / slow cases
- Signature errors hide body errors: a file shows the type problems first and only after fixing them the constructs of the bodies; I could not learn what the bodies of Worker or Checkpoint need.
- "no enum with this name was found" for an interface or `DateTimeImmutable` suggests a lookup problem; "only enums are, not other objects" is the same cause with a different text.
- No warning when a model has no `#[Constraint]` and a counter that can grow: my first `Marking` run explored 816,000 states in 120 s (the first progress line appears after a minute). The README mentions constraints; a message at the start would help.
- `tla check` needs `-deadlock` for a spec that ends (as TLC); `tla php` does not have this problem.
- Speed: every model of this report finishes in less than 0.1 s with TLA-PHP (TLC: 0.5-1 s, JVM start). Largest: `WorkflowApplyValidated.php`, 13,824 distinct states, 95,040 calls, 1.08 s.

## Checked and found correct

- `Marking` (real class with the 5 edits): tokens never negative, no zero entry, bounds: places {a, b}, total tokens at most 3, weights 1..2 (10 states).
- `Workflow::apply()` with two same-name transitions, weights 1..2, all place choices, tokens <= 3 per place, validator rule on: no `unmark` error, no partial application, stored marking equals the live one (13,824 states). The branch with both transitions applied is reachable (sanity invariant violated).
- `DeduplicateMiddleware` in direct mode (no batch, no outbox, `onlyDeduplicateInQueue=false`): no leaked lock, no duplicate, no silent loss with up to 3 dispatches and 1 retry, including the release by token after a lock was taken again (139 states); sanity invariants `handled`, `failed`, `retried` reachable.
- `Worker::ack()`, retry flow (`SendFailedMessageForRetryListener`, `RetryDecider`, `MultiplierRetryStrategy`, history of 10 stamps keeps the last count): by reading only; the only loss mode is a crash, which gives redelivery (at-least-once). An exception in `Worker::ack()` drops the acks of the other messages already taken from `$this->acks` (:396-398); they are redelivered.
- Doctrine transport: `keepalive`/`release` guards on `delivered_at` (:360-425); `ack`/`reject` have no guard on purpose (a late ack from the first worker removes the message that was handled). PostgreSQL `LISTEN` is registered at worker start by `PostgreSqlNotifyOnIdleListener::onWorkerStarted`, so no lost wake-up between the empty SELECT and the wait. By reading only.
- `DoctrineInbox` + `InboxMiddleware`: record inside the handlers transaction; savepoint for the failed insert; rollback removes the record. By reading only.
- Redis `handleDelayedMessages`: the claim script moves the score before `XADD`, `ZADD XX` restores it on failure; a crash between `XADD` and `ZREM` duplicates the message after `redeliver_timeout` (at-least-once). By reading only.
- `StopWorkerOn*` listeners, `MultiplierCooldownStrategy`, XFetch (`electEarlyRecomputation`): by reading only, no problem found.
- `LockRegistry::compute()` (lock, wait, evict slot) and `ChainAdapter` (reverse order of deletion, read-through): by reading only; the propagation of a stale item from a lower adapter after a concurrent delete is a general property of read-through chains.
- `MessageGenerator`/`Checkpoint`: model `SchedulerDedup` shows the checkpoint is never ahead of the send; behavior around lock expiry matches the tests (`testRunsDueAtTheSameTimeAreLeftToTheWorkerThatTookTheExpiredLock`). Two-worker lock expiry was not modelled.

Not modelled: the real `Checkpoint` two-worker case with lock expiry, batch handlers (`AckStamp`, `DeferredBatchMessageQueue`), the parallel execution strategy, TTL expiry of the dedup lock (every dedup violation above is a logic flaw, none needs a TTL or a crash).

## Files

- `dedup/DedupFlows.tla` (+ `matrix.sh`, `matrix_original.txt`, `matrix_fixed.txt`, `tlc_matrix.sh`, `cfg/`, `out/`): F1, F2, F3.
- `cache/TagOrphan.tla`, `cache/TagStale.tla`, `cache/crosscheck.sh`: F4, F5.
- `workflow/WorkflowApply.php`, `WorkflowApplyValidated.php`, `WorkflowApplyValidatedSanity.php`, `EmptyMarking.php`, `MarkingReal4.php`, `MarkingMutant.php`: F7 and the Workflow checks (`php $T php FILE.php`).
- `scheduler/SchedulerDedup.tla`: F8.
- `refusals/` (summary.tsv, run_all.sh), `tla-php-problems/` (the 5 minimal divergences, `LazySetStates.tla`), `diff/` (the differential scripts `prec.sh`, `prec2.sh`, `sem.sh`).
