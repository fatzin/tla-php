# Laravel 13.x (09afe3a) cache, locks and limiters, hunted with TLA-PHP

> Added later: this report was written from reading and models alone. The findings that made it
> into the table of [bug-hunt](../README.md) were then reproduced on the running framework: see
> [reproductions](../reproductions/README.md). Any other finding here was not.

Area: `src/Illuminate/Cache` (locks, stores, Repository, RateLimiter, Limiters) and `src/Illuminate/Redis/Limiters`.
Nothing of the framework was executed or installed. Every finding below is "not reproduced by running": the
verdicts come from tracing the real lines by hand, backed by models whose actions are the atomic steps of those lines.
(The only things I ran outside TLA-PHP/TLC were two `php -r` one-liners to confirm PHP semantics:
`1766000000 >= ""` is `true`, and `range(1, 0)` is `[1, 0]`.)

Directory: `bug-hunt/laravel-locks`. Everything reproduces with
`./reproduce.sh` (all) or `./reproduce.sh <dir>`; each check runs under `timeout 120`, one at a time
(the 16-config matrix in `filelock/` ran two configs in parallel with `xargs -P2`).
TLA+ models were run on **both** TLA-PHP and the real TLC (`run_matrix.sh CFG MODULE` prints both).

## Summary

| # | Finding | Verdict | Likelihood | Impact |
|---|---|---|---|---|
| F1 | `ArrayLock` treats an expired lock as locked / owned / releasable | CONFIRMED BY READING | certain with `array` driver (tests) | wrong `isLocked()`, `isOwnedByCurrentProcess()`, `release()` after expiry; tests pass where prod differs |
| F2 | `FileStore::getPayload()` unlinks without a lock: two holders of one `FileLock` | CONFIRMED BY READING | low per lock, but any `release()` after expiry or `isLocked()` poll can trigger it | mutual exclusion broken |
| F3 | `RateLimiter::increment()`: a concurrent first hit overwrites another hit (`put`); immortal counter on a stall | CONFIRMED BY READING | needs parallel first hits of a window (bursts) | undercount by k hits, TTL reset |
| F4 | `Repository::flexible()` lock defaults to `seconds = 0`: a crashed refresher orphans the lock for ever (Redis, Memcached, File, Array) | LIKELY (design hazard) | needs a process death inside the deferred callback | background refresh never happens again for that key |
| F5 | `Cache::memo()->add()` is not atomic and reads the per-request memo | CONFIRMED BY READING | any `memo()->add()` | `add()` returns true over an existing value |
| F6 | `DatabaseStore::increment/decrement` works on an expired, not yet purged row | CONFIRMED BY READING | any counter with TTL on the database driver | returns `old+1` of a dead value; result lost |
| F7 | Limiter `block($timeout)` compares whole seconds: gives up early | CONFIRMED BY READING | every call | `block(1)` may stop after 250 ms, `block(3)` after 2.25 s |
| F8 | `limit(0)`: Redis funnel allows 2, Duration limiter `allow(0)` allows 1 per window, Cache funnel allows 0 | CONFIRMED BY READING | only with a limit computed as 0 | limit exceeded |
| F9 | `availableIn()` can be 0 while `tooManyAttempts()` is true (Redis, Array stores) | CONFIRMED BY READING | every blocked window, up to 1 s | `Retry-After: 0` while still blocked |

Plus a list of smaller divergences and known behaviours at the end of the findings.

---

## F1. ArrayLock: an expired lock is still "locked", "owned" and releasable

**Verdict:** CONFIRMED BY READING (every step traced on the real lines). Model: `arraylock/`.

**Where:** `src/Illuminate/Cache/ArrayLock.php:52-55` (`exists()` = `isset($this->store->locks[$this->name])`, no look at
`expiresAt`), `:107-114` (`getCurrentOwner()` returns the stored owner whenever the slot exists), `:87-100` (`release()`),
used by `Lock.php:165-168` (`isLocked()`), `:175-189` (`isOwnedByCurrentProcess()` / `isOwnedBy()`).

**Scenario (one process, array driver):**
1. `$store = new ArrayStore; $lock = $store->lock('foo', 10); $lock->acquire();` stores `expiresAt = now+10` (`ArrayLock.php:39-42`).
2. `Carbon::setTestNow(now+10)` (or 10 s pass). `acquire()` by someone else now succeeds (`:33-37`: `isFuture()` is false), so the lock is expired.
3. `$lock->isLocked()` -> `getCurrentOwner() !== null` -> the slot still exists -> **true**.
   `$lock->isOwnedByCurrentProcess()` -> **true**. `$lock->release()` -> `exists()` true, owned -> `forceRelease()` -> **true**.
   But `$lock->refresh()` -> owned, then `:71` `$expiresAt && ! $expiresAt->isFuture()` -> **false**. The class contradicts itself.

