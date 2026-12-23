# Hunt 2, source Symfony 8.3 (`bug-hunt/frameworks/symfony`)

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

> Written with TLA-PHP as it was before the problems in section 4 were fixed. Here `c/` is `classes/`,
> `scen/` is `scenarios/`, and `../run-php.sh` replaces `run-all.sh`. Copies of Symfony's classes, the checks
> that need them and the mutants (`sanity/`) were left out; the diffs are kept.

Directory: `bug-hunt/php-symfony`. Tool: the frozen `../tla-php/bin/tla`.
Every command is `XDEBUG_MODE=off timeout 120 ../tla-php/bin/tla php FILE [--class NAME]`, run from this directory.
`run-all.sh` runs every file below; its output is `results.txt` (first line, exit code and state counts of each).
No framework or application code was run with php; PHP was never started by me. Python only wrote my own files.

## 0. Numbers

| | |
| --- | --- |
| Symfony classes tried in track (a) | 14 (groups: AutoExpireFlashBag, EventDispatcher, Marking, Workflow+Definition+Transition+Arc, MethodMarkingStore, InMemoryStore+Key, ArrayAdapter+CacheItem, StopwatchEvent, Stopwatch+Section, MultiplierRetryStrategy, ResponseHeaderBag+HeaderBag, AttributeBag, SlidingWindow, RateLimiterFactory with the three limiters) |
| checked, real file unchanged | 8: Marking, Workflow/Definition/Transition/Arc, InMemoryStore/Key, StopwatchEvent, Stopwatch/Section, MultiplierRetryStrategy, AttributeBag, SlidingWindow |
| checked only as a renamed copy (diff kept) | 4: AutoExpireFlashBag (1 line), EventDispatcher (name only), ArrayAdapter+CacheItem (3 edits), ResponseHeaderBag+HeaderBag (`strspn`) |
| refused, not checked | 2: MethodMarkingStore (Reflection; I used my own `MarkingStoreInterface` instead), RateLimiterFactory and the three limiters (`DateTimeImmutable::createFromTimestamp`) |
| scenarios written | 24 files: 15 situations, 5 variants or mutants of them, 4 RateLimiter files that were refused; each verdict decided before the run |
| mutations used as sanity | 24 on classes, 4 on scenarios; every "no error" below has at least one |
| PHP-semantics probes (tool fidelity) | 84 invariants in `problems/Semantics.php`, `problems/Semantics2.php`: no disagreement with PHP |

Framework findings: 1 confirmed (cosmetic), 0 serious. Problems of TLA-PHP: 4 wrong verdicts by the stand-ins (false alarms), 3 silent or misleading verdicts, 6 refusals worth listing.

## 1. Track (a): classes

`copyclass.py SRC OUTDIR NEWNAME 'old=>new'...` copies a Symfony class into namespace `Scratch` under another name, adds `use` for its old namespace, and applies edits. The diffs are in the `*.diff` / `*.diff.txt` files next to each copy.

