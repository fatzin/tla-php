---------------------------- MODULE AvailableIn ----------------------------
(***************************************************************************)
(* RateLimiter::availableIn() against tooManyAttempts(), Laravel 13.x commit 09afe3a *)
(* src/Illuminate/Cache/RateLimiter.php                                      *)
(*   166  add($key.':timer', $this->availableAt($decaySeconds), $decaySeconds)  -> value = floor(t0) + decay (whole seconds, InteractsWithTime.php:32-39) *)
(*   130  tooManyAttempts: attempts >= max  &&  cache->has($key.':timer')  -> blocked while the timer key exists *)
(*   279  availableIn:  max(0, cache->get($key.':timer') - currentTime())      *)
(* Time is in milliseconds.  The timer key's own lifetime is decay seconds    *)
(*   - from the exact instant of the add() on RedisStore (SETEX, ms precision) and ArrayStore (float expiresAt, ArrayStore.php:261), *)
(*   - or up to the same whole second on FileStore (expiration() = availableAt, FileStore.php:483-488), DatabaseStore (getTime()+seconds, L147) *)
(*     and MemcachedStore (availableAt, L259-262).                              *)
(* Documented intent: availableIn = "Get the number of seconds until the \"key\" is accessible again." (L269-274). *)
(***************************************************************************)
EXTENDS Naturals

CONSTANTS Decay,        \* seconds
          WholeSecondExpiry,   \* TRUE: File/Database/Memcached; FALSE: Redis/Array
          Step, Horizon     \* observation grid in ms, last instant in ms

VARIABLES t0, t       \* instant of the add (ms) and the instant of the observation (ms)

Sec(x) == x \div 1000

TimerValue == Sec(t0) + Decay
\* the timer key still exists at ms instant x
Alive(x) == IF WholeSecondExpiry THEN Sec(x) < Sec(t0) + Decay
                                 ELSE x < t0 + Decay * 1000
Blocked == Alive(t)
AvailableIn == IF TimerValue > Sec(t) THEN TimerValue - Sec(t) ELSE 0

Init == /\ t0 \in {0, 100, 500, 900}
        /\ t = t0
Next == /\ t + Step <= Horizon
        /\ t' = t + Step
        /\ UNCHANGED t0
Spec == Init /\ [][Next]_<<t0, t>>

\* While the limiter says "blocked", it must say that the key becomes accessible in at least 1 second
\* (X-RateLimit-Reset / Retry-After are built from it).
BlockedImpliesPositive == Blocked => AvailableIn >= 1
SanityBlockedHappens == ~Blocked
=============================================================================
