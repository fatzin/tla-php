---------------------------- MODULE SemaphoreRedis ----------------------------
(***************************************************************************)
(* Semaphore::acquire()/refresh() over Semaphore\Store\RedisStore with a    *)
(* limit of 1 slot (weight 1).  Files: src/Symfony/Component/Semaphore/     *)
(* Semaphore.php:64-84 and :86-110, Store/RedisStore.php:40-141, Key.php.   *)
(*                                                                          *)
(* Redis: timeKey (token -> expiry), weightKey (token -> weight).  The Lua  *)
(* scripts are atomic.  save() purges expired members of timeKey and then   *)
(* rebuilds weightKey from the members that are left (ZINTERSTORE).         *)
(* Semaphore.php:68-69 calls $this->store->save() FIRST and only then       *)
(* $this->key->reduceLifetime($ttl); the store computes the expiry from the *)
(* clock it reads inside the script.                                        *)
(*                                                                          *)
(* Property: with a limit of L, at most L semaphores are "not expired"      *)
(* (Semaphore::isExpired() is false) at the same time.                      *)
(***************************************************************************)
EXTENDS Integers, FiniteSets

CONSTANTS Procs, Limit, Ttl, MaxNow,
          LifetimeBefore   \* FALSE = the code as it is; TRUE = mutant: key->reduceLifetime() before store->save() (as the Lock stores do)

VARIABLES now, tk, wk, pc, keyLife, held, t0

vars == <<now, tk, wk, pc, keyLife, held, t0>>
Null == -1

Init ==
  /\ now = 1
  /\ tk = [p \in Procs |-> 0]        \* expiry in timeKey, 0 = absent
  /\ wk = [p \in Procs |-> 0]        \* weight in weightKey, 0 = absent
  /\ pc = [p \in Procs |-> "idle"]
  /\ keyLife = [p \in Procs |-> Null]
  /\ held = [p \in Procs |-> FALSE]   \* acquire() returned true and nothing released it
  /\ t0 = [p \in Procs |-> 0]

\* ZREMRANGEBYSCORE timeKey -inf now ; ZINTERSTORE weightKey 2 weightKey timeKey WEIGHTS 1 0
PTk == [p \in Procs |-> IF tk[p] <= now THEN 0 ELSE tk[p]]
PWk == [p \in Procs |-> IF PTk[p] # 0 THEN wk[p] ELSE 0]
Total(w) == Cardinality({p \in Procs : w[p] # 0})

Begin(p) ==                                    \* Semaphore.php:67 resetLifetime()
  /\ pc[p] = "idle"
  /\ ~held[p]                                   \* fresh acquires only: re-acquiring a held semaphore is a separate question
  /\ keyLife' = [keyLife EXCEPT ![p] = Null]
  /\ t0' = [t0 EXCEPT ![p] = now]
  /\ pc' = [pc EXCEPT ![p] = IF LifetimeBefore THEN "pre" ELSE "script"]
  /\ UNCHANGED <<now, tk, wk, held>>

Pre(p) ==                                      \* mutant only
  /\ pc[p] = "pre"
  /\ keyLife' = [keyLife EXCEPT ![p] = now + Ttl]
  /\ pc' = [pc EXCEPT ![p] = "script"]
  /\ UNCHANGED <<now, tk, wk, held, t0>>

\* RedisStore.php:46-86 : the script, at the time Redis reads it (the PHP clock is passed as ARGV[2])
Script(p) ==
  /\ pc[p] = "script"
  /\ LET acquired == PTk[p] # 0
         w == PWk
     IN IF acquired \/ Total(w) + 1 <= Limit
          THEN /\ tk' = [PTk EXCEPT ![p] = now + Ttl]
               /\ wk' = [w EXCEPT ![p] = 1]
               /\ pc' = [pc EXCEPT ![p] = IF LifetimeBefore THEN "idle" ELSE "post"]
               /\ held' = [held EXCEPT ![p] = TRUE]
          ELSE /\ tk' = PTk /\ wk' = w                 \* the purge stays; SemaphoreAcquiringException -> acquire() returns false
               /\ pc' = [pc EXCEPT ![p] = "idle"]
               /\ UNCHANGED held
  /\ UNCHANGED <<now, keyLife, t0>>

Post(p) ==                                     \* Semaphore.php:69 $this->key->reduceLifetime($this->ttlInSecond)
  /\ pc[p] = "post"
  /\ keyLife' = [keyLife EXCEPT ![p] = now + Ttl]
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ UNCHANGED <<now, tk, wk, held, t0>>

Release(p) ==                                  \* RedisStore.php:145-155
  /\ pc[p] = "idle" /\ held[p]
  /\ tk' = [tk EXCEPT ![p] = 0]
  /\ wk' = [wk EXCEPT ![p] = 0]
  /\ held' = [held EXCEPT ![p] = FALSE]
  /\ UNCHANGED <<now, pc, keyLife, t0>>

Tick ==
  /\ now < MaxNow
  /\ now' = now + 1
  /\ UNCHANGED <<tk, wk, pc, keyLife, held, t0>>

Next == Tick \/ \E p \in Procs : Begin(p) \/ Pre(p) \/ Script(p) \/ Post(p) \/ Release(p)

Spec == Init /\ [][Next]_vars

Expired(p) == keyLife[p] # Null /\ keyLife[p] <= now           \* Key::isExpired(), Key.php:124-127
Live(p) == held[p] /\ pc[p] = "idle" /\ ~Expired(p)

\* at most Limit semaphores are usable at the same time
LimitRespected == Cardinality({p \in Procs : Live(p)}) <= Limit

\* what the store says: the live slots in Redis never exceed the limit (the store itself is right)
StoreRespectsLimit == Total(PTk) <= Limit
=============================================================================