| Class | Command (file) | Property, from the docs | Result | Bounds | Sanity (mutation, noticed?) |
| --- | --- | --- | --- | --- | --- |
| AutoExpireFlashBag, real | `c/flash/FlashCheck.php` | `initialize(array &$flashes)` | refused: `AutoExpireFlashBag.php:44: This reference is not supported` (exit 255) | - | - |
| same, no `initialize()` | `c/flash/FlashCheckNoInit.php` | pairing, keys | not finished: > 200000 states (arrays grow), exit 2 | - | - |
| AutoExpireFlashBag, copy with `$this->flashes = $flashes` | `c/flash/FlashCopyCheck.php`; diff `c/flash/AutoExpireFlashBagCopy.diff` | nothing added in this request is displayed in it; unread messages expire after two requests; keys are types with messages | no error, 3 invariants hold | 9102 distinct states, depth 8, per-request messages <= 2, values `a,b`/`x,y` | `sanity/Broken1Check.php`: `initialize()` forgets to empty `new`; noticed (`unreadMessagesExpire`) |
| same with `set('a', [])` | `c/flash/FlashCopyEmpty.php` | every key of `keys()` has messages | violated in 3 steps: `set('a', [])`, `nextRequest()`; FALSE ALARM, see 3.2 | 64 states | - |
| EventDispatcher, real, extended | `c/events/DispatcherCheck.php --class DispatcherCheck` | - | exit 255 "Cannot call constructor", then "`hasListeners()` is not modelled": the stub won, see 4.1 | - | - |
| EventDispatcher, renamed copy `RealDispatcher`, held by `RealCheck*` | `c/events/RealCheck3.php --class RealCheck3` | listeners run in priority order (higher first, then in order added); `hasListeners`/`getListeners` agree with what was added and removed, with the sorted and the optimized cache | no error, 3 invariants | 3 listeners, priorities 0 and 1, 3 registrations, 2 dispatches: 6726 states, depth 9, 10 s. `RealCheck2.php` (1 dispatch, 1 `getListeners`): 24814 states, 36 s | `sanity/RealCheckM1..M3`: `ksort` in `optimizeListeners`; `removeListener` forgets `$optimized`; `addListener` forgets `$optimized`; all noticed (exit 12) |
| EventDispatcher, bigger range | `c/events/RealCheck.php --class RealCheck` | same | exit 2, "more than 200000 states" but 43068 distinct, see 4.3 | - | - |
| Marking | `c/workflow/MarkingCheck.php` | tokens add up (`mark`, `unmark` against a ghost array); a marked place has >= 1 token; `has()` means count > 0; the PHPDoc `array<string, int<0,max>>` | no error, 3 invariants and the PHPDoc type | 21 states, depth 4, places `a,b`, 1..2 tokens, <= 4 tokens in all | `sanity/MarkingCheckM1.php`: `unmark` keeps places at 0; noticed |
| Workflow + Definition + Transition + Arc | `c/workflow/WorkflowCheck.php --class WorkflowCheck` | Petri net with a join, a fork and a weight-2 arc: if `can()` then `apply()` does not throw; the new marking is the old one minus `from` weights plus `to` weights; `getEnabledTransitions()` agrees with `can()`; the stored marking is valid | no error, 4 invariants | 19 states, depth 7; <= 6 fired, <= 3 tokens | `sanity/WorkflowCheckM1` (unmark weight 1): noticed. `M2` (enabled check uses `< 1`): noticed only after I wrapped `apply()` in `try`, see 4.2 |
| MethodMarkingStore | `c/workflow/WorkflowCheck.php` (first version) | - | refused: `MethodMarkingStore.php:121: The class ReflectionProperty was not found` | - | - |
| InMemoryStore + Key (Lock) | `c/lock/StoreCheck.php` | one writer or many readers; `exists()` is true exactly for the clients that were told yes (save, saveRead, promotion, demotion, delete) | no error, 2 invariants | 166 states, depth 7, 3 clients on one key | `sanity/StoreCheckM1` (promotion without `1 === count`), `M2` (demotion without removing the write lock): noticed |
| ArrayAdapter + CacheItem, real | `c/cache/ArrayCheck.php` | LRU of 2 items against a ghost list | "No error found", exit 0, but every call threw `Undefined constant CacheItem::RESERVED_CHARACTERS` (stub `ItemInterface` has no constants), see 4.1 | - | - |
| same, renamed copy `ArrayAdapterX`+`CacheItemX` | `c/cache/ArrayCheckX.php`; diffs `c/cache/ArrayAdapterX.diff.txt`, `CacheItemX.diff.txt` (constants of `ItemInterface` added to the copy, `(array) $item` replaced by public properties) | never more than `maxItems`; a kept key is a hit; an evicted key is a miss (LRU order, `hasItem` and `getItem` move to the end) | no error, 3 invariants | 79 states, depth 7, 3 keys, 6 operations | `sanity/ArrayCheckM1..M3` (evict last instead of first; hit does not move; `>` instead of `>=`): all noticed |
| StopwatchEvent | `c/stopwatch/EventCheck.php` (protected `getNow()` overridden by a counter) | `isStarted`, period count, `getEndTime` = last stop, `getStartTime` = earliest start, duration never shrinks, `stop()` closes the last started period | no error, 7 invariants | 3882 states, depth 10, 5 calls, t <= 4 | `sanity/EventCheckM1..M3` (end of first period; no open-period start; `array_shift` instead of `array_pop`): noticed (M3 only after I added the pairing invariant) |
| Stopwatch + Section | `c/stopwatch/SectionsCheck.php` | `__section__` runs while a section is open; the innermost section has no open child; a refused `stopSection` changes nothing; stopped sections are listed | no error, 4 invariants | 589 states, depth 6 | `sanity/SectionsCheckM1` (child event not stopped), `M2` (check after `start`): noticed |
| same, message | `c/stopwatch/StopMessageCheck.php` | `stopSection()` with nothing open gives the guard's message | violated: see finding F1 | 3 states | - |
| MultiplierRetryStrategy (+ RedeliveryStamp, stub Envelope) | `c/messenger/RetryCheck.php` | wait >= 0; <= max delay when set; retryable while `retries < maxRetries`; exact exponential delay without jitter; jitter within bounds | no error, 5 invariants | 25692 states, depth 5, 36 s; `random_int` over <= 9 values | `sanity/RetryCheckM1` (`maxDelay + 1`), `M2` (jitter x4): noticed |
| ResponseHeaderBag, real | `c/http/HeadersCheck.php` | - | exit 255 "The constructor throws with every argument": stub `HeaderBag` has no `UPPER`, see 4.1 | - | - |
| ResponseHeaderBag + HeaderBag, renamed copies | `c/http/CacheControlCheck.php` (`ResponseHeaderBagX.php`, `HeaderBagX.php`; `strspn()` written out, the only edit) | `hasCacheControlDirective` agrees with the header; never `public` and `private` after `setPublic`/`setPrivate`; header never empty; memo `tokenCacheControl` never stale | no error, 3 invariants | 358 states, depth 5, 4 operations | `sanity/CacheControlCheckM1` (public check removed), `M2` (memoized parse drops `private`): noticed |
| AttributeBag (default mode) | `c/attr/AttrCheck.php` | `all()`, `has`, `get`, `count`, `remove`, `clear`, `replace` against a ghost array | no error, 2 invariants | 39 states, depth 3. The `isolate`/`debug` modes were not tried | `sanity/AttrCheckM1` (`remove` keeps the value): noticed |
| SlidingWindow (RateLimiter, `@internal`, final) | `c/ratelimiter/WindowCheck2.php` | hits >= 0; `calculateTimeForTokens()` >= 0 and 0 exactly when a token is free | no error, 2 invariants (the clock stands still) | 75 states, depth 5 | `sanity/WindowCheckM1` (`>` instead of `>=`: noticed as DivisionByZeroError), `M2` (no `max(0, ...)`): noticed |
| same, `configure()` | `c/ratelimiter/WindowCheck.php` | raising the limit never adds hits | violated: `add(2)`, `configure(1)`, `configure(2)` takes the hit count from 2 to 3; FALSE ALARM, see 3.3 | - | - |
| RateLimiterFactory + limiters | `scen/limiter/scenarios/*.php` | - | refused at `RateLimiterFactory.php:68`: `DateTimeImmutable::createFromTimestamp() is not modelled` (4 scenarios) | - | - |

