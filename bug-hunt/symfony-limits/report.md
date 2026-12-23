# Symfony RateLimiter / Lock / Semaphore with TLA-PHP: report

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

Area: `src/Symfony/Component/{RateLimiter,Lock,Semaphore}` of Symfony 8.3 (ceef123b).
Nothing in the framework was executed: no composer, no PHPUnit, no code from the sources. The sources were only read and fed to
`tla php` (all refused, see "TLA-PHP problems"). Everything below is a hand reduction (`models/`, `specs/`) checked with TLA-PHP,
and with the real TLC where I doubted a result. "Not reproduced by running" applies to every finding.

All commands are in `run-all.sh` (`sh run-all.sh quick`, about 30 s; `sh run-all.sh full`, a few minutes more). Paths are relative to
`bug-hunt/symfony-limits`.

## Summary

| # | Finding | Verdict |
|---|---------|---------|
| 1 | A failed `Lock::acquire()` / `acquireRead()` on a lock that is already held resets the `Key` lifetime and leaves it at `now + initialTtl`; `isExpired()` / `getRemainingLifetime()` then overstate the life of the lock that is still held (e.g. after a failed promotion) | LIKELY |
| 2 | `Semaphore::acquire()` / `refresh()` read the clock for the `Key` lifetime after the store call; the Redis store computes the expiry before it. A semaphore can report "not expired" after its slot was purged and given away | LIKELY |
| 3 | Semaphore `RedisStore::exists()` ignores the expiry, unlike `Lock\RedisStore::exists()` and `Semaphore\LockStore::exists()` | LIKELY (reading only) |
| 4 | `CompoundLimiter::consume()`: a refused request still consumes tokens in the limiters before the refusing one | KNOWN/DOCUMENTED |
| 5 | Remaining tokens of a reservation are negative for FixedWindow and SlidingWindow, 0 for TokenBucket | KNOWN for peeks (tests), LIKELY inconsistency for `reserve()` |
| 6 | At the exact end of a window a `retryAfter` / `timeToAct` is only good strictly after the announced instant (closed window end, strict decay threshold, float rounding) | LIKELY, only at exact float equality (fake clocks) |

No violation was found in the arithmetic of the three policies (retryAfter, resetAt, timeToAct, remaining tokens, debt carried over by
reservations, storage expiry), in `InMemoryStore`, in `FlockStore` with `removeOnRelease`, in the Redis lock protocol (as
long as the Key lifetime is left alone), in `CombinedStore` (consensus and unanimous, with failing stores), nor in the strategy classes.

---

## Findings

### 1. A failed acquire on a held lock moves the Key lifetime (LIKELY)

- **Where**: `Lock/Lock.php:69` and `:121` (`$this->key->resetLifetime()` first thing in `acquire()` / `acquireRead()`), then the store:
  `Store/RedisStore.php:88` / `:128` (`$key->reduceLifetime($this->initialTtl)` before the script, so it runs also when the script fails),
  same pattern in `PdoStore.php:88`, `DoctrineDbalStore.php:107`, `MongoDbStore.php:228`, `MemcachedStore.php:55`. Failure handling:
  `Lock.php:105-112` returns `false` (non-blocking) and restores nothing. The same predicate is what `Lock` itself uses to decide a lock is
  lost (`Lock.php:95`, `:152`, `:187`: `if ($this->key->isExpired()) { release(); throw ... }`).
- **Scenario** (RedisStore, `createLock('r', 30)`, store `initialTtl` left at 300):
  1. P `acquireRead()`: `saveRead` stores P with a 300 s expiry (`Lock.php:121` -> `RedisStore.php:128-129`), then `refresh()` (`Lock.php:148-150`)
     puts it off to 30 s (`RedisStore.php:172`). Redis: P expires at t0+30. Key lifetime: t0+30.
  2. Q `acquireRead()` also holds the lock.
  3. At t1 < t0+30 P calls `acquire()` to promote. `Lock.php:69` sets the lifetime to null, `RedisStore.php:88` sets it to t1+300, the script
     answers `false` (`ZCOUNT > 1`, no `__write__`, `RedisStore.php:71-73`), `LockConflictedException`, `Lock.php:105-112` returns false.
     The read lock is still held (`LockTest::testReleaseOnDestructionAfterFailedPromotion` relies on that). Lifetime: t1+300.
  4. After t0+30 P's entry is expired. Q releases; any writer W calls `acquire()`: the script purges P and grants W.
     `P->isExpired()` is `false` and `P->getRemainingLifetime()` is about 270 s, until t1+300.
