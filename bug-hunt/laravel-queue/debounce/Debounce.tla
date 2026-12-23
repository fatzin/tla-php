---- MODULE Debounce ----
\* Debounced jobs: #[DebounceFor(debounceFor, maxWait)].
\* Sources (laravel/framework 13.x, commit 09afe3a):
\*   Bus/DebounceLock.php:42-62    acquire(): $ttl = max(debounceFor * 10, 300); put(owner, ttl); maxWaitExceeded()
\*   Bus/DebounceLock.php:67-92    maxWaitExceeded(): first_dispatched_at is written ONLY when absent, with the same $ttl
\*   Foundation/Bus/PendingDispatch.php:234-255   delay ??= maxWaitExceeded ? 0 : debounceFor
\*   Queue/CallQueuedHandler.php:77-79,259-277    commandShouldBeDebounced(): owner differs -> skipped; no owner (expired) -> runs
\*   Queue/CallQueuedHandler.php:151-153          releaseMaxWait() when the job starts
\*   Queue/Attributes/DebounceFor.php:11-14       docblock: "$maxWait: The maximum number of seconds the job can be deferred
\*                                                 before it is forced to run."
\* Time is in ticks; the 300 s floor of the real code is the constant MinTtl so that the model stays small.
EXTENDS Integers, FiniteSets

CONSTANTS DebounceFor, MaxWait, MinTtl, Horizon,
          FixTsTtl   \* FALSE: the code as written; TRUE: the timestamp key lives at least maxWait + debounceFor (a possible fix)

VARIABLES now,
          owner,        \* token of the cache key laravel_debounced_job:..., or 0
          ownerExp,     \* its expiry (it is gone when now >= ownerExp)
          ts,           \* first_dispatched_at value, or -1
          tsExp,
          jobs,         \* delayed jobs: set of [tok |-> n, at |-> t]
          lastDisp,     \* last dispatch time (-1: none)
          burst,        \* start of the current burst of dispatches (-1: none)
          ran           \* TRUE when a job ran since the burst began

vars == <<now, owner, ownerExp, ts, tsExp, jobs, lastDisp, burst, ran>>

Max(a, b) == IF a > b THEN a ELSE b
Ttl == Max(DebounceFor * 10, MinTtl)

OwnerNow == IF owner # 0 /\ now < ownerExp THEN owner ELSE 0
TsNow == IF ts >= 0 /\ now < tsExp THEN ts ELSE -1

Init == /\ now = 0 /\ owner = 0 /\ ownerExp = 0 /\ ts = -1 /\ tsExp = 0
        /\ jobs = {} /\ lastDisp = -1 /\ burst = -1 /\ ran = FALSE

\* A new dispatch at most DebounceFor ticks after the previous one (a continuous stream of events), at most one per tick
Dispatch ==
  /\ now < Horizon
  /\ lastDisp < now
  /\ (lastDisp < 0 \/ now - lastDisp <= DebounceFor)
  /\ LET exceeded == TsNow >= 0 /\ now - TsNow >= MaxWait
         tok == now + 1                       \* unique token: the dispatch time
     IN /\ owner' = tok /\ ownerExp' = now + Ttl
        /\ IF TsNow < 0
              THEN ts' = now /\ tsExp' = now + IF FixTsTtl THEN Max(Ttl, MaxWait + DebounceFor + 1) ELSE Ttl   \* put(timestampKey, now, ttl)
              ELSE IF exceeded THEN ts' = -1 /\ tsExp' = tsExp   \* forget(timestampKey)
                               ELSE UNCHANGED <<ts, tsExp>>
        /\ jobs' = jobs \cup {[tok |-> tok, at |-> IF exceeded THEN now ELSE now + DebounceFor]}
  /\ lastDisp' = now
  /\ burst' = IF burst < 0 \/ ran THEN now ELSE burst
  /\ ran' = IF burst < 0 \/ ran THEN FALSE ELSE ran
  /\ UNCHANGED now

\* A worker pops an available job.
Work(j) ==
  /\ j \in jobs /\ j.at <= now
  /\ jobs' = jobs \ {j}
  /\ IF OwnerNow # 0 /\ OwnerNow # j.tok
        THEN \* superseded: deleted without running (JobDebounced)
             UNCHANGED <<ts, tsExp, ran>>
        ELSE \* runs (also when the owner key expired: fail-open); releaseMaxWait() first
             /\ ts' = -1 /\ UNCHANGED tsExp
             /\ ran' = TRUE
  /\ UNCHANGED <<now, owner, ownerExp, lastDisp, burst>>

\* Workers are prompt: time does not pass while a due job waits (the property is about debounce, not about queue lag)
Tick ==
  /\ now < Horizon
  /\ \A j \in jobs : j.at > now
  /\ now' = now + 1
  /\ UNCHANGED <<owner, ownerExp, ts, tsExp, jobs, lastDisp, burst, ran>>

Next == Dispatch \/ (\E j \in jobs : Work(j)) \/ Tick

Spec == Init /\ [][Next]_vars

\* Documented contract: a job that keeps being debounced is still forced to run within maxWait.
\* While events keep arriving (never more than DebounceFor apart), something must have run by burst + MaxWait + DebounceFor.
ForcedWithinMaxWait ==
  (burst >= 0 /\ ~ran /\ lastDisp >= now - DebounceFor) => now <= burst + MaxWait + DebounceFor + 1

\* sanity: these must be violated
N_Ran == ~ran
N_Exceeded == ~(\E j \in jobs : j.at = j.tok - 1 /\ j.tok - 1 > 0 /\ ts = -1 /\ burst >= 0 /\ lastDisp = now /\ now >= MaxWait)
====