What I looked at and found right (read, and checked by the runs above): `Marking::unmark` order of checks, `Definition::addTransition` adds places, `Workflow::apply()` ordering of `leave`/`enter`/`setMarking`, `InMemoryStore` promotion and demotion, LRU of `ArrayAdapter::save()` (vacuum, `nextExpiry`), `StopwatchEvent::lap/ensureStopped`, `Stopwatch::openSection` (the check is made before the first `start`).

## 2. Track (b): scenarios

All under `scen/<name>/` with their own `composer.json` (the stand-ins read the project root). "Predicted" is what the real source does, decided before the run.
Doctrine's source is not on disk: "predicted" for Doctrine rests on my knowledge of ORM 3, not on a reading.

| Scenario file | What | Predicted (real source) | Tool | |
| --- | --- | --- | --- | --- |
| `afterbus/scenarios/ReceiptScenario.php` | root handler dispatches `OrderPlaced` (sync); its handler dispatches `SendReceipt` with `DispatchAfterCurrentBusStamp`; root then throws; `doctrine_transaction` bus | no receipt (the queue is dropped when the root fails) | invariant violated, receipt recorded | DISAGREE, false alarm, 3.4 |
| `afterbus/scenarios/DirectReceiptScenario.php` | the root handler dispatches the stamped message itself | no receipt | holds | agree; `NoStampReceiptScenario.php` (no stamp) is violated, as it should |
| `cache/scenarios/SaveFalseScenario.php` | `get()` callback sets `$save = false` | not cached, callback runs twice | violated: it was cached | DISAGREE, false alarm, 3.5 |
| `cache/scenarios/StampedeScenario.php` | two requests, `get()` with a slow callback | once in php-fpm (LockRegistry), twice in the CLI | violated (twice) | DISAGREE for the web, 3.6 |
| `cache/scenarios/StaleScenario.php` | `get()` read-through next to an update + `delete()` | stale value can stay | violated, trace: read, update, delete, write | agree |
| `lock/scenarios/NoRefreshScenario.php` | 15 s job, `createLock('..', 10)` | two jobs inside | violated | agree |
| `lock/scenarios/RefreshScenario.php` | same with `refresh()` every 5 s | one at a time | holds (41 states, depth 15) | agree; `LateRefreshScenario.php` (11 s) violated |
| `lock/scenarios/CheckThenWriteScenario.php` | `isAcquired()`, then 15 s, then write | violated | violated | agree |
| `lock/scenarios/CrashHoldingLockScenario.php` | `crashes: 1`, winner dies holding a 300 s lock, the other skipped | nobody works | violated | agree |
| `doctrine/scenarios/LockAfterReadScenario.php` | `find`, then `$em->lock($e, PESSIMISTIC_WRITE)`, `#[Version]` entity | the version check fails the loser: not oversold | holds, loser gets `OptimisticLockException` | agree (LIKELY) |
| `doctrine/scenarios/LockAfterReadCounterScenario.php` | same, no version | `lock()` does not reload: oversold | violated | agree (LIKELY) |
| `doctrine/scenarios/FindWithLockScenario.php`, `FindWithLockCounterScenario.php` | `find(.., PESSIMISTIC_WRITE)` in `wrapInTransaction` | holds | holds | agree; `FindWithoutLockScenario.php` violated |
| `doctrine/scenarios/LockOutsideTransactionScenario.php` | the same `find` with no transaction | `TransactionRequiredException` | the same exception, listed as "not an error by itself", exit 0 | agree on behaviour, see 4.2 |
| `doctrine/scenarios/RetryOptimisticScenario.php` | retry after `OptimisticLockException` on the same EntityManager | closed: `EntityManagerClosed` at the second `flush()` | violated, that exception | agree (LIKELY) |
| `doctrine/scenarios/UniqueRaceScenario.php` | find-or-create under a unique index; the loser audits afterwards | loser's EM is closed: `EntityManagerClosed` | violated, that exception | agree (LIKELY) |
| `retry/scenarios/RetryScenario.php` | 2 handlers, the second fails once, `retry_strategy` | the first handler is not run again | violated: mail recorded twice | DISAGREE, false alarm, 3.7 |
| `limiter/scenarios/*` (4) | consume with `CacheStorage`, with and without `LockFactory` | no lock: both accepted | not run: refused | - |

