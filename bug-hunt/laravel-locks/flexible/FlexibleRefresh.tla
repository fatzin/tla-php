---------------------------- MODULE FlexibleRefresh ----------------------------
(***************************************************************************)
(* Illuminate\Cache\Repository::flexible(), Laravel 13.x commit 09afe3a,     *)
(* src/Illuminate/Cache/Repository.php:686-725, on a Redis-like store.       *)
(*                                                                           *)
(*  688  [$key => $value, CREATED.$key => $created] = $this->many([...]);    [RD]  *)
(*  696  if null in [$value,$created]: value($callback); putMany(.., $ttl[1]) [FG]  *)
(*  702  if ($created + seconds($ttl[0]) > now) return $value;               *)
(*  706  $refresh = function () { $this->store->lock("...flexible:lock:$key",  *)
(*          $lock['seconds'] ?? 0, $lock['owner'] ?? null)->get(function () { *)
(*  712    if ($created !== $this->get(CREATED.$key)) return;                 [CK]  *)
(*  716    $this->putMany([$key => value($callback), CREATED.$key => now], $ttl[1]); *)
(*       }); };                                                              [CB],[PU] *)
(*  723  defer($refresh, ...)                                                 *)
(*                                                                           *)
(* Lock::get() (Lock.php:76-89) is acquire(); try { callback } finally { release() }. *)
(* RedisLock: acquire = SET NX [EX n] (seconds 0 = setnx, no expiry, RedisLock.php:36-43);  *)
(* release = Lua compare-and-delete (LuaScripts.php:56-66).                  *)
(* A process can die between any two steps of the deferred refresh (SIGKILL, *)
(* request_terminate_timeout, OOM, max_execution_time); `finally` does not run. *)
(***************************************************************************)
EXTENDS Naturals, FiniteSets

CONSTANTS Procs, Fresh, Hard, LockSecs, MaxTime

Forever == 99
None == 0

VARIABLES now,
          vLive, cr, vExp,       \* value+created written together by putMany (atomic in RedisStore::putMany)
          lk, lkExp,             \* lock: holder (0 = none) and its expiry
          pc, sc                 \* per process: program counter, snapshot of $created

vars == <<now, vLive, cr, vExp, lk, lkExp, pc, sc>>

ValAlive == vLive /\ now < vExp
LockAlive == lk # None /\ now < lkExp
Stale == ValAlive /\ cr + Fresh <= now

Init == /\ now = 0
        /\ vLive = TRUE /\ cr = 0 /\ vExp = Hard          \* a value written at time 0
        /\ lk = None /\ lkExp = 0
        /\ pc = [p \in Procs |-> "RD"]
        /\ sc = [p \in Procs |-> 0]

Tick == /\ now < MaxTime /\ now' = now + 1
        /\ UNCHANGED <<vLive, cr, vExp, lk, lkExp, pc, sc>>

\* 688-702: one MGET, then the three-way decision
Read(p) == /\ pc[p] = "RD"
           /\ IF ~ValAlive THEN pc' = [pc EXCEPT ![p] = "FG"]           \* miss: compute in the foreground
              ELSE IF ~Stale THEN pc' = [pc EXCEPT ![p] = "done"]        \* fresh
              ELSE pc' = [pc EXCEPT ![p] = "LK"]                         \* stale: deferred refresh
           /\ sc' = [sc EXCEPT ![p] = cr]
           /\ UNCHANGED <<now, vLive, cr, vExp, lk, lkExp>>

\* 696-699 foreground: value($callback) then putMany(..., $ttl[1])
Foreground(p) == /\ pc[p] = "FG"
                 /\ vLive' = TRUE /\ cr' = now /\ vExp' = now + Hard
                 /\ pc' = [pc EXCEPT ![p] = "done"]
                 /\ UNCHANGED <<now, lk, lkExp, sc>>

\* 706-711 + Lock::get(): acquire(); on failure nothing else happens
Acquire(p) == /\ pc[p] = "LK"
              /\ IF LockAlive
                   THEN /\ pc' = [pc EXCEPT ![p] = "done"] /\ UNCHANGED <<lk, lkExp>>
                   ELSE /\ lk' = p
                        /\ lkExp' = IF LockSecs = 0 THEN Forever ELSE now + LockSecs
                        /\ pc' = [pc EXCEPT ![p] = "CK"]
              /\ UNCHANGED <<now, vLive, cr, vExp, sc>>

\* 712: if ($created !== $this->get(CREATED.$key)) return;   (then finally: release)
Check(p) == /\ pc[p] = "CK"
            /\ IF ValAlive /\ cr = sc[p] THEN pc' = [pc EXCEPT ![p] = "CB"]
                                          ELSE pc' = [pc EXCEPT ![p] = "REL"]
            /\ UNCHANGED <<now, vLive, cr, vExp, lk, lkExp, sc>>

\* 716: value($callback) runs (takes any amount of time), or the process dies
Callback(p) == /\ pc[p] = "CB"
               /\ pc' = [pc EXCEPT ![p] = "PU"]
               /\ UNCHANGED <<now, vLive, cr, vExp, lk, lkExp, sc>>

Crash(p) == /\ pc[p] \in {"CK", "CB", "PU"}
            /\ pc' = [pc EXCEPT ![p] = "dead"]
            /\ UNCHANGED <<now, vLive, cr, vExp, lk, lkExp, sc>>

\* 716: putMany([... => now], $ttl[1])
Put(p) == /\ pc[p] = "PU"
          /\ vLive' = TRUE /\ cr' = now /\ vExp' = now + Hard
          /\ pc' = [pc EXCEPT ![p] = "REL"]
          /\ UNCHANGED <<now, lk, lkExp, sc>>

\* Lock::get() finally { release() } -> Lua: if get(key) == owner then del
Release(p) == /\ pc[p] = "REL"
              /\ IF lk = p /\ now < lkExp THEN /\ lk' = None /\ lkExp' = 0
                                          ELSE UNCHANGED <<lk, lkExp>>
              /\ pc' = [pc EXCEPT ![p] = "done"]
              /\ UNCHANGED <<now, vLive, cr, vExp, sc>>

Next == Tick \/ \E p \in Procs : Read(p) \/ Foreground(p) \/ Acquire(p) \/ Check(p)
                                 \/ Callback(p) \/ Crash(p) \/ Put(p) \/ Release(p)

Spec == Init /\ [][Next]_vars

\* (A) the purpose of the lock: one refresher at a time.
\* Source: Repository.php:706-708 takes a lock around the refresh; tests/Integration/Cache/RepositoryTest.php
\* "testItDoesNotRefreshWhenLockIsHeld" style test (line ~111-125: deferred callback does nothing while the lock is held).
AtMostOneRefresher ==
  Cardinality({p \in Procs : pc[p] \in {"CB", "PU"}}) <= 1

\* (B) a lock must not outlive the refresh that took it.  Lock::get() releases in `finally`; when the process
\* dies the lock is "orphaned".  With seconds = 0 (the default, Repository.php:709) nothing ever frees it.
OrphanForever == lk # None /\ pc[lk] = "dead" /\ lkExp = Forever
NoOrphanForever == ~OrphanForever

\* sanity: the interesting steps happen
SanityRefreshHappens == ~(\E p \in Procs : pc[p] = "REL" /\ cr = now /\ now > 0)
SanityCrashHappens == ~(\E p \in Procs : pc[p] = "dead")
=============================================================================
