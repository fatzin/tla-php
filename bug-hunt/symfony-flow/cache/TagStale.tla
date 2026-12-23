------------------------------ MODULE TagStale ------------------------------
(***************************************************************************)
(* TagAwareAdapter (the version based one, Adapter/TagAwareAdapter.php).    *)
(* One key K, one tag t.  A tag version is stored in the tags pool under    *)
(* "t\1tags\1"; invalidateTags() DELETES it (TagAwareAdapter.php:122-132).  *)
(* An item stores the version of its tags, read WHEN THE ITEM IS COMMITTED  *)
(* (commit(): :282-305 -> getTagVersions(..., $persistTags = true) :372-436,*)
(* a missing version gets a new random one :420-424).  A read compares the  *)
(* stored versions with the current ones (getItems() :194-203).             *)
(*                                                                         *)
(* P = a process that computes the value for K (CacheInterface::get() with  *)
(*     a callback, ContractsTrait::doGet() :62-124 : miss, callback, save). *)
(* Q = a process that changes the source of truth, then invalidates t.      *)
(***************************************************************************)
EXTENDS Naturals

CONSTANT CaptureAtStart   \* FALSE = the code as it is; TRUE = what a fix would have to do

VARIABLES
  src,       \* version of the data in the database
  tagVer,    \* 0 = the tag version does not exist, else its (random) version
  nextVer,   \* generator of fresh random versions
  item,      \* the cached item: [value, ver]; ver = 0 means no item
  pcP, pVal, pCap,   \* process P: "idle" | "ready", the value it computed, the tag version it captured
  pcQ,       \* process Q: "idle" | "updated"
  lastInv,   \* src at the moment the last invalidateTags() returned (history variable)
  rounds     \* bound

vars == <<src, tagVer, nextVer, item, pcP, pVal, pCap, pcQ, lastInv, rounds>>

Init == /\ src = 0 /\ tagVer = 0 /\ nextVer = 1 /\ item = [value |-> 0, ver |-> 0]
        /\ pcP = "idle" /\ pVal = 0 /\ pCap = 0 /\ pcQ = "idle" /\ lastInv = 0 /\ rounds = 0

Valid(it) == it.ver /= 0 /\ it.ver = tagVer

\* P: the cache misses, the callback reads the database (and, in the fixed variant, the tag version first)
PCompute ==
  /\ pcP = "idle" /\ ~Valid(item) /\ rounds < 2
  /\ pVal' = src
  /\ IF CaptureAtStart
        THEN IF tagVer = 0 THEN /\ pCap' = nextVer /\ tagVer' = nextVer /\ nextVer' = nextVer + 1
                            ELSE /\ pCap' = tagVer /\ UNCHANGED <<tagVer, nextVer>>
        ELSE /\ pCap' = 0 /\ UNCHANGED <<tagVer, nextVer>>
  /\ pcP' = "ready" /\ rounds' = rounds + 1
  /\ UNCHANGED <<src, item, pcQ, lastInv>>

\* P: save -> commit(): the tag versions are read now; a missing one is created (:418-424)
PCommit ==
  /\ pcP = "ready"
  /\ IF CaptureAtStart
        THEN item' = [value |-> pVal, ver |-> pCap] /\ UNCHANGED <<tagVer, nextVer>>
        ELSE IF tagVer = 0
                THEN /\ tagVer' = nextVer /\ nextVer' = nextVer + 1
                     /\ item' = [value |-> pVal, ver |-> nextVer]
                ELSE /\ item' = [value |-> pVal, ver |-> tagVer] /\ UNCHANGED <<tagVer, nextVer>>
  /\ pcP' = "idle"
  /\ UNCHANGED <<src, pVal, pCap, pcQ, lastInv, rounds>>

QUpdate ==
  /\ pcQ = "idle" /\ src < 2
  /\ src' = src + 1 /\ pcQ' = "updated"
  /\ UNCHANGED <<tagVer, nextVer, item, pcP, pVal, pCap, lastInv, rounds>>

\* invalidateTags(['t']): deleteItems(["t\1tags\1"])   (TagAwareAdapter.php:131)
QInvalidate ==
  /\ pcQ = "updated"
  /\ tagVer' = 0 /\ lastInv' = src /\ pcQ' = "idle"
  /\ UNCHANGED <<src, nextVer, item, pcP, pVal, pCap, rounds>>

Next == PCompute \/ PCommit \/ QUpdate \/ QInvalidate
Spec == Init /\ [][Next]_vars

\* The contract of invalidateTags(): once it returned, no item that was computed from older data is served.
NoStaleRead == Valid(item) => item.value >= lastInv

\* sanity: must be violated -> the cache does serve valid items
SanityNeverValid == ~Valid(item)
==============================================================================
