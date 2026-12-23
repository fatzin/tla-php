---------------------------- MODULE DatabaseLockModel ----------------------------
(***************************************************************************)
(* Illuminate\Cache\DatabaseLock, Laravel 13.x commit 09afe3a              *)
(* src/Illuminate/Cache/DatabaseLock.php.  One lock name = one row of cache_locks. *)
(* Every action is ONE SQL statement:                                        *)
(*   InsertOrIgnore   L66      insertOrIgnore(key, owner, now+ttl) > 0       *)
(*   UpdateIfMineOrExpired L76-85 update ... where key = ? and (owner = ? or expiration <= now) *)
(*   Release          L136-139 delete where key = ? and owner = ?  (> 0)      *)
(*   Prune            L171-173 delete where expiration <= now (lottery L88-90, any process, any time) *)
(* currentTime() is the one clock of all processes (clock skew is not modelled). *)
(***************************************************************************)
EXTENDS Naturals

CONSTANTS Procs, TTL, MaxTime

VARIABLES now, rowOn, rowOwner, rowExp,   \* the row
          pc, exp, inCS, relTrueExpired

vars == <<now, rowOn, rowOwner, rowExp, pc, exp, inCS, relTrueExpired>>

Init == /\ now = 0
        /\ rowOn = FALSE /\ rowOwner = 0 /\ rowExp = 0
        /\ pc = [p \in Procs |-> "ins"]
        /\ exp = [p \in Procs |-> 0]
        /\ inCS = [p \in Procs |-> FALSE]
        /\ relTrueExpired = FALSE

Tick == /\ now < MaxTime /\ now' = now + 1
        /\ UNCHANGED <<rowOn, rowOwner, rowExp, pc, exp, inCS, relTrueExpired>>

InsertOrIgnore(p) ==
  /\ pc[p] = "ins"
  /\ IF ~rowOn
       THEN /\ rowOn' = TRUE /\ rowOwner' = p /\ rowExp' = now + TTL
            /\ pc' = [pc EXCEPT ![p] = "have"]
            /\ exp' = [exp EXCEPT ![p] = now + TTL]
            /\ inCS' = [inCS EXCEPT ![p] = TRUE]
       ELSE /\ pc' = [pc EXCEPT ![p] = "upd"]
            /\ UNCHANGED <<rowOn, rowOwner, rowExp, exp, inCS>>
  /\ UNCHANGED <<now, relTrueExpired>>

UpdateIfMineOrExpired(p) ==
  /\ pc[p] = "upd"
  /\ IF rowOn /\ (rowOwner = p \/ rowExp <= now)
       THEN /\ rowOwner' = p /\ rowExp' = now + TTL
            /\ pc' = [pc EXCEPT ![p] = "have"]
            /\ exp' = [exp EXCEPT ![p] = now + TTL]
            /\ inCS' = [inCS EXCEPT ![p] = TRUE]
       ELSE /\ pc' = [pc EXCEPT ![p] = "done"]
            /\ UNCHANGED <<rowOwner, rowExp, exp, inCS>>
  /\ UNCHANGED <<now, rowOn, relTrueExpired>>

\* the critical section ends, release() runs one DELETE
Release(p) ==
  /\ pc[p] = "have"
  /\ inCS' = [inCS EXCEPT ![p] = FALSE]
  /\ pc' = [pc EXCEPT ![p] = "done"]
  /\ IF rowOn /\ rowOwner = p
       THEN /\ rowOn' = FALSE /\ rowOwner' = 0 /\ rowExp' = 0
            /\ relTrueExpired' = (relTrueExpired \/ rowExp <= now)   \* release() returned true on an expired row
       ELSE UNCHANGED <<rowOn, rowOwner, rowExp, relTrueExpired>>
  /\ UNCHANGED <<now, exp>>

Prune == /\ rowOn /\ rowExp <= now
         /\ rowOn' = FALSE /\ rowOwner' = 0 /\ rowExp' = 0
         /\ UNCHANGED <<now, pc, exp, inCS, relTrueExpired>>

Next == Tick \/ Prune \/ \E p \in Procs : InsertOrIgnore(p) \/ UpdateIfMineOrExpired(p) \/ Release(p)
Spec == Init /\ [][Next]_vars

MutualExclusion ==
  \A p, q \in Procs : p # q => ~(inCS[p] /\ inCS[q] /\ now < exp[p] /\ now < exp[q])

\* what Redis (Lua), CacheLock, Memcached and DynamoDb do: release() of a lock that has expired returns false
ReleaseFalseAfterExpiry == ~relTrueExpired

SanityTwoAcquire == ~(\E p, q \in Procs : p # q /\ pc[p] = "done" /\ pc[q] = "done" /\ exp[p] > 0 /\ exp[q] > 0)
=============================================================================