## 3. Findings

### 3.1 F1. `Stopwatch::stopSection()` with no open section gives the wrong message. CONFIRMED BY READING (cosmetic)
Smallest case: `(new Stopwatch())->stopSection('a')`. Result: `LogicException: Event "__section__" is not started.` The guard below it, `There is no started section to stop.`, is never reached.
1. `Stopwatch.php:84-86` `stopSection()` calls `$this->stop('__section__')` first.
2. `Stopwatch.php:115-117` `stop()` forwards to `end($this->activeSections)->stopEvent()`; with nothing open that is the root section.
3. `Section.php:113-117` `stopEvent()`: `__section__` is not in `$events` of the root, so it throws `Event "%s" is not started.`
4. `Stopwatch.php:88-90`, the explicit guard, comes after: dead code unless the user started an event called `__section__` in the root.
5. `__section__` is started only in `openSection()` (`Stopwatch.php:72`, after the push), so the root never has it.
Tool: `c/stopwatch/StopMessageCheck.php` gives the trace, `stop()` with `$lastMessage = 'Event "__section__" is not started.'`.
Refutation tried: (a) the root may hold `__section__` (no, only `openSection()` creates it, in the child); (b) a test that expects the message (none: `Tests/StopwatchTest.php` has no stop-without-open test). No state is corrupted; only the message. I did not see it reported.

