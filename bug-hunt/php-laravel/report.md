# Hunt 2, Laravel 13.x: `tla php` on real framework classes and on application scenarios

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

> Written with TLA-PHP as it was before the problems in section 4 were fixed. Here `a/` is `classes/`,
> `scen/` is `scenarios/`, and `../run-php.sh` replaces both scripts. The changed copy of Laravel's
> transactions manager was left out (its diff is in `sanity/`), and so were the older variants of `b/`.

Everything is in `bug-hunt/php-laravel/`. Nothing was executed with php except the frozen
tool; the framework is only read (`fw` is a symlink to `bug-hunt/frameworks/laravel/src`). Every check was run as
`XDEBUG_MODE=off timeout 120 bin/tla php FILE [--class NAME]`.
`run-classes.sh` (16 s) and `run-scenarios.sh` (about 1 min) repeat all of it and print one line per check.

Layout: `a/` class checks (with its own `composer.json` that maps `Illuminate\` to `../fw`), `scen/` a small shop app and
8 scenario files, `sanity/` mutants, `tool/` one minimal file per problem of TLA-PHP, `b/` older variants kept as `.txt`.

## 0. How the real classes were reached

`Program.php` loads a class named `Illuminate\...` from `stubs/laravel.php` first, and from the real file (PSR-4 of the
nearest `composer.json`) only if the stub has no such class. So a class is "real" only when it has no stand-in. 9 of the
11 classes I tried had none. The others (Fluent, Arr, Collection, Str, Config\Repository, Cache\Repository, Eloquent Model/Builder,
Paginator ...) cannot be checked as they are; see 4.9. Real classes that use a stubbed one (Collection, Arr, Carbon, Str) run on the stub.
Three helpers were needed and are mine, not the framework's: `enum_value()` (`composer.json` `files`), a global
`interface SessionHandlerInterface` in my file (4.8), and `#[Ignore]` overrides for the public methods I do not
model (the tool refuses a class with a public method whose parameters have no values).

## 1. Classes checked (track a)

| # | Real class | File (in `a/`) | Property (derived from) | Result | Bounds |
|---|---|---|---|---|---|
| 1 | `Database\DatabaseTransactionsManager` | `TxManagerCheck.php` | driven like `Concerns/ManagesTransactions.php` (begin 131, commit 209, rollBack 272); model = stack of frames; every afterCommit callback runs once and only when the outermost transaction commits, every afterRollBack callback once when a transaction holding it rolls back; nothing left at level 0; one record per open transaction | no error | 1 connection, 2 callbacks, 3 levels, rollBack to level -1..2; 1,810 states |
| 1b | same | `TxManagerFifo.php` | + `testCallbacksRunInFifoOrder` (tests/Database/DatabaseTransactionsManagerTest.php:112) for nested transactions | **violated** (F2) | 281 states |
| 1c | same | `TxManagerTwoConnections.php` | a callback registered through an idle connection runs at once | **violated** (F3) | 8 states |
| 2 | `Session\Store` | `SessionFlashCheck.php` (`--class 'Checks\SessionFlashCheck'`) | docs: flash() lives one more request, now() none, keep()/reflash() one more | no error | 1 key; 36 states. Real `forget()` replaced (stub of Arr has no `forget`): diff = it unsets the key; `save()` ignored (`serialize()` not modelled) |
| 2b | same | `SessionFlashStaleCheck.php` | put() persists | **violated** (F5) | 5 steps |
| 3 | `Support\MessageBag` | `MessageBagCheck.php` | add() keeps what it was given, count() = number of messages | no error | 3,422 states |
| 3d | same | `MessageBagAllCheck.php` | `count(all()) === count()` | **violated: false alarm of the tool** (P1) | 2 steps |
| 3b/3c | same | `MessageBagLooseCheck.php`, `MessageBagMergeCheck.php` | add() stores each message; no message twice under a key | **violated** (F6; merge duplicates = by design, `unique()` exists) | 16 states |
| 4 | `Cache\ArrayStore` | `ArrayStoreCheck.php`, `ArrayStoreTouchOtherKeyCheck.php`, `ArrayStoreLettersCheck.php` | get() gives what put() stored; touch() changes only the expiry | **violated** with numeric keys (F1); no error with letter keys | 22 states; clock replaced: `calculateExpiration()` overridden (Carbon::getPreciseTimestamp not modelled), items with expiry not touched twice |
| 5 | `Pagination\UrlWindow` | `UrlWindowCheck.php` | shown pages are sorted, in range, include 1, last, current and `onEachSide` around it, "..." hides 2 pages or more | no error | last page 1..16 x current x onEachSide 0..3 = 544 states; a fake paginator implements the contract |
| 6 | `Container\Container` (aliases) | `ContainerAliasCheck.php`, `ContainerAliasBindCheck.php` | `$aliases` and `$abstractAliases` always agree (docblocks "Alias a type", "Drop all of the stale instances and aliases") | no error without `bind()`; **violated** with it (F4) | names a, b; 295 / 71 states |
| 7 | `Support\Defer\DeferredCallbackCollection` | `DeferCheck.php` | docs of defer(): a name runs once, the last registration wins, invoke() empties | no error | 383 states; runs on the stub Collection |
| 8 | trait `Console\Scheduling\ManagesFrequencies` | `FrequencyCheck.php` | after each of 18 methods the cron fields the docs table fixes have those values; always 5 fields | no error | 2,347 states |
| 9 | `Support\ViewErrorBag` | `ViewErrorBagCheck.php` | docblock "call methods on the default bag": what `$errors->add()` adds is kept | **violated** (F7) | 4 states |
| 10 | `Queue\Middleware\ThrottlesExceptions` | `ThrottlesExceptionsCheck.php` | - | refused (255): 8 public methods without values in class mode; as a job middleware in a scenario: "not modelled" (clean) | - |
| 11 | `Support\Fluent` | `tool/stub-wins/StubWinsOverRealClass.php` | - | refused: the stub shadows the real class | - |

## 2. Scenarios (track b), `scen/scenarios/*.php`, 30 classes: 29 run (10 no error, 19 violation), 1 refused

"Decided" = verdict I wrote down from the real source before the first run. "Tool" = what `tla php` said. 21 matched at once.

| Scenario | Decided | Tool | Source read to settle |
|---|---|---|---|
| UpdateOrCreateReadModifyWrite | lost update | violation | Builder.php:797-804 |
| FirstOrCreateThenIncrement | ok | ok | Builder.php:765-789 |
| FirstOrCreateWithoutUniqueIndex | duplicates | violation | - |
| FirstOrCreateInRepeatableRead | exception | violation (ok under `--isolation "read committed"`) | Builder.php:782-789 (F8) |
| LockForUpdateOutsideTransaction / ...Inside | bug / ok | violation / ok | - |
| OppositeOrderWithRetries (`DB::transaction(fn, 3)`) | closure recorded twice | violation, but because `there` runs out of 3 attempts while `back` stays put and throws | ManagesTransactions.php:28-120. I was wrong (the record comes after the locks); the tool is right |
| RememberStampede | violation (documented) | violation | Repository::remember has no lock |
| CacheAddOnce / CacheHasThenPut | ok / bug | ok / violation | - |
| ReceiptAfterCommitInNestedRollback, ...ShouldQueueAfterCommit... | ok | ok | DatabaseTransactionsManager.php:130-157 |
| ReceiptNotAfterCommit | bug | violation (receipt for an open invoice) | Queue.php:379-407 |
| UniqueJobProcessDiesBeforePush (crashes 1) | bug | violation; ok with `--crashes 0` | PendingDispatch.php:202-224, UniqueLock.php:37 |
| UniqueForExpires | ok | first version violation (my mistake: only one process retried and it was the one that died); fixed version ok | - |
| RateLimiterAttemptRace / RateLimiterHitFirst | bug / ok | violation / ok | RateLimiter.php:105-118, 162-183 |
| WithoutOverlappingWorkerDies / ...WithExpiry | bug / ok | violation (MaxAttemptsExceeded after 4 releases) / ok | WithoutOverlapping.php:72-87 |
| CacheLockWithoutTtlHolderDies | bug | violation | Lock.php:114-139 |
| **CacheLockWithTtlHolderDies**, **BlockWaitsForTheHolder** | ok | **violation: false alarm** (P2) | Lock.php:114-139 |
| NaiveCreditIsRedelivered, OnceWithoutTransaction, OnceInTransaction | bug, bug, ok | violation, violation, ok | - |
| **AfterCommitOrderOfNestedTransactions** | violation (Second, First) | **no error: missed** (P4) | DatabaseTransactionsManager.php:69-100,108-122 |
| **CommittedSavepointThenSiblingRollsBack** | ok | **violation: false alarm** (P3) | DatabaseTransactionsManager.php:130-157,191-208 |
| **UniqueAfterCommitJobInRolledBackTransaction / ...Savepoint** | ok | **violation: false alarm** (P5) | Queue.php:379-387,445-471 |
| ThrottlesExceptionsStopsCalling | - | not modelled (255) | - |

## 3. Findings about Laravel

Each step was replayed in the real source by me. I tried to refute each one first; what I tried is written next to it.

**F1. `ArrayStore::touch()` loses cache items with integer-like keys. CONFIRMED BY READING. Not by design.**
Smallest: `put('1', 7, 0)`, `put('a', 7, 0)`, `touch('a', 60)`, then `get('1')` is null (`a/ArrayStoreTouchOtherKeyCheck.php`, 4 steps; with one key: `put('2')`, `touch('2')` leaves two entries and `get('2')` null, `a/ArrayStoreCheck.php`).
Real source: `Repository::touch()` passes the key unchanged (Repository.php:735-746, `itemKey` :938-941) -> `ArrayStore::touch()` (ArrayStore.php:164) reads `$this->storage[$key]` (:166; `'1'` is the integer key 1) -> `array_merge($this->storage, [$key => $item])` (:182). `array_merge` renumbers every integer key from 0, so after the touch of ANY key all integer-keyed items sit at 0, 1, ... and `get()` (:74, `isset($this->storage[$key])`) finds nothing, or finds another key's item. Refutation tried: a prefix (`getPrefix()` is `''`, :158), a cast of the key (none), a test with such a key (tests/Cache/CacheArrayStoreTest.php:64-125 use 'key', 'profile.name'). The array driver is the default in tests.

**F2. After-commit callbacks of a nested transaction run before those the outer transaction registered earlier. LIKELY (the suite asserts FIFO for one transaction only).**
Smallest: `DB::transaction(fn: dispatch(First)->afterCommit(); DB::transaction(fn: dispatch(Second)->afterCommit()))` pushes Second, then First (`a/TxManagerFifo.php`, 7 steps).
Source: `begin` (:46) pushes records R1, R2; `addCallback` (:214) puts each callback on the last pending record; the nested `commit(c, 2, 1)` stages R2 into `$committedTransactions` (:108-122) and returns (:79); the outer `commit(c, 1, 0)` merges R1 after it (:110) and runs `$forThisConnection->map->executeCallbacks()` (:90-96) in that order: R2, R1. `Queue::enqueueUsing` (Queue.php:379-387) pushes inside that callback. Refutation tried: a sort before running (none), a test of nested order (none, tests/Integration/Database/DatabaseTransactionsTest.php only counts).

**F3. `Connection::afterCommit()` does not know its connection. LIKELY, probably accepted design.**
`afterCommit()` (Concerns/ManagesTransactions.php:364-371) and the queue (Queue.php:385) call `addCallback($cb)` with no name; it uses `pendingTransactions->last()` of any connection (:214-222). A callback registered through connection `a` while only `b` is in a transaction waits for b's commit and is dropped if b rolls back (`a/TxManagerTwoConnections.php`, 3 steps).

**F4. `Container::bind()` leaves a stale alias list. CONFIRMED BY READING that the two arrays disagree; the effect is LIKELY minor.**
`alias('a','b')`, `bind('b')` gives `$aliases = []` and `$abstractAliases = ['a' => ['b']]` (`a/ContainerAliasBindCheck.php`, 3 steps). `bind()` (Container.php:394-402) -> `dropStaleInstances()` (:1820-1823) unsets only `$aliases`; `instance()` (:637) calls `removeAbstractAlias()` (:663) first. The stale list is read by `getContextualConcrete()` (:1106-1127): a contextual binding for the name `b` is then found when `a` is resolved. Refutation tried: another cleanup of `abstractAliases` (grep: only :672, :736, :1899).

**F5. A flashed key stays on the flash lists after forget(), so a later put() of that key is deleted by the ageing. CONFIRMED BY READING, by design, low.**
`now('a')`, `forget('a')`, `put('a')`, `ageFlashData()` removes `a` (`a/SessionFlashStaleCheck.php`, 5 steps). `now()` (Store.php:489) lists the key in `_flash.old`; `forget()` (:582) does not touch the lists; `ageFlashData()` (:238-245) forgets everything on `_flash.old`. Same with `flash()` and `pull()`/`remove()`.

**F6. `MessageBag::add()` compares loosely. CONFIRMED BY READING, low.** `add('k','10'); add('k','1e1')` drops the second (`a/MessageBagLooseCheck.php`, 3 steps): `isUnique()` is `! in_array($message, $messages[$key])` without strict (MessageBag.php:99) and `'10' == '1e1'` in PHP 8. (`merge()` appends duplicates, :114: `unique()` exists for that, FALSE ALARM.)

**F7. `$errors->add()` on a `ViewErrorBag` without a default bag is lost. CONFIRMED BY READING, by design, low.** `__call` (ViewErrorBag.php:91) runs on `getBag('default')`, which is a new `MessageBag` when none was put (:40) (`a/ViewErrorBagCheck.php`, 2 steps).

**F8. `firstOrCreate()` inside a transaction under REPEATABLE READ can throw although the row exists. LIKELY (MySQL's default level).**
Two requests: both run the SELECT of `firstOrCreate()` (Builder.php:767) in their transaction, one commits its insert, the other's insert fails with a unique violation, `createOrFirst()` selects again (:787) in the same snapshot, gets null and rethrows (`scen/scenarios/Counters.php` FirstOrCreateInRepeatableRead, 8 steps; no error under read committed or without a transaction). Refutation tried: `useWritePdo()` only changes the connection; `withSavepointIfNeeded` (:2035) only adds a savepoint.

Checked and found as documented (no error), by design: `UniqueJob` without `uniqueFor` and `WithoutOverlapping` without `expireAfter` keep their lock when the process dies (PendingDispatch.php:284-308 releases it on an exception, not on a kill); `RateLimiter::attempt()` runs the callback before it hits (RateLimiter.php:105-118); `Cache::remember()` has no lock.
Correct in the scenarios: unique lock released on rollback of an after-commit job (Queue.php:445-471); nested rollback drops the job; `DB::transaction(fn, 3)` retries deadlocks and rethrows at the end; `Cache::add`, `lockForUpdate` in a transaction, `hit() === 1`, `expireAfter`, `uniqueFor` with a second try.

## 4. Problems of TLA-PHP

**P1. `array_push($a, ...$list)` does nothing, silently. Wrong verdicts (missed bugs and false alarms). `tool/ArrayPushSpread.php`.**
`nativeArgs()` (src/Php/Run/Interpreter.php:1148-1157) returns `$this->args($nodes, null, $s)` as soon as one argument is unpacked, which passes by value; every by-reference native with a spread (`array_push`, `array_unshift`, `array_splice`) loses its effect, on properties, elements and locals. The framework has it: `MessageBag::all()` is `array_push($all, ...$this->transform(...))` (MessageBag.php:241), so the real `all()` returns `[]` in the interpreter: `a/MessageBagAllCheck.php` (invariant `count(all()) === count()`) is violated after one `add('k','a')`, a false alarm on real code. It also cost me a false violation in my first TxManager driver (a spread push of my own).

**P2. `Cache::lock()->block($seconds)` gives up at once. False alarm (and hides liveness bugs). `tool/block-waits`.**
`stubs/laravel.php:2542` passes the lock's TTL, not the wait, to `lock_block`; `World.php:53-56` answers `false` whenever the lock is held ("It waits ... or gives up" in the comment, only "gives up" in the code), so the caller gets a `LockTimeoutException` even if the holder needs one step to release, or the lock expires before `block()` would give up (Lock.php:114-139 retries every 250 ms for `$seconds`). Two processes with `Cache::lock('x', 10)->block(30, ...)` end in a violation of "both finished". Symfony and Yii use `lock_wait`, which blocks.

**P3. After-commit callbacks of a committed savepoint are dropped when a later sibling savepoint rolls back. False alarm. `tool/after-commit/scenarios/AfterCommit.php`, CommittedSavepointThenSiblingRollsBack.**
`stubs/laravel.php:105-123,155-162` keep `[level, callback]` and on rollback keep `level <= new level`; the real manager keeps the committed record (DatabaseTransactionsManager.php:130-157 removes only pending records above the level and committed children of the record being rolled back).

**P4. Order of after-commit callbacks. Missed bug.** The stub runs them in registration order (`laravel.php:105-110`); the real manager runs nested records first (F2). `tool/after-commit/scenarios/AfterCommit.php`, AfterCommitOrderOfNestedTransactions: tool "no error", real source: violated.

**P5. Unique lock is not released when an after-commit job is rolled back. False alarm. `tool/after-commit/scenarios/UniqueRollback.php` (2 scenarios).** The stub takes the lock (`laravel.php:2706-2712`) and registers only the push; the real `Queue` also registers a rollback callback that releases it (Queue.php:445-471). The README says unique jobs "follow the framework".

**P6. Frozen state space from a facade call. `tool/facade-states/FacadeStates.php`.** A method that only calls `Cache::store('session')` makes a new distinct state at every call (601 states, depth 601, no end). `Session\Store::cache()` does it, so a real class with a read-only public method that touches a facade never finishes. Cause not found (probably the stand-ins' tokens or objects kept in the statics that `Memory::getKey()` includes).

**P7. Crash on a growing list. `tool/Unbounded.php`.** Without a `#[Constraint]` the interpreter path ends with `PHP Fatal error: Allowed memory size of 4294967296 bytes exhausted` in `Copier.php:57` after 58 s (about 15,000 states; `MAX_STATES` 200,000 is never reached because each state copies the list). The README only promises a warning for translated classes.

**P8. A core PHP interface is "not found". `tool/SessionHandlerRefusal.php`.** `implements \SessionHandlerInterface` is refused, 8 to 20 times the same line, with a hint about `#[Bind]` that only exists in scenarios. Same for any class that implements it in a class check. Workaround: declare the interface in the file.

**P9. A stand-in that shadows a real class is reported as a missing method. `tool/stub-wins/StubWinsOverRealClass.php`.** `Fluent::set()` exists in the framework; the message is "`Checks\FluentCheck::set()` is not modelled", at the line of the user's call, with no word that a smaller class replaced the real one.

**P10. Small.** "Processes also ended with these exceptions" merges the endings of all orders: in FirstOrCreateInRepeatableRead it lists `visit #1` as failed although the trace shows only `visit #2` failing. An invariant that calls a method which changes state (`DeferredCallbackCollection::count()` removes duplicates) is refused with a correct message, good, but the same real method is a public method that the checker calls as an operation. `Carbon::getPreciseTimestamp()` and `serialize()` are not modelled, which stops `ArrayStore`, `Session\Store::save()` at once (clear refusals with file and line).

## 5. Sanity (each "no error" broken once; the tool noticed every time)

| No error | Broken how | File | Tool |
|---|---|---|---|
| TxManagerCheck | copy of the real manager with `>= $levelBeingCommitted` changed to `>` in `stageTransactions` (diff kept) | `sanity/BrokenTransactionsManager.diff`, `sanity/TxManagerBrokenCheck.php` | violated |
| SessionFlashCheck | model: an old key survives the ageing | `sanity/SessionFlashMutant.php` | violated |
| MessageBagCheck | count expected +1 | `sanity/MessageBagMutant.php` | violated |
| ArrayStore (letters) | model stores value+1 | `sanity/ArrayStoreMutant.php` | violated |
| UrlWindowCheck | "hides at least two" became "exactly three" | `sanity/UrlWindowMutant.php` | violated |
| DeferCheck | model keeps both registrations of a name | `sanity/DeferMutant.php` | violated |
| FrequencyCheck | weeklyOn expects day+1 | `sanity/FrequencyMutant.php` | violated |
| ContainerAliasCheck | `bind()` switched on | `a/ContainerAliasBindCheck.php` | violated |
| scenarios ok | RateLimiterHitFirst with `>= 1`; UniqueFor without `uniqueFor` | `sanity/scen/scenarios/Mutants.php` | violated, violated |
| other pairs | CacheAddOnce/CacheHasThenPut, LockForUpdate in/out, Receipt after commit/not, OnceInTransaction/Without, WithoutOverlapping with/without expiry, FirstOrCreate with/without unique index | `scen/scenarios` | each pair differs as expected |

## 6. Numbers

Classes: 11 tried, 9 checked (several files for some), 2 refused (ThrottlesExceptions: class mode needs values for 8 methods, scenario mode "not modelled"; Fluent: shadowed by a stub). 19 class files in `a/`: 8 no error, 10 violation, 1 refused. Of the 10 violations, 8 show F1-F7 (ArrayStore x2, FIFO, two connections, Container, Session, MessageBag loose, ViewErrorBag), 1 is by design (`MessageBagMergeCheck`) and 1 is the tool's false alarm (`MessageBagAllCheck`, P1).
Scenarios: 30 written, 29 run, 1 refused. Decided verdict matched for 21; the tool was wrong for 6 (P2 x2, P3, P4, P5 x2 counted as 6 scenarios of 4 causes); I was wrong for 2.
Nothing found "to be a bug upstream" with certainty: F1 is the one I would write a failing test for first.