- **Consequence**: `isAcquired()` (it asks the store) answers correctly; `isExpired()` and `getRemainingLifetime()` say P and W both hold the lock for up to
  `initialTtl - ttl` seconds. Only code that trusts these two to know whether it still holds the lock is hit. Likelihood: low to medium
  (needs a repeated `acquire()` on a held lock, a lock TTL below the store's `initialTtl`, and a reader of `isExpired()`).
  The same shape exists in `Lock::refresh()` (`Lock.php:183`, a conflict leaves `now + ttl`) and in `Semaphore::refresh()` (`Semaphore.php:93-104`:
  after `SemaphoreExpiredException` the lifetime is null, so `isExpired()` is false and `getRemainingLifetime()` null, "does not expire").
- **Property**: the class's own use of `Key::isExpired()` as "the lock is lost" (`Lock.php:95/152/187`). `LockInterface::isExpired()` has no docblock.
- **Fix**: in `Lock::acquire()` / `acquireRead()` (and `refresh()`) remember the previous expiring time and restore it when the call
  ends with a conflict; or make stores call `reduceLifetime()` on a copy and commit after the script succeeded (then take the clock before the call).
- **Files**: `specs/RedisLock.tla` + `RedisLock.cfg`. Command:
  `tla check specs/RedisLock.tla` -> `Invariant MutualExclusionIdle is violated`, 18 steps (the model finds a variant where P's call overlaps W's:
  P `acquireRead` again while its entry has expired, W takes the lock, P's call fails; 223,441 states generated, 92,695 distinct, depth 18; the
  same numbers from real TLC). `tla check specs/RedisLock.tla -config specs/RedisLock_fixed.cfg` (`RestoreOnFail = TRUE`, the failed call leaves
  the lifetime alone) completes with no error: 4,612,657 states generated, 1,593,696 distinct, depth 33 (identical in TLC). So the violation is due to
  this line of behavior and nothing else in the protocol. `RedisLock_promo.cfg` (invariant `MutualExclusionAfterFailedPromotion`) finds the same in a
  failed promotion (18 steps).
  Model reduction: scripts atomic (`save`, `saveRead`, `putOffExpiration`, `delete`), purge only where the Lua purges (not in `putOffExpiration`
  and `delete`), clock ticks, 2 processes, `InitialTtl = 3`, `LockTtl = 2`, `MaxNow = 6`; "believes" = last successful mode and `!isExpired()`.

### 2. Semaphore: the lifetime is read after the store call (LIKELY)

- **Where**: `Semaphore/Semaphore.php:67-69` (`resetLifetime()`, `store->save()`, then `key->reduceLifetime($ttl)`) and `:93-95` (`refresh()`).
  `Store/RedisStore.php:88-96`: the expiry is `now + ttl` with `now = microtime(true)` read when the argument array is built (line 90), before the
  network call; the Lua script purges every member whose score is `<= now` (`:57`). The Lock stores do it the other way round
  (`reduceLifetime()` before the command, e.g. `Lock/Store/RedisStore.php:88`, `PdoStore.php:88`), so the client's belief ends before the store's.
- **Scenario** (limit 1, ttl T): P calls `acquire()`; the script runs and stores expiry e = t+T; the reply, or P itself, is delayed by d (round trip,
  connection retry after `NOSCRIPT`, GC pause); P reads the clock: lifetime = t+d+T. At e <= now < e+d a second process Q calls `acquire()`;
  its script purges P (`ZREMRANGEBYSCORE ... now`) and grants Q. For d seconds `P->isExpired()` and `Q->isExpired()` are both false.
- **Consequence**: the number of semaphores that say "valid" exceeds the limit during d (usually milliseconds, unbounded with a stall). The store never
  holds more than `limit` slots (the model checks that too).
- **Property**: `limit` of `SemaphoreFactory::createSemaphore()` ("limit how many processes access a shared resource at the same time",
  `SemaphoreFactory.php` class docblock) and `isExpired()`.
- **Fix**: call `$this->key->reduceLifetime($ttl)` before `store->save()` / `putOffExpiration()` (after `resetLifetime()`), as the Lock component does; keep
  the later value only if the store call succeeded.
- **Files**: `specs/SemaphoreRedis.tla`; `tla check specs/SemaphoreRedis.tla -config specs/SemaphoreRedis_FALSE.cfg` -> `LimitRespected` violated in 9
  steps (3,047 states). `-config specs/SemaphoreRedis_TRUE.cfg` (mutant: lifetime before the call) -> no error, 79,240 generated, 31,927 distinct,
  depth 16, identical with real TLC. Fresh acquires only (`~held[p]` in `Begin`); re-acquire of a held semaphore is the question of finding 1.
  I did not compare with released Symfony versions (no network): do not read this as "regression".
- Related, not modelled: `Semaphore/Store/RedisStore.php` takes the time from the client (`ARGV[2]`) whereas `Lock/Store/RedisStore.php:343-378` asks
  Redis (`TIME`). Two PHP hosts with a clock difference purge each other's live slots or keep dead ones. The Lock stores that use client clocks
  (Pdo `PdoStore.php:27`, Dbal `DoctrineDbalStore.php:46`, Mongo `MongoDbStore.php:43`) say so in their class docblock ("CAUTION: ... synchronized clocks"); I found no such warning in the Semaphore component.

### 3. Semaphore Redis `exists()` ignores the TTL (LIKELY, reading only)

`Semaphore/Store/RedisStore.php:158-167`: a bare `ZSCORE {key}:weight token`. `weightKey` is only cleaned by `save()` (`ZINTERSTORE`, `:57-58`), so after the TTL
and until the next `save()` by anybody, `exists()` / `Semaphore::isAcquired()` / the `__destruct` test (`Semaphore.php:57`) answer `true`.
`Lock\RedisStore::exists()` purges first (`Lock/Store/RedisStore.php:231-232`) and `Semaphore\LockStore::exists()` deliberately treats locally expired slots as lost
(`LockStore.php:79`, test `LockStoreTest::testExistsReleasesLocallyExpiredSlots`). Consequence: `isAcquired()` is not a reliable "still mine" after the TTL; it
becomes correct only when a competitor has taken the slot. Related and benign: `putOffExpiration()` (`:112`) revives an expired, not yet purged entry
(`ZADD` returns 0); nobody else could have taken it because every `save()` purges first. Fix: make `exists()` a script that compares the score with the time.

### 4. CompoundLimiter consumes from earlier limiters when a later one refuses (KNOWN/DOCUMENTED)

- Task property: "CompoundLimiter does not consume from one limiter when another refuses". `CompoundLimiter.php:41-55` calls `consume()` on each limiter in order and
  `break`s at the first refusal; the limiters before it are already consumed.
- Documented: `Tests/CompoundLimiterTest.php:60` ("Limiter 1 was consumed before limiter 2 rejected the request") and CHANGELOG 8.2 ("stop at the first limiter that rejects").
  The cost is that with `[hourly, per-second]` every refused burst request still burns an hourly token.
- File: `models/CompoundLimiterModel.php`; `tla php models/CompoundLimiterModel.php` -> `refusedRequestConsumesNothing` violated in 2 steps (`consume(tokens: 2)`:
  limiter 1 used 2, request refused by limiter 2).

### 5. Negative remaining tokens (KNOWN for peeks, LIKELY inconsistency for reserve)

`TokenBucketLimiter.php:116` reports `0` remaining for a reservation that goes into debt; `FixedWindowLimiter.php:138-139` and `SlidingWindowLimiter.php:123` report
`limit - hits`, which is negative (the model sets a ghost flag `negativeReservation`; reachable). For `consume(0)` the negative value is asserted by tests
(`SlidingWindowLimiterTest.php:223` = -5, `TokenBucketLimiterTest.php:375` = -2), for `reserve()` it is not. Someone who prints `getRemainingTokens()` of a reservation
as `X-RateLimit-Remaining` gets -5 with two policies and 0 with the third. Low.

### 6. Exact-boundary edges (LIKELY, negligible with a real clock)

- `Window.php:67` (`add()` rolls the window only when `now - timer > interval`) and `:95` (`elapsed <= interval` keeps the old count) make the window end *closed*, but
  `calculateAvailabilityTime()` (`:115-124`) answers `timer + k*interval` as the instant the tokens are free. At exactly that instant a consume is refused again.
  `retryAfter` is `ceil()`-ed to a whole second and `timeToAct` is `now + ceil(avail - now)`; both equal the closed end when `timer` has no fractional part.
  The FixedWindow model sets the ghost flag `edge` (reachable) and the checks pass with a tolerance of one tick.
- `SlidingWindow.php:137-140` waits until the weighted count is *strictly* below a threshold; `timeToAct = now + wait` (`SlidingWindowLimiter.php:123`) is the infimum, not attained.
- Float: `floor($last * (1 - $pct) + $hits)` (`SlidingWindow.php:102`) differs from the exact value at some integral offsets: `last=5, I=5 s, 4 s elapsed` gives 0 instead of 1
  (checked with plain PHP arithmetic: 10 of 504,000 sampled cases (`I<=3600, last<=20, k<8 s`) differ).
- Every real-clock case has fractional seconds; the cases show up with `ClockMock` or with a coarse clock.

---

## Checked and found correct (with bounds)

All times in ticks of 1/2 s (`S = 2`), interval 4 ticks (2 s) unless noted; "calls" = `consume(0..L)` and `reserve(0..L, maxTime in {null,0,1 s,2 s,4 s})` in any order
with a clock tick in any state; storage expiry included (`InMemoryStorage`); each model decides the contracts at the moment of the call, from the *stored* state with
the same fetch/expire/roll logic as the code, so "retryAfter is enough" means "a consume at that instant is accepted, with nothing else happening".

| What | Model | Bounds | Result |
|---|---|---|---|
| TokenBucket: remaining in range, `retryAfter` enough and not a second late (refusals, peeks), wait > 0 on refusal, never more tokens handed out than `burst + rate*elapsed` (consumes and reservations), resetAt = full capacity (not late, not early), bucket <= burst, expiry keeps the debt | `models/TokenBucketModel.php` | burst 2, rate 1 per 4 ticks; also burst 3, rate 2 per 3 ticks (`models/TokenBucketModel_A2B3R3.php`); horizon 12 / 10 ticks | no violation, 2,803 / 2,440 distinct states, 3 s |
| FixedWindow (`Window`, no anchor): same contracts plus timeToAct honoured, "no more than L per window started since the first" (the debt carried when the window rolls), expiry of the entry | `models/FixedWindowModel.php` | L = 2, 12 ticks | no violation (only the `edge` flag), 5,467 states, 10 s |
| SlidingWindow incl. `createFromPreviousWindow`, `getFullCapacityTime`, `calculateTimeForTokens` both branches, reserve debt, expiry | `models/SlidingWindowModel.php` | M = 2, I = 4; M = 3, I = 6 (`models/SlidingWindowModel_M3.php`); 12 / 14 ticks | no violation, 2,052 / 4,859 states, 9 s |
| `InMemoryStore` (shared, exclusive, promotion, demotion, delete, `exists`): exclusive holder alone, `save` succeeds iff nobody else holds, `saveRead` iff no other writer, `exists` = holding | `models/InMemoryStoreModel.php` | 3 tokens, any order | no violation, 39 states |
| `FlockStore` with `removeOnRelease`: mutual exclusion shared/exclusive, promotion/demotion (non-atomic: unlock then lock), blocking and non-blocking, crashes, the file at the path is the one held | `specs/FlockStore.tla` (+`_p3`) | 2 procs, 4 inodes (32,177 states, 0.5 s); 3 procs, 5 inodes (3.58 M generated, 514,392 distinct, 35 s with 2 workers); default store (no removal), 3 procs | no violation; TLC gives identical counts on the 2-proc run |
| `ConsensusStrategy` / `UnanimousStrategy`: `canBeMet(f, n) <=> isMet(n-f, n)`, two quorums intersect | `specs/Strategies.tla` with `tla eval` | n in 1..9 | true |
| `CombinedStore` save / failure cleanup with `Consensus` over 3 stores and `Unanimous` over 2, store errors with or without effect (`errApplied`, `errLost`), partial `delete`, crashes, expiry and `Key` lifetime: mutual exclusion and "a believer owns a live quorum" | `specs/CombinedStore.tla` | 2 procs, ttl 2, 4 ticks: consensus/3 no faults 2.02 M generated, 594,018 distinct (TLC identical); consensus/3 with faults 27.3 M generated, 4.15 M distinct (real TLC only); unanimous/2 with faults 651,036 / 116,731 (TLC identical) | no violation |
| Redis lock protocol (`save`, `saveRead`, `putOffExpiration` without purge, `delete`, `__write__` marker, promotion, demotion, expiry): mutual exclusion of believers, as long as a failed call does not move the Key lifetime (finding 1) | `specs/RedisLock.tla` `_fixed` | 2 procs, `InitialTtl 3`, `LockTtl 2`, 6 ticks | no violation, 4.6 M states |

Not modelled, only read: the SQL stores, Mongo, Memcached, Zookeeper (they call `reduceLifetime()` before the command and take the expiry from the server, `CEIL`-ed, so the
client's belief ends first; I saw no violation, but nothing was checked); `CalendarAlignedWindow` (DST, month arithmetic: "month end" drift is asserted by
`FixedWindowLimiterTest.php:525`); `RateLimiterFactory` id concatenation (`id.'-'.$key` collides for `a-b`+`c` / `a`+`b-c`); `LockStore::createLocks()` of the
semaphore (its "no chance" early exit at `LockStore.php:179` is looser than possible, which only costs attempts); `TimeUtil::dateIntervalToSeconds()` uses `time()`, so
a `P1M` window or refill interval has 28-31 days depending on the day it is evaluated (window length of a stored entry changes between requests).

Mutations used to show that the models can fail (`models/mutants/`): TokenBucket (timer not advanced, retry from now, debt clamped, expiry without debt, floor instead of
ceil in resetAt) FixedWindow (calcTime without -1, reset zeroes the debt, expiry ignores debt, carried drops debt, no retry after exhaust, resetAt ignores debt),
Sliding (threshold without +1, resetAt ignores decay, expiry ignores debt, roll drops debt, inWindow without -1), InMemoryStore (promotion with other readers, demotion of
a foreign write lock, delete forgets reader), FlockStore (no inode check: violation in 15 steps), CombinedStore (quorum of 1, lifetime never reduced). Each is reported
by an invariant. Reachability: the debt path, the negative reservation and the `edge` flag are reachable (an invariant claiming the opposite is violated).

---

## TLA-PHP problems

**Real framework files, refused by `tla php`** (messages verbatim, how often):

| Message | Files (25 tried; each output was cut at 6-8 lines, so these are lower bounds) |
|---|---|
| `The type float of property $timer is not supported; use int, bool, string, an enum or an array` (Window, SlidingWindow, TokenBucket, Reservation, both `Key`) | 6 files |
| `The type DateInterval ... is not supported: no enum with this name was found` (Rate, FixedWindowLimiter, SlidingWindowLimiter, CalendarAlignedWindow, RateLimit; also `LockFactory` in Semaphore\LockStore) | 6 files |
| `The type ...Rate / ...Key ... is not supported: only enums are, not other objects` (TokenBucket, TokenBucketLimiter, Lock, FlockStore, Semaphore) | 5 files |
| `The type \Redis|\Relay\Relay|... of parameter $redis is not supported; use int, bool, string, an enum or an array` (Lock\RedisStore) | 1 file |
| `Traits are not supported` (3 limiters, CombinedStore x2, Lock, RedisStore, Semaphore) | 7 files |
| `X::__unserialize() is not supported: PHP calls it in places the translation does not see` / `__destruct()` | 8 / 2 |
| `The translation needs to know what the array in ... holds: add @var / @param ...` | 6 (message is clear) |
| `X has no properties, so it has no state to check` (the two strategies, `TimeUtil`) | 3 |
| `\$lockPath is string|null, which has no finite set of values to try` (FlockStore constructor) | 1 |
| `This file declares no class` (trait) | 1 |

All 25 files were refused, mostly for `float` (microtime), objects and traits: **time as `float` is the biggest wall**, so every
model needed a scaled-integer clock and a hand reduction. While reducing, `try/catch` was refused twice in `InMemoryStoreModel` ("An exception ends the call in the model; it cannot be
caught inside the class"; the same for `try ... finally` in a probe), and once `array<int, bool>|null` in a boolean position ("is used where the translation needs bool: write the comparison"); a public method with an unbounded `int` parameter needs `#[Range]` / `@param int<..>` (clear message).

**Confusing or missing messages**
- `The type DateInterval of property $interval is not supported: no enum with this name was found` for a real, existing class: the tool looks the class up as an enum. For a class
  from the project it says "only enums are, not other objects". Same limit, two different texts, the first one misleading.
- `(int) ceil($x / 2)`, `floor`, `round`, `(int) ($x / 2)`: just "Not supported: `...`" with no hint (`intdiv` is the answer); `time()` and `sprintf()` do get "not one the translation knows".
- Only the first refusal of a method is reported, so a list of all refusals needs several runs (probe: `models/tlaphp-probes/Probe3.php`).
- A class with only pure methods (`ConsensusStrategy`, `TimeUtil`) cannot be checked at all; I used `tla eval` on a hand-written TLA+ copy. A way to check
  `#[Invariant]` over the arguments of static/pure methods would have covered the strategies directly.

**Missing features that cost time**
- Ghost state. Auxiliary fields (last result, last retry, last time) are part of the state. My first TokenBucket model with 5 such fields: more than 120 s,
  1.3 M states generated and 97,590 distinct and not finished; the same contracts checked inside the method into one `$violation` integer: 2,803 states, 1.7 s. No `#[Ghost]` /
  VIEW to leave fields out of the state identity.
- Trace output prints every property on every step (12 lines per step for my models); with ghost fields it is hard to read. A "changed fields only" option would help
  (I filtered with `grep`/`awk`).
- `timeout` kills the run and the output ends at the last `Progress` line: no counts at the end.
- Speed: same spec, same counts, `specs/CombinedStore.tla` consensus/3, no faults (2,019,755 generated, 594,018 distinct): TLC 1 worker 6 s, TLA-PHP 1 worker 38 s.
  FlockStore 3 procs: 35 s with 2 workers; RedisLock fixed (4.6 M generated): under 120 s with 2 workers (not timed more exactly).

**Differences from TLC** (one case; `specs/FlockStore.tla` + `specs/FlockStore_nocheck.cfg`)
- Counts at the first violation differ slightly, the trace and the depth are the same: TLC 8,628 generated / 1,950 distinct / 316 left; TLA-PHP 8,642 / 1,951 / 315. I think
  TLA-PHP finishes the successors of the current state before checking them. In the other violating run I compared (RedisLock: 223,441 / 92,695 / 21,904) the counts were identical.
- On finished runs, counts agree with TLC every time: FlockStore 32,177 / 6,544 / depth 30; RedisLock_fixed 4,612,657 / 1,593,696 / 33; CombinedStore unanimous 651,036 / 116,731 / 25;
  consensus/3 2,019,755 / 594,018; SemaphoreRedis 79,240 / 31,927 / 16.
- `\A n \in S, f \in 0..n : ...` ("Unknown operator `n`") is rejected by TLA-PHP, `tla eval` and SANY alike: same behavior, not a bug.

**Supported and worked well**: nested `array<int, array<int, bool>>` with `isset`/`unset`/`count`/`??`, static methods, `foreach` over a literal list, `intdiv`, `min`/`max`, `<=>`, constants,
`#[Constraint]`, `@param int<0, 2>` and `-1|0|2|4` literal unions, methods called from invariants, `throw` (the call ends, changes kept), exit code 12 on a violated invariant.

---

## Files

- `models/TokenBucketModel.php`, `FixedWindowModel.php`, `SlidingWindowModel.php`, `InMemoryStoreModel.php`, `CompoundLimiterModel.php`: each class has the list of reductions
  in its docblock and the original `file:line` on each statement (`F:` FixedWindowLimiter, `W:` Window, `SL:` SlidingWindowLimiter, `SW:` SlidingWindow, `L:` TokenBucketLimiter,
  `TB:` TokenBucket, `RA:` Rate, `ST:` InMemoryStorage, `IM:` InMemoryStore, `CL:` CompoundLimiter). Run: `php bin/tla php models/X.php`.
- `models/TokenBucketModel_A2B3R3.php`, `models/SlidingWindowModel_M3.php`: the other parameter sets (the main model with other constants).
- `models/mutants/`: the mutants listed above (same command; the class name differs from the file name only by the prefix).
- `specs/FlockStore.tla`, `RedisLock.tla`, `CombinedStore.tla`, `SemaphoreRedis.tla`, `Strategies.tla` and their `.cfg` files:
  `tla check specs/X.tla [-config specs/X_variant.cfg]`; real TLC: `java -XX:+UseSerialGC -cp .../tlc/tla2tools.jar tlc2.TLC -noTE -metadir <dir> -config specs/X.cfg specs/X.tla`.
- `models/tlaphp-probes/`, `tlaphp-minimal/`: refusals and the `Unknown operator` case.
- `run-all.sh`.