### 3.2 FALSE ALARM: `keys()` lists a type that `has()` denies
`set('a', [])` or `setAll(['a' => []])`, then the next request: `keys()` = `['a']`, `has('a')` false, `peek('a')` the default. `AutoExpireFlashBag.php:97-110` (`set`, `has`, `keys`). `FlashBagInterface` says `keys()` is "all defined types" and `has()` "has flash messages". Documented meaning, not a bug. `c/flash/FlashCopyEmpty.php`.

### 3.3 FALSE ALARM: `SlidingWindow::configure()` raises the hit count when the limit is raised
`add(2)`, `configure(1)`, `configure(2)`: 2 hits become 3 (`SlidingWindow.php:58-66`: `fullWindows * newSize + min(rest, newSize)`). It is intended: `Window.php:50-61` says "a larger one doesn't free reserved windows", and `FixedWindowLimiterTest::testRaisedLimitKeepsReservationDebt` (line 343) pins it for the fixed window. The sliding window has no test for raising. `c/ratelimiter/WindowCheck.php`.

### 3.4-3.7 are TLA-PHP false alarms, not Symfony bugs; they are in section 4.4.

### 3.8 Read, not run, not reported
Two transitions of one name from the same place make `Workflow::apply()` run `leave()` twice on one marking and throw `The place "a" is not marked` (`Workflow.php:358` `isMarkingEnablingTransition` checks each arc alone; `leave()` at `:384` unmarks each arc). `WorkflowValidator.php:28-40` rejects such a definition, and `StateMachineValidator.php` allows only one `from`. Only an unvalidated `Definition` is affected. LIKELY harmless.

## 4. Problems of TLA-PHP

