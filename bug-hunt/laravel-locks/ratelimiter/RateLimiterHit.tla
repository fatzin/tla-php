---------------------------- MODULE RateLimiterHit ----------------------------
(***************************************************************************)
(* Illuminate\Cache\RateLimiter::increment() (aka hit()) on a Redis-like    *)
(* store, Laravel 13.x commit 09afe3a, src/Illuminate/Cache/RateLimiter.php *)
(*                                                                           *)
(*   162  public function increment($key, $decaySeconds = 60, $amount = 1)  *)
(*   166    $this->cache->add($key.':timer', availableAt($decay), $decay);   [step T] *)
(*   170    $added = $this->cache->add($key, 0, $decaySeconds);              [step C] *)
(*   174    $hits = (int) $this->cache->increment($key, $amount);            [step I] *)
(*   176    if (! $added && $hits == $amount) {                              [step P] *)
(*   178        $this->cache->put($key, $amount, $decaySeconds); }           *)
(*                                                                           *)
(* Each store call is one atomic action (RedisStore: add = Lua EXISTS+SETEX,  *)
(* increment = INCRBY, put = SETEX).  INCRBY on a missing key creates it     *)
(* WITHOUT expiry (RedisStore.php:315-318); ArrayStore.php:128 and           *)
(* FileStore.php:196-198 do the same (forever).                              *)
(***************************************************************************)
EXTENDS Naturals, FiniteSets

CONSTANTS Procs,      \* processes, each calls increment() once
          Decay,      \* $decaySeconds
          Amount,     \* $amount (1 for hit())
          MaxTime,
          FixTouch    \* FALSE = real code (put); TRUE = suggested fix (only restore the TTL)

Forever == 99

VARIABLES now,
          cLive, cVal, cExp,   \* the counter key $key: exists?, value, expiry time
          tLive, tExp,         \* the timer key $key.':timer'
          pc, added, hits

vars == <<now, cLive, cVal, cExp, tLive, tExp, pc, added, hits>>

CAlive == cLive /\ now < cExp
TAlive == tLive /\ now < tExp

Init == /\ now = 0
        /\ cLive = FALSE /\ cVal = 0 /\ cExp = 0
        /\ tLive = FALSE /\ tExp = 0
        /\ pc = [p \in Procs |-> "T"]
        /\ added = [p \in Procs |-> FALSE]
        /\ hits = [p \in Procs |-> 0]

Tick == /\ now < MaxTime /\ now' = now + 1
        /\ UNCHANGED <<cLive, cVal, cExp, tLive, tExp, pc, added, hits>>

\* line 166: add(timer): only if it does not exist
StepT(p) == /\ pc[p] = "T"
            /\ IF TAlive THEN UNCHANGED <<tLive, tExp>>
                         ELSE /\ tLive' = TRUE /\ tExp' = now + Decay
            /\ pc' = [pc EXCEPT ![p] = "C"]
            /\ UNCHANGED <<now, cLive, cVal, cExp, added, hits>>

\* line 170: $added = add(key, 0, decay)
StepC(p) == /\ pc[p] = "C"
            /\ IF CAlive
                 THEN /\ added' = [added EXCEPT ![p] = FALSE]
                      /\ UNCHANGED <<cLive, cVal, cExp>>
                 ELSE /\ added' = [added EXCEPT ![p] = TRUE]
                      /\ cLive' = TRUE /\ cVal' = 0 /\ cExp' = now + Decay
            /\ pc' = [pc EXCEPT ![p] = "I"]
            /\ UNCHANGED <<now, tLive, tExp, hits>>

\* line 174: $hits = (int) increment(key, amount)   (INCRBY)
StepI(p) == /\ pc[p] = "I"
            /\ IF CAlive
                 THEN /\ cVal' = cVal + Amount
                      /\ hits' = [hits EXCEPT ![p] = cVal + Amount]
                      /\ UNCHANGED <<cLive, cExp>>
                 ELSE /\ cLive' = TRUE /\ cVal' = Amount /\ cExp' = Forever
                      /\ hits' = [hits EXCEPT ![p] = Amount]
            /\ pc' = [pc EXCEPT ![p] = "P"]
            /\ UNCHANGED <<now, tLive, tExp, added>>

\* lines 176-180: if (! $added && $hits == $amount) put(key, amount, decay)
StepP(p) == /\ pc[p] = "P"
            /\ IF ~added[p] /\ hits[p] = Amount
                 THEN IF FixTouch
                        THEN /\ cExp' = now + Decay      \* touch(): TTL only
                             /\ UNCHANGED <<cLive, cVal>>
                        ELSE /\ cLive' = TRUE /\ cVal' = Amount /\ cExp' = now + Decay   \* put(): SETEX
                 ELSE UNCHANGED <<cLive, cVal, cExp>>
            /\ pc' = [pc EXCEPT ![p] = "done"]
            /\ UNCHANGED <<now, tLive, tExp, added, hits>>

Next == Tick \/ \E p \in Procs : StepT(p) \/ StepC(p) \/ StepI(p) \/ StepP(p)
Spec == Init /\ [][Next]_vars

AllDone == \A p \in Procs : pc[p] = "done"

\* Property 1 (counting): when every hit() has returned and nothing expired, the counter holds
\* every hit.  Source: RateLimiter::increment docblock "Increment the counter for a given key ...
\* by a given amount"; tests/Cache/CacheRateLimiterTest.php (hit/attempts), RateLimiter::attempts().
NoLostHit == (AllDone /\ CAlive) => cVal = Cardinality(Procs) * Amount

\* Property 2 (decay): a counter never lives forever.  Source: CHANGELOG "Fix infinite rate limiter TTL
\* on custom increments" (#59693) -- an infinite TTL is a bug the maintainers fixed once already.
NoImmortalCounter == cLive => cExp # Forever

\* sanity: the put really happens / hits really get counted
SanityPutHappens == ~(\E p \in Procs : pc[p] = "P" /\ ~added[p] /\ hits[p] = Amount)
SanityTwoHits == ~(AllDone /\ CAlive /\ cVal = Cardinality(Procs) * Amount)
=============================================================================
