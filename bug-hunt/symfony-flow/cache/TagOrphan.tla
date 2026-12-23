------------------------------ MODULE TagOrphan ------------------------------
(***************************************************************************)
(* AbstractTagAwareAdapter family (RedisTagAwareAdapter, PdoTagAwareAdapter,*)
(* FilesystemTagAwareAdapter, MongoDb...): one cache key K, one tag t.      *)
(* The pool keeps the item (with its tags inside the value) and, apart, the *)
(* set of the keys of tag t: set(t).  invalidateTags([t]) deletes the items *)
(* of set(t).  So an item that exists, is tagged t, and is NOT in set(t)    *)
(* survives every later invalidation of t (an "orphan"), until its TTL.     *)
(*                                                                         *)
(* Processes (each step is one store command; file = Symfony/Component/Cache/Adapter):                  *)
(*   Saver   save(K, tags t):  commit() AbstractTagAwareAdapter.php:196,224 -> doSave                  *)
(*           Redis RedisTagAwareAdapter.php:186-208: pipeline  SETEX K ; SADD set(t) K                *)
(*   Deleter deleteItem(K):    AbstractTagAwareAdapter.php:266-316                                    *)
(*           step 1 doDeleteYieldTags (Redis: ONE Lua script GET+UNLINK, :224-239;                    *)
(*                  default impl, used by Pdo/Mongo: doFetch then doDelete, :187-194),               *)
(*           step 2 doDeleteTagRelations (:293)  Redis: SREM set(t) K  (:268-281)                     *)
(*   Invalidator invalidateTags([t]): :318-338, Redis Lua script :283-320 (atomic):                   *)
(*           DEL every K of set(t) ; DEL set(t)                                                       *)
(***************************************************************************)
EXTENDS Naturals

CONSTANTS Atomic,   \* TRUE = Redis: fetch tags and delete the item in one script; FALSE = default doDeleteYieldTags
          GuardedSrem  \* proposed fix: step 2 removes K from set(t) only if K does not exist any more (one Lua script)

VARIABLES
  item,     \* K exists in the pool (it is tagged t)
  member,   \* K \in set(t)
  pcS,      \* saver:   "idle" | "stored"   (SETEX done, SADD not yet)
  pcD,      \* deleter: "idle" | "fetched" | "deleted"   ("fetched" only when not Atomic)
  seenTag,  \* deleter: the tag list it read in step 1 (K was tagged t)
  saves, deletes, invs   \* counters, to bound the search

vars == <<item, member, pcS, pcD, seenTag, saves, deletes, invs>>
Bound == 2

Init == /\ item = FALSE /\ member = FALSE /\ pcS = "idle" /\ pcD = "idle" /\ seenTag = FALSE
        /\ saves = 0 /\ deletes = 0 /\ invs = 0

SaverSetex == /\ pcS = "idle" /\ saves < Bound
              /\ item' = TRUE /\ pcS' = "stored" /\ saves' = saves + 1
              /\ UNCHANGED <<member, pcD, seenTag, deletes, invs>>
SaverSadd  == /\ pcS = "stored"
              /\ member' = TRUE /\ pcS' = "idle"
              /\ UNCHANGED <<item, pcD, seenTag, saves, deletes, invs>>

\* step 1 of deleteItems()
DeleterStart ==
  /\ pcD = "idle" /\ deletes < Bound
  /\ IF Atomic
        THEN /\ seenTag' = item /\ item' = FALSE /\ pcD' = "deleted"
        ELSE /\ seenTag' = item /\ pcD' = "fetched" /\ UNCHANGED item
  /\ deletes' = deletes + 1
  /\ UNCHANGED <<member, pcS, saves, invs>>
DeleterDelete ==  \* non atomic variant: doDelete() after doFetch()
  /\ pcD = "fetched"
  /\ item' = FALSE /\ pcD' = "deleted"
  /\ UNCHANGED <<member, pcS, seenTag, saves, deletes, invs>>
\* step 2: doDeleteTagRelations([t => [K]]) only if step 1 saw tag t
DeleterSrem ==
  /\ pcD = "deleted"
  /\ member' = IF seenTag /\ ~(GuardedSrem /\ item) THEN FALSE ELSE member
  /\ pcD' = "idle" /\ seenTag' = FALSE
  /\ UNCHANGED <<item, pcS, saves, deletes, invs>>

Invalidate ==
  /\ invs < Bound
  /\ item' = IF member THEN FALSE ELSE item
  /\ member' = FALSE
  /\ invs' = invs + 1
  /\ UNCHANGED <<pcS, pcD, seenTag, saves, deletes>>

Next == SaverSetex \/ SaverSadd \/ DeleterStart \/ DeleterDelete \/ DeleterSrem \/ Invalidate
Spec == Init /\ [][Next]_vars

\* Contract (docblock of AbstractTagAwareAdapter::invalidateTags / TagAwareAdapterInterface):
\* "invalidateTags: Invalidates cached items using tags." => an item tagged t must be reachable from t.
\* When no operation is in progress, every existing item tagged t is in set(t).
IndexComplete == (pcS = "idle" /\ pcD = "idle") => (item => member)

\* sanity (must be violated): the interleavings that matter are reachable
SanityNeverDeleteWhileSaving == ~(pcS = "stored" /\ pcD = "deleted")
SanityNeverInvalidated == invs = 0
==============================================================================