### 4.1 A stand-in silently replaces the real class (misleading, one wrong "no error")
`Program::locate()` checks `stubs/symfony.php` before composer. Classes with a stub: `EventDispatcher`, `HeaderBag`, `ParameterBag`, `Request`, `Response`, `RequestStack`, `Envelope`, `Lock`, `LockFactory`, `Contracts\Cache\ItemInterface`, `Clock`... A check that extends or holds the real class gets the stub, and nothing says so.
- `c/events/DispatcherCheck.php --class DispatcherCheck`: `parent::__construct()` gives `Cannot call constructor` (the real `EventDispatcher.php:42` has one); without it, `hasListeners() is not modelled`. The README's own advice (check EventDispatcher by extending it) cannot work.
- `c/http/HeadersCheck.php`: the real `ResponseHeaderBag` meets the stub `HeaderBag`: `Undefined constant ResponseHeaderBag::UPPER`, headline "The constructor throws with every argument it was given", exit 255.
- `c/cache/ArrayCheck.php`: the stub `ItemInterface` is empty, so `CacheItem::RESERVED_CHARACTERS` and `METADATA_*` (`Contracts/Cache/ItemInterface.php:28-50`) do not exist. Every call of the real `ArrayAdapter` throws `Error`. Verdict: **"No error found", exit 0, all invariants "hold"** (7 states). That one is a wrong verdict (see 4.2).
Suggestion: say "class X comes from the stand-in `stubs/symfony.php:LINE`" in Notes whenever a class under check or one of its parents is a stub.

### 4.2 Errors and exceptions of public methods are invisible
- `problems/ErrorEveryCall.php`: the only method does `intdiv(1, 0)` (DivisionByZeroError). Output "No error found", exit 0, no note, no warning (exact translation). In the interpreter (`c/cache/ArrayCheck.php`) the same appears only as a Note line, with exit 0.
- `problems/MissedThrow.php`: a method documented `@throws never` throws `InvalidArgumentException` in a reachable state: "No error found". By design (README: a call that throws keeps its changes), but there is no attribute for "must not throw". My Workflow check missed mutation M2 until I wrote `try { apply() } catch (\Throwable) { $this->threw = true; }` (`c/workflow/sanity/WorkflowCheckM2.php`, first version).
- `scen/doctrine/scenarios/LockOutsideTransactionScenario.php`: the only process always throws; exit 0 "No error found" (the exception is under "not an error by itself").

### 4.3 `--max-states` counts states outside the `#[Constraint]`
`c/events/RealCheck.php --class RealCheck`: "Not finished: there are more than 200000 states. Bound them with #[Constraint]", while the last line says "43068 distinct states". `ObjectChecker.php:430` tests `count($this->states)`, which includes the states that the constraint cut off. The advice cannot help; ranges can.

### 4.4 Stand-ins that disagree with the real source (false alarms, all CONFIRMED BY READING)
Each: scenario, trace, real lines, stub lines.

**A. Nested `DispatchAfterCurrentBusStamp`** (`afterbus/scenarios/ReceiptScenario.php`). Trace: `place: insert purchase`, then "receipts: + 1", no step after it. Real: the middleware has one queue per root dispatch. `DispatchAfterCurrentBusMiddleware.php:69-80` queues a stamped message while `isRootDispatchCallRunning`; `:90-103` an unstamped nested dispatch just runs inside the same root; `:117-121` when the root fails the whole queue is dropped (`truncate(null)`); `:134-` the queue is sent only after the root is done. Stub: `stubs/symfony.php:379` queues in `$this->later`, `:405-406` each `handle_()` starts its own queue, `:432-436` sends it as soon as that nested message is handled, inside the root's transaction. Predicted holds, tool violated. Direct dispatch from the root (`DirectReceiptScenario.php`) agrees.

**B. `$save = false` is ignored** (`cache/scenarios/SaveFalseScenario.php`; trace: "cache: write 'rates' = fallback"). Real: `ContractsTrait.php:119`, `CacheTrait.php:54`, `ArrayAdapter.php:115` all write `if ($save && ...)`. Stub: `stubs/symfony.php:551-562` `ModelledPool::get()` passes `$save` to the callback and never reads it.

**C. No stampede lock** (`cache/scenarios/StampedeScenario.php`; trace: both requests read "nothing", both compute). Real: `ContractsTrait.php:42-48` sets `LockRegistry::compute` as wrapper unless `PHP_SAPI` is cli/phpdbg/embed; `LockRegistry.php:94-153` takes a flock per key and the loser re-reads the cache. So in php-fpm the callback runs once per host, in the CLI (workers) twice. The stub always models the CLI. The scenario cannot say which one a process is.

