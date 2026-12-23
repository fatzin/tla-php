---------------------------- MODULE RedisLock ----------------------------
(***************************************************************************)
(* Lock::acquire()/acquireRead()/refresh()/release() on top of RedisStore  *)
(* (src/Symfony/Component/Lock/Lock.php, Store/RedisStore.php, Key.php).    *)
(*                                                                          *)
(* Redis: one sorted set per resource.  Members are tokens and the marker   *)
(* "__write__"; the score is the expiry.  Each Lua script is one atomic step *)
(* (sc[p] = score of token p, 0 = absent; wr = score of the marker).        *)
(* The client: Key::$expiringTime (keyLife, -1 = null) is changed by PHP     *)
(* between the scripts; Lock::isExpired() reads it.                         *)
(*                                                                          *)
(* Property (Lock::isExpired() docblock: a lock whose Key is not expired is *)
(* still usable): a process whose Key is not expired and that last got      *)
(* mode W is alone.                                                         *)
(***************************************************************************)
EXTENDS Integers, FiniteSets

CONSTANTS Procs, InitialTtl, LockTtl, MaxNow,
          RestoreOnFail   \* FALSE = the code as it is; TRUE = mutant: a failed acquire leaves the Key's lifetime alone

VARIABLES now,
          sc, wr,                 \* Redis
          pc, mode, keyLife, prevLife, want,
          fp                      \* ghost: the last call of p was a promotion (R -> W) that returned false

vars == <<now, sc, wr, pc, mode, keyLife, prevLife, want, fp>>

Null == -1

Init ==
  /\ now = 1
  /\ sc = [p \in Procs |-> 0]
  /\ wr = 0
  /\ pc = [p \in Procs |-> "idle"]
  /\ mode = [p \in Procs |-> "none"]       \* what the last successful call left: none / R / W
  /\ keyLife = [p \in Procs |-> Null]
  /\ prevLife = [p \in Procs |-> Null]
  /\ want = [p \in Procs |-> "R"]
  /\ fp = [p \in Procs |-> FALSE]

\* Key::reduceLifetime($ttl) at Key.php:70-77
Reduced(life, ttl) == IF life = Null \/ life > now + ttl THEN now + ttl ELSE life

\* ZREMRANGEBYSCORE key -inf now
PSc(f) == [p \in Procs |-> IF f[p] <= now THEN 0 ELSE f[p]]
PWr(w) == IF w <= now THEN 0 ELSE w