**Consequence:** every other driver says the opposite: `RedisLock`, `CacheLock`/`FileLock`, `MemcachedLock`, `DynamoDbLock` lose the key at expiry
(`get` returns null, release's Lua/`isOwnedBy` check fails -> false), and `DatabaseLock::getCurrentOwner()` has `where expiration > now` (`DatabaseLock.php:186-193`).
The array driver is the usual test driver, so code that polls `isLocked()` or checks `release()`'s result behaves differently in tests and in production.

**Property and source:** "an expired lock is not locked": `tests/Integration/Database/DatabaseLockTest.php::testExpiredLockIsNotLocked` (lines ~111-122), CHANGELOG 13.x
"Exclude expired locks in DatabaseLock::isLock" (#59948); "an expired lock is not owned": `tests/Cache/CacheArrayStoreTest.php::testExpiredLockCannotBeRefreshedByPreviousOwner` (line 388).
There is **no** `isLocked` test in `CacheArrayStoreTest.php` (grep), which is how it stayed. Not documented as intended.

**Likelihood:** certain for anyone who calls these methods after expiry on the array driver.

**Fix:** in `ArrayLock::getCurrentOwner()` return null when `$expiresAt` is set and not in the future (the model `ArrayLockModelFixed` does exactly this and passes all three properties).

**Files / commands** (from `arraylock/`):
- `XDEBUG_MODE=off timeout 120 php $H/tla-php/bin/tla php ArrayLockModel.php` -> `Invariant violated: expiredLockIsNotLocked`, trace: `acquire(owner 1, seconds 1)`, `tick()`.
- `V_expiredLockIsNotLocked.php`, `V_expiredLockIsOwnedByNobody.php`, `V_releaseOfExpiredLockFails.php`: one invariant each, each violated (release returns true on an expired lock after `acquire, tick, release`).
- `ArrayLockModelFixed.php`: all three hold (40 distinct states). `ArrayLockSanity*.php`: refresh and re-acquire of an expired lock really happen (violated sanity invariants).
- Each change from the original is listed next to the original line in the comments of `ArrayLockModel.php`.

---

## F2. FileStore deletes lock files without holding the file lock: two owners at once

**Verdict:** CONFIRMED BY READING. Model: `filelock/FileLockRace.tla` (16 configurations + a 4-process one), checked by TLA-PHP and TLC with identical counts.

**Where:**
- `FileStore.php:397-437` `getPayload()`: `:405` `files->get($path, true)` (shared lock, released on return), `:417` `if ($this->currentTime() >= $expire)`, `:418` `$this->forget($key)`.
- `FileStore.php:330-341` `forget()`: `exists()` then `delete()` (an `unlink`), no flock, no re-check of the content.
- `FileStore.php:119-148` `add()` (what `FileLock::acquire()` calls, `FileLock.php:12-15`): `:123` `new LockableFile($path, 'c+')` (creates an **empty** file), `:126` `flock(LOCK_EX|LOCK_NB)`, `:133-137` read, test `empty($expire) || currentTime() >= $expire`, truncate, write.
- `CacheLock.php:53-60` `release()`: `isOwnedByCurrentProcess()` (= `store->get()` = `getPayload()`) and then `store->forget()` as two calls. `FileLock` inherits it. `Lock::isLocked()/isOwnedBy()` also end in `getPayload()`.

**Scenario R2 (release after the lease expired; no empty file needed).** Shortest trace from TLC (13 steps), replayed on the lines above:
1. A: `Cache::lock('x', 2)->get(fn)` -> `add()` writes `owner=A, exp=T+2` (`:136-137`).
2. A's callback runs for more than 2 s; the lease expires.
3. A's `finally { $this->release(); }` (`Lock.php:97-99`) -> `CacheLock::release()` -> `getPayload()` reads A's own expired content (`:405`), decides `now >= exp` (`:417`).
4. B, a waiter in `block()`, runs `add()` completely: opens, flocks, reads the expired content, writes `owner=B, exp=T'+2`: B legitimately holds the lock.
5. A continues at `:418` -> `forget()` -> `unlink(path)`: B's live lock file is gone.
6. C runs `add()`: path missing, `fopen('c+')` creates a new file, empty, written -> returns true. **B and C are both in the critical section.**

**Scenario R1 (no expiry at all, first acquisition).**
1. P1 `add()`: `:123` `fopen(path, 'c+')` creates an empty file. (`flock` comes at `:126`.)
2. P2 calls `isLocked()` / `release()` / `Cache::get`: `sharedGet()` takes LOCK_SH (free yet), reads `''` (`Filesystem.php:93-114`), `getPayload()` computes `substr('', 0, 10)` = `""` and `1766000000 >= ""` is **true** in PHP 8, so the file counts as expired and `:418` unlinks it.
3. P1 `flock`s the now-orphaned inode, sees `empty($expire)`, writes its lease there and returns true.
4. P3 `add()` creates a fresh file and also returns true. P1 and P3 both hold the lock.
   TLC trace with a pure `isLocked()` poller (4 processes, atomic release and atomic open+flock, only the unlink in `get()` left) also violates: the poller reads an expired lease, a waiter legitimately takes over, the poller unlinks the waiter's file, a third process acquires.

**Scenario R3 (stall).** Without `FastSyscalls` the plain two-call `release()` also fails across an expiry (A: `get` says mine; the lease expires; B acquires; A `forget`s B's file), and even with an atomic release a process stalled between `fopen` and `flock` for more than the TTL acquires on an orphaned inode. That is the usual lease/pause limitation; R1 and R2 need no pause.

**Property and source:** "while a lock is held (unexpired), `get()` on another lock object returns false":
`tests/Integration/Cache/FileCacheLockTest.php` (`assertFalse(Cache::lock('foo')->get())`, line 60) and the `Lock` contract (`Contracts/Cache/Lock.php`).
Model property `MutualExclusion`: two processes whose `add()` returned true, both still before their `release()`, with unexpired leases, never exist together.

**Model results** (`filelock/matrix_result.txt`; identical states generated / distinct / depth in TLA-PHP and TLC for all 16):
`GetUnlinks` = `getPayload()` unlinks as the real code (`:417-421`); `ReleaseAtomic` = hypothetical compare-and-delete; `FastSyscalls` = the clock cannot tick inside one call; `OpenLockAtomic` = open and flock as one step (only used to isolate R2).

| FastSyscalls | GetUnlinks | ReleaseAtomic | OpenLockAtomic | result (3 procs) |
|---|---|---|---|---|
| TRUE | TRUE (real) | FALSE (real) | FALSE (real) | violated, 17,979 distinct, depth 10 (R1) |
| TRUE | TRUE | TRUE | FALSE | violated (R1) |
| TRUE | TRUE | FALSE | TRUE | violated, 31,425 distinct (R2) |
| TRUE | TRUE | TRUE | TRUE | holds with 3 procs (no pure reader fits), **violated with 4 procs** (`P4_...cfg`, 358,542 distinct, TLA-PHP 18 s, TLC 4 s) |
| TRUE | FALSE | FALSE or TRUE | FALSE or TRUE | **holds** (56,937 / 40,263 / 40,897 / 27,931 distinct) |
| FALSE | any | any | any | violated (R3 / stall) |

So with calls instantaneous relative to the clock, the single cause of two holders is the unlink in `get()`.
Sanity invariants (`sanity_*.cfg`) show that add succeeds, release unlinks, get unlinks and two files are created. The mutation test: switching `GetUnlinks` to FALSE removes every violation that does not need a stall.

**Consequence:** mutual exclusion of `Cache::lock()` on the file driver is lost. Probability per attempt is small (the windows are tens of microseconds),
but `release()` of an expired lease is exactly the case where the previous holder is slow and a waiter is spinning on `add()`.

**Suggested fix:** do not unlink in `getPayload()` (return null and let `flush()` clean), or unlink only after taking `LOCK_EX|LOCK_NB` on the file and re-reading the content;
add `FileStore::releaseIfOwned()` next to `refreshIfOwned()` (`:265-304`) and use it in `FileLock::release()`. MemcachedLock and DynamoDbLock have the same two-call `release()` (`MemcachedLock.php:60-67`, `DynamoDbLock.php:64-71`): the R3 window (expiry between the check and the delete) exists there too; Memcached has `cas` for refresh but none for delete.

**Smaller point found while tracing:** `FileStore::add()` and `refreshIfOwned()` take the flock with `LOCK_NB` (`getExclusiveLock($block = false)`, `LockableFile.php`) and answer `false` when
any other process holds a lock on the file, including the momentary `LOCK_SH` of a concurrent `get()`. So `FileLock::refresh()` (`FileStore.php:265-277`) can return false while the caller still owns the lock, and `Cache::add()` can return false for a key that does not exist. Reading only, not modelled.

---

## F3. RateLimiter::increment(): lost hit, and a counter that never decays

**Verdict:** CONFIRMED BY READING. Model: `ratelimiter/RateLimiterHit.tla` (TLA-PHP and TLC agree).

**Where:** `src/Illuminate/Cache/RateLimiter.php:162-183`
```
166  $this->cache->add($key.':timer', $this->availableAt($decaySeconds), $decaySeconds);
170  $added = ... $this->cache->add($key, 0, $decaySeconds)
174  $hits = (int) $this->cache->increment($key, $amount);
176  if (! $added && $hits == $amount) { ... $this->cache->put($key, $amount, $decaySeconds) }
```
On `RedisStore`: `add` = Lua `EXISTS`+`SETEX` (`RedisStore.php:299-306`, `LuaScripts.php:add`), `increment` = `INCRBY` (`:315-318`), `put` = `SETEX` (`:178-185`).

**Scenario (lost hit), two requests, fresh window, Redis:** TLC trace, 9 steps:
1. P1 `add(timer)` ok; P1 `add(key, 0)` -> **true** (`$added = true`).
2. P2 `add(timer)` false; P2 `add(key, 0)` -> false (`$added = false`).
3. P2 `increment` -> 1. (`$hits == $amount`, so P2 will run line 177-179.)
4. P1 `increment` -> **2**.
5. P2 `put($key, 1, $decay)` -> `SETEX key 60 1`. The counter is 1. Two hits were made, `increment()` returned 1 and 2.
Every later `attempts()` / `remaining()` / `tooManyAttempts()` sees one hit too few; with k parallel hits in the gap, k are lost. TTL is also reset to a full window.
(The `put` exists to repair a counter that `INCRBY` created without TTL after the key expired between `add` and `increment`, CHANGELOG #59693 "Fix infinite rate limiter TTL on custom increments"; its trigger `! $added && $hits == $amount` also fires for a legitimate first hit of a concurrent loser.)

**Scenario (immortal counter):** with a short decay (1 s) or a stalled process: P1 `add(key, 0, 1)` succeeds (`$added = true`), the key expires, P1 `INCRBY` creates the key with **no TTL**
(`RedisStore.php:317`; `ArrayStore.php:128` and `FileStore.php:196-198` create it "forever" too), and because `$added` is true line 176 does nothing. Model: `ttl.cfg`, violated in 5 steps; `ttl_fixed.cfg` shows that the "touch instead of put" fix below does **not** cover this case (it needs `touch` whenever `$hits == $amount`, not only when `! $added`). With the file driver (whole-second expiry, `FileStore.php:483-488`) and `decay = 1` the gap between `add` and `increment` is a few milliseconds.
The timer protects the user eventually (`tooManyAttempts` resets a counter whose timer is gone), but a user who hits once per window accumulates hits for ever until the first block.

**Property and source:** "every `increment()` adds its amount to the counter" (`RateLimiter::increment` docblock, `tests/Cache/CacheRateLimiterTest.php`), and "a counter must not live for ever" (the maintainers' own fix #59693).
Model invariants `NoLostHit` and `NoImmortalCounter`.

**Likelihood:** lost hit needs two concurrent first hits of a window (credential-stuffing bursts, parallel page loads); effect is undercount by a few, limit exceeded by a few. Immortal counter: rare, needs decay about as short as a process stall.
Not found in tests, changelog or comments.

**Fix:** replace `put($key, $amount, $decaySeconds)` by `touch($key, $decaySeconds)` (restores the TTL, keeps the value; model `lost_fixed.cfg`: no violation, 163 distinct states) and run it whenever `$hits == $amount`, not only when `! $added`.

**Related, KNOWN limitation (reading):** `FileStore::increment()` and `StorageStore::increment()` are `getPayload()` + `put()` (`FileStore.php:192-199`): concurrent increments lose updates, so the rate limiter undercounts on the file driver. `tooManyAttempts()` followed by `hit()` (also `attempt()`, `RateLimiter.php:105-118`) is check-then-act.

---

## F4. flexible(): the refresh lock defaults to "never expires"

**Verdict:** LIKELY (design hazard, traced and modelled; nothing says it is intended, nothing says it is not). Model: `flexible/FlexibleRefresh.tla`.

**Where:** `Repository.php:706-723`: `$this->store->lock("illuminate:cache:flexible:lock:...", $lock['seconds'] ?? 0, ...)->get(callback)` (`:707-711`). `Lock::get()` releases in `finally` (`Lock.php:90-103`), which does not run when the process dies.
Lock lifetime for `seconds = 0`: Redis `SETNX` without expiry (`RedisLock.php:35`), Memcached add with 0, File `9999999999` (`FileStore.php:487`), Array `null`; Database and DynamoDB use 86400 s (`DatabaseLock.php:117-123`, `DynamoDbLock.php:39`).

**Scenario:** a request is served stale, the deferred refresh takes the lock and the process dies inside the callback (php-fpm `request_terminate_timeout`, `max_execution_time`, OOM kill, Octane worker restart, deploy).
Every later stale read calls `lock->get()` -> acquire fails -> nothing happens (`Repository.php:707-711` returns false silently), for ever. The value is then only replaced when `$ttl[1]` expires, by the unlocked foreground branch (`:695-700`), i.e. `flexible()` has degraded to `remember()` including the stampede it exists to avoid. Only `forceRelease()` or flushing helps.

**Model (2 processes, Fresh=1, Hard=3, MaxTime=3):**
- `LockSecs = 0` (default): `NoOrphanForever` **violated** in 5 steps (`orphan_default`), `AtMostOneRefresher` holds (300 distinct).
- `LockSecs = 1`: `NoOrphanForever` holds (880 distinct) but `AtMostOneRefresher` **violated** (`exclusive_ttl`, callback slower than the lock): the documented trade-off between exclusion and recovery. The default picks exclusion.

**Source:** `@param array{ seconds?: int, owner?: string }|null $lock` (`Repository.php:681`) with no default described; test `tests/Integration/Cache/RepositoryTest.php` ~110-125 (deferred callback does nothing while the lock is held). No test with a dead holder.
**Fix:** default the lock to a finite duration (e.g. the stale window `$ttl[1]` or a documented constant), or document `lock: ['seconds' => ...]` as required for long callbacks.

**Minor, same area (reading):**
- `touch($key, $ttl)` (`Repository.php:735-745`) extends only the value key, not `illuminate:cache:flexible:created:<key>`; when the created key expires first, `flexible()` takes the foreground branch (`:695`) and recomputes although the value was touched.
- The defer label `illuminate:cache:flexible:{itemKey}` (`:723`) has no store name; `DeferredCallbackCollection::forgetDuplicates()` keeps only the last callback per name, so `Cache::store('a')->flexible('k')` and `Cache::store('b')->flexible('k')` in one request drop the first refresh (the tagged-cache variant was fixed, #60626).
- `Repository::forget()` removes the created key only on `FileStore`, `StorageStore`, `DatabaseStore` (`FileStore.php:334`, `StorageStore.php:160`, `DatabaseStore.php:399-402`); on Redis it stays, harmless because a missing value forces the foreground branch.

---

## F5. `Cache::memo()->add()`: not atomic, and decided from the memo

**Verdict:** CONFIRMED BY READING. Model: `memoadd/MemoAdd.php` (`tla php`).

**Where:** `CacheManager.php:90-96` builds `new Repository(new MemoizedStore(...))`. `MemoizedStore.php` has no `add()` (and no `__call`). `Repository::add()` (`Repository.php:511-542`) only calls the store's `add` if `method_exists($this->store, 'add')` (`:527`);
otherwise `:537` `if (is_null($this->get($key))) { return $this->put(...) }`, and `get()` is `MemoizedStore::get()` (`:49-58`), which answers from the per-request memo, **including a memoized null** (test `test_null_values_are_memoized_when_retrieving_single_value`).
`MemoizedTaggedCache::add()` (`MemoizedTaggedCache.php:154-162`) does the right thing (forgets the memo, delegates), so the plain store was simply missed. No test calls `memo()->add()`.

**Scenario:** `$m = Cache::memo(); $m->get('k')` -> null (memoized). Another request/process stores `k` in Redis (its own `add` succeeded). `$m->add('k', 'mine', 60)`:
`method_exists` false -> `get()` returns the memoized null -> `put()` -> `MemoizedStore::put()` unsets the memo and calls `put` on the real repository. Returns **true** and overwrites the other value; the Redis `add` Lua script never runs.
Without any staleness, two processes both reading null both get true, so `memo()->add()` cannot be used as a mutex.
TLA-PHP trace: `get()` null; `otherProcessAdds(1)`; `add(1)` returned true, ghost `addedOverExisting`.

**Property and source:** `add()` docblock "Store an item in the cache if the key does not exist" (`Repository.php:503-510`); the Redis `add` contract. (I recall the public docs calling `add` atomic; not checked offline.)
**Fix:** `MemoizedStore::add()` = unset memo, delegate to `$this->repository->add(...)`, as the tagged variant does. `MemoAddFixed.php` passes.

---

## F6. DatabaseStore::increment() uses an expired row

**Verdict:** CONFIRMED BY READING. Model: `dbincrement/DbIncrement.php`.

**Where:** `DatabaseStore.php:226-262`: `:231-232` `where('key', $prefixed)->lockForUpdate()->first()` has no `expiration` condition; `:237` only `is_null($cache)` returns false; `:248` increments the stale value; `:257-259` updates `value` only. Compare `many()` (`:107-109`, `expiration > $currentTime`) and `touch()` (`:350`, `where expiration > now`).

**Scenario:** `Cache::put('visits', 5, 10)`; 11 s pass, no read in between (the row is not purged yet); `Cache::increment('visits')` returns **6**, the row keeps its old `expiration`, so `Cache::get('visits')` is null afterwards. On Redis/Array the same sequence returns 1 (and `ArrayStore::increment()` calls `get()` first, `:120`); in this store a missing key gives false.
TLA-PHP trace: `put(0, 1)`, `tick()`, `increment(1)` returned 1 with the ghost set. `DbIncrementFixed.php` (expiry in the query) holds.
`RateLimiter` is safe because its `add()` (`DatabaseStore::add` -> `get()` -> `forgetManyIfExpired`) purges first, unless the row expires between `add` and `increment`.
**Property and source:** expired = missing (`many()`, `touch()`, `ArrayStore::increment`); no test for expired rows in `CacheDatabaseStoreTest.php::testIncrementReturnsCorrectValues`.

---

## F7. block($timeout) on the limiters compares whole seconds

**Verdict:** CONFIRMED BY READING. Model: `blocktimeout/BlockTimeout.tla` (TLA-PHP and TLC agree).

**Where:** `Cache/Limiters/ConcurrencyLimiter.php:43,48`, `Redis/Limiters/ConcurrencyLimiter.php:53,58`, `Redis/Limiters/DurationLimiter.php:55,58`:
`$starting = Carbon::now()->getTimestamp(); while (! acquire) { if (Carbon::now()->getTimestamp() - $timeout >= $starting) throw ...; usleep($sleep) }`.
Both timestamps are truncated to whole seconds. A call that starts at xx.750 with `block(1)` gives up at the second attempt, xx+1.000: after 250 ms. `block(3)` (the funnel default, `ConcurrencyLimiterBuilder.php`) may give up after 2.25 s; on average the wait is about 0.5 s short.
(`Lock::block()` uses microseconds, `Lock.php:114-136`, and only skips the last attempt that would land after the deadline.)
**Property and source:** "The number of seconds to block until a lock is available" (`Cache/Limiters/ConcurrencyLimiterBuilder.php:40,92`). Model `NotBeforeTimeout`: violated for Timeout=1 and 3 with Sleep=250 (5 and 21 steps).
**Fix:** use `microtime(true)` as `Lock::block()` does.

---

## F8. A limit of 0

**Verdict:** CONFIRMED BY READING (Redis funnel also in `funnel/RedisFunnelModel.php`, `tla php`).
- `Redis/Limiters/ConcurrencyLimiter.php:88-92` builds the slots with `range(1, $this->maxLocks)`. `range(1, 0)` is `[1, 0]` and `range(1, -1)` is `[1, 0, -1]` in PHP, so `Redis::funnel('x')->limit(0)` has two slots (`x1`, `x0`), `limit(-1)` three. The Cache funnel (`Cache/Limiters/ConcurrencyLimiter.php:78`, `for ($i = 1; $i <= $this->maxLocks; ...)`) has none: it always times out. TLA-PHP: `new RedisFunnelModel(maxLocks: 0)`, `acquire()` returned true; with limits 1..2 the invariant holds. (TLA-PHP models PHP's `range` correctly.)
- `Redis/Limiters/DurationLimiter.php:133-135,145`: the first call of every window returns `{reset(), ...}` where `reset()` returns the `EXPIRE` result 1, so `allow(0)->every(60)` lets one call per window through (`(bool) $results[0]`, `:83`).
Only matters when the limit is computed (plan-based), but "0 means none" is the natural reading. **Fix:** validate `maxLocks >= 1` or special-case 0.

---

## F9. availableIn() says 0 while the key is still blocked

**Verdict:** CONFIRMED BY READING. Model: `availablein/AvailableIn.tla` (TLA-PHP and TLC agree).
`RateLimiter.php:166` stores the timer value `availableAt($decay)` = whole seconds, with a TTL of `decay` seconds measured from the exact instant on `RedisStore` (SETEX) and `ArrayStore` (float `expiresAt`, `ArrayStore.php:261`).
`tooManyAttempts()` (`:127-138`) is true while the timer key exists; `availableIn()` (`:275-280`) is `max(0, timer - currentTime())`. If the first hit happened at xx.900 with decay 2, then at xx+2.0 to xx+2.9 the limiter blocks and `availableIn()` is 0
(`ThrottleRequests` builds `Retry-After` / `X-RateLimit-Reset` from it, so clients retry at once and are blocked again, for up to a second). File, Database and Memcached expire on the same whole second, where it holds (`file.cfg`: no violation, 109 states).
**Property and source:** `availableIn` docblock "Get the number of seconds until the key is accessible again". Model `BlockedImpliesPositive`. **Fix:** `ceil` the remaining time, or store the exact expiry.

---

## Smaller divergences and known behaviours (reading, not modelled unless stated)

- **DatabaseLock is re-entrant:** `acquire()` updates `where owner = $this->owner or expiration <= now` (`DatabaseLock.php:76-85`), so the same lock object (or any lock with the same owner) acquires again and extends the lease; Array/Redis/Cache/Memcached return false (`CacheArrayStoreTest::testCannotAcquireLockTwice`). No DB test either way. LIKELY unintended, low impact.
- **`release()` of an expired lock:** returns true on `DatabaseLock` (`:136-139`, row not yet pruned; model `dblock/rel.cfg`) and `ArrayLock`, false on Redis/Cache/File/Memcached/DynamoDb (F1).
- **KNOWN (by test):** `DatabaseLock::release()` returns true when the DELETE hits a deadlock outside a transaction (`:140-143`, `testReleaseIgnoresConcurrencyException`), so the lock stays until expiry while the caller believes it released it; with `seconds = 0` that is `defaultTimeoutInSeconds` (86400).
- **KNOWN (by test):** `Cache::add($k, $v)` with no TTL is `get()` then `forever()`, not atomic (`Repository.php:537-541`, `testAddWithNullTTLRemembersItemForever`); `ArrayStore` has no `add` by design (test line 262).
- **Funnel name collisions:** slots are named `$name.$i` without separator (`Cache/Limiters/ConcurrencyLimiter.php:79`, `Redis/Limiters/ConcurrencyLimiter.php:91`): funnel `job` with limit >= 11 and funnel `job1` share the lock `job11`. Not in cluster mode with hash tags (`{job}1`).
- **`DatabaseStore::putMany()` returns `upsert(...) > 0`** (`:157`); on MySQL an upsert that changes nothing (same value, same second) reports 0 affected rows (Laravel sets no `FOUND_ROWS`, `Connectors/Connector.php:19-25`), so `Cache::put()` could return false for a successful write. Depends on MySQL driver behaviour; not verified.
- **`MemcachedLock::calculateExpiration()`** comment says "over 30 days", the code uses 10 days (`MemcachedLock.php:99-102`); harmless (absolute timestamps are valid too).
- **`FailoverStore::lock()`** (`:140-143`) returns the first store's lock object without touching the store, so a store that is down is only noticed (and only then fails over?) when the lock is used: acquire/release exceptions are not caught. Speculative, depends on whether `lock()` connects (phpredis does, predis does not).
- **`NoLock`** says `isLocked()` false but `isOwnedByCurrentProcess()` true (`NoLock.php`): cosmetic.

---

## TLA-PHP problems

**Bugs in results:** none found. 40+ runs of TLA+ specs were also run on the real TLC with the same config: result, states generated, distinct states and depth were identical in every case (including runs that stop at the first violation, e.g. 73,245 / 35,325 / depth 14), and the exit semantics (`Deadlock reached` without `-deadlock`) matched. `tla php` reproduced PHP's `range(1, 0) = [1, 0]`.

**Refused constructs, real files** (`real/all_messages.txt`; all 44 PHP files of my area were refused, exit 255). Messages by frequency (141 lines):
| count | message |
|---|---|
| 58 | `Declare the native type of property $x: the translation needs to know what it holds` (Laravel types properties in `@var`, not natively) |
| 21 | `C extends P: inheritance is not supported, because the parent's state and methods would be missing` |
| 19 | `Traits are not supported` (`InteractsWithTime`, `Macroable`, `DetectsConcurrencyErrors`) |
| 16 | `Declare the native type of parameter $x ...` |
| 10 + 4 | `The type Illuminate\... of parameter $x is not supported: no enum with this name was found` / `only enums are, not other objects` |
| 4 | `Repository::__call() is not supported: PHP calls it in places the translation does not see` |
| 2 + 1 | `C is abstract, so it has no objects to check`; `This file declares no class` (x2); `C has no properties, so it has no state to check` (x3) |
| 1 | `The static property $x is not supported: it is shared by every object` |
These are all *declaration-level* messages: the tool never gets to method bodies on real files, so the real list of body constructs is hidden behind them. I probed bodies separately (`probe/Probe.php`, typed properties):
`Carbon::now()` -> `Not supported: \Carbon::now(). The class was not found`; `try { } finally { }` -> `An exception ends the call in the model; it cannot be caught inside the class` (`Lock::get()` and `ConcurrencyLimiter::block()` are built on it); `time()` -> `The function time() is not one the translation knows`;
closure `function () { ... }`, `$this instanceof \Probe` and the short ternary `$a ?: $b` -> `Not supported: <code>` **with no reason** (the README lists `?:` as supported; only the two-armed form is). `??=` is accepted. `array{owner: ?int, ...}` shapes are refused with a hint to use `array<K, V>`.
Most useful next supports for Laravel: read PHPDoc `@var`/`@param` as types, traits and inheritance, `try/finally`, a clock abstraction (`Carbon::now()`, `time()`), closures.

**Confusing or missing:**
- A public method that changes nothing (`isOwnedBy(int $owner)`) is still refused with `$owner is int, which has no finite set of values to try`, although the README says only methods that change a property are called with arguments.
- The trace's `(line N)` after `returned true` is the line of the method declaration, not of the `return` that ran; with several returns I had to work out which branch fired.
- `tla php` prints only the first violated invariant (passing runs list every invariant as `holds:`); I split one class into one file per invariant (`V_*.php`) to see each.
- An unbounded property (a counter that grows) runs silently until the once-a-minute progress line (21 million states in about 60 s, then my timeout); a `Range` or `#[Constraint]` hint when an integer property is only ever incremented would help. With `#[Constraint]` the report says `states outside the #[Constraint] were not explored further` (good).
- `tla check` on a violation in the initial state prints `1 states generated ...` where TLC prints nothing (cosmetic). Action names in traces are `line L, col C` without TLC's `to line ... col ...` (documented).
- My own errors were reported well: `Successor state is not completely specified by action <GOpen(3) line 119, col 3 ...> ... variable: h` (same as TLC) and `RateLimiterHit.tla:7:88: Expected '==', found 'T'` (TLC: `Was expecting "==== or more Module body"`).

**Slow cases:** 4-process FileLock model, 358,542 distinct states / 618,696 generated before the violation: TLA-PHP 18 s, TLC 4 s (including JVM start). 3-process full runs (56,937 distinct, 102,456 generated): TLA-PHP 3.5 s, TLC 2 s. Everything else under 3 s. `DbIncrement` without `#[Constraint]`: see above.

---

## Checked and found correct (with bounds)

- **DatabaseLock mutual exclusion** (`dblock/DatabaseLockModel.tla`; each SQL statement one action: `insertOrIgnore`, update-if-mine-or-expired, delete-by-owner, prune): 3 procs, TTL 2, time 0..4: 4,610 distinct states; 4 procs, time 0..5: 84,973 distinct; holds. Mutant (`or expiration <= now` replaced by TRUE) is caught in 4 steps. Clock skew between servers is not modelled (all of `expiration` is computed by PHP clients, `DatabaseLock.php:60,79`).
- **FileStore without the unlink in `get()`**: add/get/release hold for 3 processes, TTL 2, time 0..3, with the clock not ticking inside one call (56,937 distinct states).
- **flexible() exclusion** with `seconds = 0`: one refresher at a time, 2 procs (300 states); crash recovery with a finite lock (880 states).
- **RedisLock / PhpRedisLock** acquire (`SET NX EX`), refresh and release are single Lua/Redis commands (`LuaScripts.php`): atomic, owner-checked, `seconds = 0` handled (`PERSIST`). By reading.
- **DurationLimiter Lua:** window test `ARGV[1] >= start and ARGV[1] <= end` compares *strings* in Lua; it is correct while both have 10 integer digits (until the year 2286); the window is inclusive of `end`; fixed window, so a 2x burst across a boundary is the design.
- **Redis ConcurrencyLimiter** slot script and release (`id` compare-and-delete): at most `maxLocks` live keys; expiry of a slot while its holder is still running is the documented `releaseAfter`.
- **ArrayLock boundaries:** `acquire()` at exactly `expiresAt` succeeds and 1 microsecond earlier fails, matching `testCanAcquireLockAgainAfterExpiry` / `testLockExpirationLowerBoundary`; expiry is `>` on `isFuture()` everywhere (Array, Database `expiration <= now`, File `currentTime() >= $expire`).
- **Lock::block()** (millisecond clock) stops when the next attempt would land after the deadline: by design.
- **TagSet / RedisTagSet / RedisTaggedCache::flush():** read; only noticed that the Lua pattern escapes `-` but no other pattern character of the cache prefix (`RedisTaggedCache.php:246`), so a prefix with `(`, `%`, `[` etc. breaks the flush. Not checked further.

## Files

```
laravel-locks/
  reproduce.sh                      runs everything below
  real/all_messages.txt             every message of `tla php` on the 44 real files
  probe/Probe.php                   body constructs probe
  arraylock/   ArrayLockModel.php (+ V_*.php, ArrayLockModelFixed.php, ArrayLockSanity*.php)   F1
  filelock/    FileLockRace.tla, 16 O*_F*_U*_A*.cfg + P4_*.cfg + sanity_*.cfg, run_matrix.sh, matrix_result.txt, trace_R2.txt   F2
  ratelimiter/ RateLimiterHit.tla, lost*.cfg, ttl*.cfg, sanity_*.cfg      F3
  flexible/    FlexibleRefresh.tla, orphan_*.cfg, exclusive_*.cfg, sanity_*.cfg   F4
  memoadd/     MemoAdd.php, MemoAddFixed.php                              F5
  dbincrement/ DbIncrement.php, DbIncrementFixed.php                      F6
  blocktimeout/ BlockTimeout.tla, bt*.cfg                                 F7
  funnel/      RedisFunnelModel.php, RedisFunnelModelFrom1.php            F8
  availablein/ AvailableIn.tla, redis.cfg, file.cfg, sanity.cfg           F9
  dblock/      DatabaseLockModel.tla, DatabaseLockMutant.tla, me/me4/rel/sanity/mutant.cfg   found correct
```
Example commands (H=bug-hunt):
- `cd filelock && XDEBUG_MODE=off timeout 120 php $H/tla-php/bin/tla check -deadlock -config OFALSE_FTRUE_UTRUE_AFALSE.cfg FileLockRace.tla`
- `cd filelock && timeout 120 java -XX:+UseSerialGC -cp $H/../tlc/tla2tools.jar tlc2.TLC -noTE -deadlock -metadir meta/x -config OFALSE_FTRUE_UTRUE_AFALSE.cfg FileLockRace.tla`
- `cd arraylock && XDEBUG_MODE=off timeout 120 php $H/tla-php/bin/tla php ArrayLockModel.php`
(`run_matrix.sh` leaves what TLC writes in `$TMPDIR/tla-php-bug-hunt`; it can be deleted.)
