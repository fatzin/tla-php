---------------------------- MODULE CombinedStore ----------------------------
(***************************************************************************)
(* CombinedStore::save() with a ConsensusStrategy / UnanimousStrategy over  *)
(* expiring exclusive stores (RedisStore, PdoStore ... in exclusive use).   *)
(* src/Symfony/Component/Lock/Store/CombinedStore.php:49-81, :167-176,      *)
(* Strategy/ConsensusStrategy.php, Strategy/UnanimousStrategy.php,          *)
(* Key.php:62-90 (lifetime).                                                *)
(*                                                                          *)
(* A store call can fail with an exception whose effect on the store is     *)
(* unknown (the command may have been applied): modelled by ErrApplied/     *)
(* ErrLost.  A process can crash at any point.                              *)
(***************************************************************************)
EXTENDS Integers, FiniteSets

CONSTANTS Procs, N, Ttl, MaxNow, Strategy, Faults

VARIABLES now, own, exp, pc, idx, succ, fail, keyLife, mode

vars == <<now, own, exp, pc, idx, succ, fail, keyLife, mode>>

Stores == 1..N
Null == -1

IsMet(s) == IF Strategy = "consensus" THEN 2 * s > N ELSE s = N          \* Strategy classes :21-24 / :51-54
CanBeMet(f) == IF Strategy = "consensus" THEN 2 * f < N ELSE f = 0        \* :26-29 / :56-59

Init ==
  /\ now = 1
  /\ own = [s \in Stores |-> 0]
  /\ exp = [s \in Stores |-> 0]
  /\ pc = [p \in Procs |-> "idle"]
  /\ idx = [p \in Procs |-> 1]
  /\ succ = [p \in Procs |-> 0]
  /\ fail = [p \in Procs |-> 0]
  /\ keyLife = [p \in Procs |-> Null]
  /\ mode = [p \in Procs |-> "none"]

Expired(p) == keyLife[p] # Null /\ keyLife[p] <= now

\* the store holds the resource for somebody else (a live entry)
Free(s, p) == own[s] = 0 \/ own[s] = p \/ exp[s] <= now

Begin(p) ==
  /\ pc[p] = "idle"
  /\ mode[p] = "none"          \* a fresh acquire(): re-acquiring a held lock is the Lock-level issue of RedisLock.tla
  /\ pc' = [pc EXCEPT ![p] = "pre"]
  /\ idx' = [idx EXCEPT ![p] = 1]
  /\ succ' = [succ EXCEPT ![p] = 0]
  /\ fail' = [fail EXCEPT ![p] = 0]
  /\ keyLife' = [keyLife EXCEPT ![p] = Null]            \* Lock::acquire() resetLifetime()
  /\ UNCHANGED <<now, own, exp, mode>>

\* :57  $store->save($key): the store first does $key->reduceLifetime(ttl) (e.g. RedisStore.php:88, PdoStore.php:88)
Pre(p) ==
  /\ pc[p] = "pre"
  /\ keyLife' = [keyLife EXCEPT ![p] = IF @ = Null \/ @ > now + Ttl THEN now + Ttl ELSE @]
  /\ pc' = [pc EXCEPT ![p] = "call"]
  /\ UNCHANGED <<now, own, exp, idx, succ, fail, mode>>

\* the command on store idx[p], then :58-62 count, :64-66 break when the strategy cannot be met any more
Call(p, outcome) ==
  /\ pc[p] = "call"
  /\ LET s == idx[p]
         ok == Free(s, p)
     IN /\ outcome \in {"normal"} \cup (IF Faults THEN {"errApplied", "errLost"} ELSE {})
        /\ IF ok /\ outcome \in {"normal", "errApplied"}
             THEN /\ own' = [own EXCEPT ![s] = p]
                  /\ exp' = [exp EXCEPT ![s] = now + Ttl]
             ELSE UNCHANGED <<own, exp>>
        /\ LET good == ok /\ outcome = "normal"
               f2 == IF good THEN fail[p] ELSE fail[p] + 1
               s2 == IF good THEN succ[p] + 1 ELSE succ[p]
           IN /\ succ' = [succ EXCEPT ![p] = s2]
              /\ fail' = [fail EXCEPT ![p] = f2]
              /\ IF ~CanBeMet(f2) \/ idx[p] = N
                   THEN /\ pc' = [pc EXCEPT ![p] = "finish"]
                        /\ idx' = idx
                   ELSE /\ pc' = [pc EXCEPT ![p] = "pre"]
                        /\ idx' = [idx EXCEPT ![p] = @ + 1]
  /\ UNCHANGED <<now, keyLife, mode>>

\* :69-80  checkNotExpired, quorum test, clean up with delete() on every store
Finish(p, delOutcome) ==
  /\ pc[p] = "finish"
  /\ LET success == ~Expired(p) /\ IsMet(succ[p])
     IN /\ IF success
             THEN /\ mode' = [mode EXCEPT ![p] = "W"]
                  /\ UNCHANGED <<own, exp>>
             ELSE /\ mode' = mode
                  /\ own' = [s \in Stores |-> IF own[s] = p /\ s \in delOutcome THEN 0 ELSE own[s]]   \* delete() :167-176
                  /\ UNCHANGED exp
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ UNCHANGED <<now, idx, succ, fail, keyLife>>

\* Lock::release(): delete() on every store; an exception of one store is swallowed (:171-175)
Release(p, delOutcome) ==
  /\ pc[p] = "idle" /\ mode[p] # "none"
  /\ own' = [s \in Stores |-> IF own[s] = p /\ s \in delOutcome THEN 0 ELSE own[s]]
  /\ mode' = [mode EXCEPT ![p] = "none"]
  /\ UNCHANGED <<now, exp, pc, idx, succ, fail, keyLife>>

Crash(p) ==
  /\ pc[p] # "idle" \/ mode[p] # "none"
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ mode' = [mode EXCEPT ![p] = "none"]
  /\ UNCHANGED <<now, own, exp, idx, succ, fail, keyLife>>

Tick ==
  /\ now < MaxNow
  /\ now' = now + 1
  /\ UNCHANGED <<own, exp, pc, idx, succ, fail, keyLife, mode>>

Next ==
  \/ Tick
  \/ \E p \in Procs :
       \/ Begin(p) \/ Pre(p) \/ Crash(p)
       \/ \E o \in {"normal", "errApplied", "errLost"} : Call(p, o)
       \/ \E d \in SUBSET Stores : (d = Stores \/ Faults) /\ (Finish(p, d) \/ Release(p, d))

Spec == Init /\ [][Next]_vars

\* ---------------------------------------------------------------------------- properties
Believes(p) == mode[p] = "W" /\ ~Expired(p)

\* Lock contract: at most one holder at a time (the lock is not expired for the holder)
MutualExclusion == \A p, q \in Procs : p # q => ~(Believes(p) /\ Believes(q))

\* Stronger: a believer owns a quorum of live entries (what exists() / isAcquired() would count)
BeliefBacked ==
  \A p \in Procs : Believes(p) =>
     IsMet(Cardinality({s \in Stores : own[s] = p /\ exp[s] > now}))
=============================================================================