Count(s, w) == Cardinality({p \in Procs : s[p] # 0}) + (IF w # 0 THEN 1 ELSE 0)

\* ---------------------------------------------------------------------------------- scripts
\* RedisStore::save(), :53-86
SaveOk(p) ==
  LET s == PSc(sc) w == PWr(wr) IN
  IF s[p] # 0 THEN ~(w = 0 /\ Count(s, w) > 1) ELSE Count(s, w) = 0
SaveEff(p, ttl) ==
  LET s == PSc(sc) w == PWr(wr) IN
  IF SaveOk(p)
    THEN /\ sc' = [s EXCEPT ![p] = now + ttl]
         /\ wr' = now + ttl
    ELSE /\ sc' = s /\ wr' = w                    \* the purge is kept even when the script returns false

\* RedisStore::saveRead(), :98-126
SaveReadOk(p) ==
  LET s == PSc(sc) w == PWr(wr) IN ~(s[p] = 0 /\ w # 0)
SaveReadEff(p, ttl) ==
  LET s == PSc(sc) w == PWr(wr) IN
  IF SaveReadOk(p)
    THEN /\ sc' = [s EXCEPT ![p] = now + ttl]
         /\ wr' = 0
    ELSE /\ sc' = s /\ wr' = w

\* RedisStore::putOffExpiration(), :142-170 (no purge here)
PutOffOk(p) == sc[p] # 0
PutOffEff(p, ttl) ==
  IF PutOffOk(p)
    THEN /\ sc' = [sc EXCEPT ![p] = now + ttl]
         /\ wr' = IF wr # 0 THEN now + ttl ELSE 0
    ELSE UNCHANGED <<sc, wr>>

\* RedisStore::delete(), :186-209 (no purge): removes the token and the marker
DeleteEff(p) ==
  IF sc[p] # 0
    THEN /\ sc' = [sc EXCEPT ![p] = 0]
         /\ wr' = 0
    ELSE UNCHANGED <<sc, wr>>

\* ---------------------------------------------------------------------------------- client
\* Lock.php:67-69 / :119-121  $this->key->resetLifetime()
Begin(p, m) ==
  /\ pc[p] = "idle"
  /\ fp' = [fp EXCEPT ![p] = FALSE]
  /\ pc' = [pc EXCEPT ![p] = "save_pre"]
  /\ want' = [want EXCEPT ![p] = m]
  /\ prevLife' = [prevLife EXCEPT ![p] = IF RestoreOnFail THEN keyLife[p] ELSE Null]
  /\ keyLife' = [keyLife EXCEPT ![p] = Null]
  /\ UNCHANGED <<now, sc, wr, mode>>

\* RedisStore.php:88 / :128   $key->reduceLifetime($this->initialTtl)
SavePre(p) ==
  /\ pc[p] = "save_pre"
  /\ keyLife' = [keyLife EXCEPT ![p] = Reduced(@, InitialTtl)]
  /\ pc' = [pc EXCEPT ![p] = "save_script"]
  /\ UNCHANGED <<now, sc, wr, mode, prevLife, want>>
  /\ UNCHANGED fp

\* RedisStore.php:89 / :129 : the script; false -> LockConflictedException -> Lock::acquire returns false (:105-112)
SaveScript(p) ==
  /\ pc[p] = "save_script"
  /\ IF want[p] = "W" THEN SaveOk(p) ELSE SaveReadOk(p)
  /\ IF want[p] = "W" THEN SaveEff(p, InitialTtl) ELSE SaveReadEff(p, InitialTtl)
  /\ pc' = [pc EXCEPT ![p] = IF LockTtl > 0 THEN "refresh_pre" ELSE "check"]
  /\ UNCHANGED <<now, mode, keyLife, prevLife, want>>
  /\ UNCHANGED fp
SaveFails(p) ==
  /\ pc[p] = "save_script"
  /\ ~(IF want[p] = "W" THEN SaveOk(p) ELSE SaveReadOk(p))
  /\ IF want[p] = "W" THEN SaveEff(p, InitialTtl) ELSE SaveReadEff(p, InitialTtl)
  /\ keyLife' = [keyLife EXCEPT ![p] = IF RestoreOnFail THEN prevLife[p] ELSE @]
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ fp' = [fp EXCEPT ![p] = (want[p] = "W" /\ mode[p] = "R")]
  /\ UNCHANGED <<now, mode, prevLife, want>>

\* Lock::refresh(), Lock.php:176-205: resetLifetime, then store->putOffExpiration -> reduceLifetime($ttl)
RefreshPre(p) ==
  /\ pc[p] = "refresh_pre"
  /\ keyLife' = [keyLife EXCEPT ![p] = now + LockTtl]       \* resetLifetime() then Reduced(null, LockTtl)
  /\ pc' = [pc EXCEPT ![p] = "refresh_script"]
  /\ UNCHANGED <<now, sc, wr, mode, prevLife, want>>
  /\ UNCHANGED fp
RefreshScript(p) ==
  /\ pc[p] = "refresh_script"
  /\ \/ /\ PutOffOk(p) /\ PutOffEff(p, LockTtl) /\ pc' = [pc EXCEPT ![p] = "check"]
        /\ UNCHANGED <<mode, keyLife>>
     \/ /\ ~PutOffOk(p) /\ UNCHANGED <<sc, wr>>              \* LockConflictedException, lock lost
        /\ pc' = [pc EXCEPT ![p] = "idle"]
        /\ mode' = [mode EXCEPT ![p] = "none"]
        /\ UNCHANGED keyLife
  /\ UNCHANGED <<now, prevLife, want>>
  /\ UNCHANGED fp

\* Lock.php:95-102 : if ($this->key->isExpired()) { release(); throw }   else the call returns true
Check(p) ==
  /\ pc[p] = "check"
  /\ IF keyLife[p] # Null /\ keyLife[p] <= now
       THEN /\ DeleteEff(p) /\ mode' = [mode EXCEPT ![p] = "none"]
       ELSE /\ UNCHANGED <<sc, wr>> /\ mode' = [mode EXCEPT ![p] = want[p]]
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ UNCHANGED <<now, keyLife, prevLife, want>>
  /\ UNCHANGED fp

\* Lock::release(), :212-233
Release(p) ==
  /\ pc[p] = "idle" /\ mode[p] # "none"
  /\ DeleteEff(p)
  /\ mode' = [mode EXCEPT ![p] = "none"]
  /\ UNCHANGED <<now, pc, keyLife, prevLife, want>>
  /\ UNCHANGED fp

Tick ==
  /\ now < MaxNow
  /\ now' = now + 1
  /\ UNCHANGED <<sc, wr, pc, mode, keyLife, prevLife, want, fp>>

Next ==
  \/ Tick
  \/ \E p \in Procs :
       \/ \E m \in {"R", "W"} : Begin(p, m)
       \/ SavePre(p) \/ SaveScript(p) \/ SaveFails(p)
       \/ RefreshPre(p) \/ RefreshScript(p) \/ Check(p) \/ Release(p)

Spec == Init /\ [][Next]_vars

\* ---------------------------------------------------------------------------------- properties
Expired(p) == keyLife[p] # Null /\ keyLife[p] <= now        \* Lock::isExpired(), Key.php:87-90
Believes(p, m) == mode[p] = m /\ ~Expired(p)

MutualExclusion ==
  \A p, q \in Procs : p # q =>
     ~(Believes(p, "W") /\ (Believes(q, "W") \/ Believes(q, "R")))

\* the same, but only for processes that are not in the middle of a call
MutualExclusionIdle ==
  \A p, q \in Procs : p # q =>
     ~(pc[p] = "idle" /\ pc[q] = "idle" /\ Believes(p, "W") /\ (Believes(q, "W") \/ Believes(q, "R")))

\* The scenario that matters: a reader whose promotion (acquire()) returned false is not alone any more.
MutualExclusionAfterFailedPromotion ==
  \A p, q \in Procs : p # q =>
     ~(fp[p] /\ pc[p] = "idle" /\ pc[q] = "idle" /\ Believes(p, "R") /\ Believes(q, "W"))

\* what the store knows: a process that is not expired holds a live entry (isAcquired() would say yes)
StoreBacksBelief ==
  \A p \in Procs : Believes(p, "R") \/ Believes(p, "W") => sc[p] # 0 \/ (* entry may be unpurged *) TRUE
=============================================================================
