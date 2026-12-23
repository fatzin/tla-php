---------------------------- MODULE BlockTimeout ----------------------------
(***************************************************************************)
(* block($timeout) of the limiters, Laravel 13.x commit 09afe3a:            *)
(*   Cache/Limiters/ConcurrencyLimiter.php:41-68   (store-based funnel)     *)
(*   Redis/Limiters/ConcurrencyLimiter.php:51-78                            *)
(*   Redis/Limiters/DurationLimiter.php:53-70                               *)
(* all have the same loop:                                                  *)
(*   $starting = Carbon::now()->getTimestamp();            \* whole seconds *)
(*   while (! $slot = $this->acquire($id)) {                                *)
(*       if (Carbon::now()->getTimestamp() - $timeout >= $starting) throw new LimiterTimeoutException; *)
(*       Sleep::usleep($sleep * 1000); }                                    *)
(*                                                                           *)
(* Time is in milliseconds; the lock is held by somebody else for ever.     *)
(* Documented intent: "The number of seconds to block until a lock is       *)
(* available" (Cache/Limiters/ConcurrencyLimiterBuilder.php:40 and :92).            *)
(***************************************************************************)
EXTENDS Naturals

CONSTANTS Timeout,   \* seconds, as passed to block()
          Sleep,     \* milliseconds between attempts (250 is the default)
          Offsets    \* possible position of the start inside a second, in ms

VARIABLES t, start, pc

vars == <<t, start, pc>>

Sec(x) == x \div 1000

Init == /\ start \in Offsets
        /\ t = start
        /\ pc = "attempt"

\* acquire($id) fails (the slot is taken)
Attempt == /\ pc = "attempt"
           /\ pc' = "check"
           /\ UNCHANGED <<t, start>>

\* if (Carbon::now()->getTimestamp() - $timeout >= $starting) throw ...; else Sleep::usleep($sleep * 1000)
Check == /\ pc = "check"
         /\ IF Sec(t) - Timeout >= Sec(start)
              THEN /\ pc' = "timeout" /\ UNCHANGED t
              ELSE /\ pc' = "attempt" /\ t' = t + Sleep
         /\ UNCHANGED start

Next == Attempt \/ Check
Spec == Init /\ [][Next]_vars

\* The caller asked to block for Timeout seconds: it must not give up earlier than that.
NotBeforeTimeout == pc = "timeout" => t - start >= Timeout * 1000

\* sanity
SanityTimeoutReached == pc # "timeout"
=============================================================================