**D. A retry runs handlers that already succeeded** (`retry/scenarios/RetryScenario.php`; trace: "worker takes Signup -> throws RuntimeException, mails: + 7", retry, "mails: + 7"). Real: `HandleMessageMiddleware.php:174-183` skips a handler whose `HandledStamp` is on the envelope (name from `HandledStamp.php:38-41`); `Worker.php:416-418` takes the envelope from `HandlerFailedException` (which carries the stamps of the handlers that succeeded) for the retry; `SendFailedMessageForRetryListener.php:70` sends that envelope. Stub: `stubs/symfony.php:441-445` `work()` builds `new Envelope(thaw(message))` without stamps, so every handler runs again. Predicted holds, tool violated.

### 4.5 Refusals that block Symfony 8 code (all with file and line, exit 255)
`problems/gaps/`: `DateTimeImmutable::createFromTimestamp()` (PHP 8.4; blocks every RateLimiter limiter, `RateLimiterFactory.php:68`, `Rate.php:100`, `FixedWindowLimiter.php:91`...), `strspn()`, `ReflectionProperty`/`ReflectionMethod` (MethodMarkingStore), `(array) $object` with protected properties (`ArrayAdapter.php:194`), `$this->x = &$y` (`AutoExpireFlashBag.php:44`, `AttributeBag.php:52`), `Clock::get()` (`RedeliveryStamp.php:28`). Also `serialize()`, `get_called_class()`, `$GLOBALS`. The messages are clear; only `ReflectionProperty ... was not found. The scenario can give a class ... #[Bind]` is misleading for a PHP built-in, in a class check.

### 4.6 Smaller
- `problems/InfDisplay.php`: a `float` holding `INF` prints as nothing in a trace (`$limit = , $n = 0`; seen in `ArrayAdapter` traces as `nextExpiry: ,`).
- `problems/entity-outside-src/`: an entity class that PSR-4 finds but that is not under `src/` is not mapped; the failure is `setUp() failed ... Table 'thing' doesn't exist`, with no hint (a first attempt with `getRepository()` said `Class is not a valid entity`).
- `staticVariables()`-style invariants that change a static are refused ("changes the object"), correctly.

### 4.7 Fidelity (what worked)
84 invariants over PHP semantics (`problems/Semantics.php`, `Semantics2.php`: array union/merge/slice/splice/filter/unique/sort/ksort/krsort order, numeric-string keys, loose comparisons, string increment, `sprintf`, `round`, `intdiv`, `%`, float to string, `finally` order, references in `foreach`, late static binding, magic methods, ArrayAccess, generators keys, `match`, enums, `var_export`, `preg_*`, `json_encode`). All hold; my two failures were my own mistakes (`json_encode(1.0)` is `1` without `JSON_PRESERVE_ZERO_FRACTION`). `NumericKey.php`: `'1'` becomes the int key 1, as in PHP. The interpreter also ran the real `Workflow`, a copy of the real `EventDispatcher` (references in `foreach`, first-class callables) and `Closure::bind` of `ArrayAdapter`; it never touched `WeakMap` (lazy listeners were not used).

## 5. Sanity ("no error" -> break once, was it seen)

All mutations are in `*/sanity/`. Classes: 24 mutants, 24 noticed (WorkflowCheckM2 and EventCheckM3 only after I strengthened my own check, which is the point: the first versions of those two properties were too weak, the tool was right). Scenarios: `NoStampReceiptScenario`, `LateRefreshScenario`, `FindWithoutLockScenario`, `LockAfterReadCounterScenario` break the four that held; all violated.

## 6. Repeating

`./run-all.sh > results.txt` (about 7 minutes, one process at a time). Copies of Symfony files are in `c/*/` next to their checks; each was made with `copyclass.py`.
