---------------------------- MODULE FlockStore ----------------------------
(***************************************************************************)
(* Model of Symfony\Component\Lock\Store\FlockStore::lock() / delete() with *)
(* $removeOnRelease (src/Symfony/Component/Lock/Store/FlockStore.php).      *)
(*                                                                          *)
(* One lock name = one path.  Files are inodes; flock() is per inode.       *)
(* Every action is one system call or one line of PHP between two calls.    *)
(* Line numbers refer to FlockStore.php.                                    *)
(***************************************************************************)
EXTENDS Naturals, FiniteSets

CONSTANTS Procs,            \* set of positive naturals (processes, each with one Key)
          MaxInode,         \* bound on inodes ever created
          RemoveOnRelease,  \* the constructor flag (:46)
          InodeCheck        \* TRUE = the code as it is (:111-128); FALSE = mutant that skips the check

VARIABLES path,      \* inode the path names now, 0 = no file
          nextIno,   \* next inode number
          exH,       \* [1..MaxInode -> 0 or the process that holds LOCK_EX]
          shH,       \* [1..MaxInode -> set of processes that hold LOCK_SH]
          pc, want, blk, hdl, held

vars == <<path, nextIno, exH, shH, pc, want, blk, hdl, held>>

Inodes == 1..MaxInode

TypeOK ==
  /\ path \in 0..MaxInode
  /\ nextIno \in 1..(MaxInode + 1)
  /\ exH \in [Inodes -> {0} \cup Procs]
  /\ shH \in [Inodes -> SUBSET Procs]
  /\ pc \in [Procs -> {"idle", "open", "flock", "check", "held", "unlock"}]
  /\ want \in [Procs -> {"R", "W"}]
  /\ blk \in [Procs -> BOOLEAN]
  /\ hdl \in [Procs -> 0..MaxInode]
  /\ held \in [Procs -> {"none", "R", "W"}]

Init ==
  /\ path = 0
  /\ nextIno = 1
  /\ exH = [i \in Inodes |-> 0]
  /\ shH = [i \in Inodes |-> {}]
  /\ pc = [p \in Procs |-> "idle"]
  /\ want = [p \in Procs |-> "R"]
  /\ blk = [p \in Procs |-> TRUE]
  /\ hdl = [p \in Procs |-> 0]
  /\ held = [p \in Procs |-> "none"]

\* flock(handle, LOCK_UN) of process p on inode i
Unlocked(p, i) ==
  /\ exH' = [exH EXCEPT ![i] = IF @ = p THEN 0 ELSE @]
  /\ shH' = [shH EXCEPT ![i] = @ \ {p}]

\* :79-91  lock($key, $read, $blocking) called on a Key without state: $handle = null
Start(p, m, b) ==
  /\ pc[p] = "idle"
  /\ pc' = [pc EXCEPT ![p] = "open"]
  /\ want' = [want EXCEPT ![p] = m]
  /\ blk' = [blk EXCEPT ![p] = b]
  /\ hdl' = [hdl EXCEPT ![p] = 0]
  /\ UNCHANGED <<path, nextIno, exH, shH, held>>

\* :83-91  Key with state of the other mode: promotion / demotion.  The state is removed, the handle is kept,
\* and the old flock is still held until flock() below replaces it (Linux converts a lock by dropping it first).
Convert(p, b) ==
  /\ pc[p] = "held"
  /\ LET m == IF held[p] = "R" THEN "W" ELSE "R"
         i == hdl[p]
     IN /\ want' = [want EXCEPT ![p] = m]
        /\ blk' = [blk EXCEPT ![p] = b]
        /\ held' = [held EXCEPT ![p] = "none"]                 \* :90 $key->removeState()
        /\ Unlocked(p, i)                                      \* conversion = unlock + lock (not atomic)
        /\ pc' = [pc EXCEPT ![p] = "flock"]
  /\ UNCHANGED <<path, nextIno, hdl>>

\* :100-102 and openFile() :178-217 : open the file, or create it when the path names nothing
Open(p) ==
  /\ pc[p] = "open"
  /\ IF path # 0
       THEN /\ hdl' = [hdl EXCEPT ![p] = path]
            /\ UNCHANGED <<path, nextIno>>
       ELSE /\ nextIno <= MaxInode
            /\ path' = nextIno
            /\ nextIno' = nextIno + 1
            /\ hdl' = [hdl EXCEPT ![p] = nextIno]
  /\ pc' = [pc EXCEPT ![p] = "flock"]
  /\ UNCHANGED <<exH, shH, want, blk, held>>

\* :106  flock($handle, LOCK_SH|LOCK_EX [| LOCK_NB])
Flock(p) ==
  /\ pc[p] = "flock"
  /\ LET i == hdl[p]
         ok == IF want[p] = "W" THEN exH[i] = 0 /\ shH[i] = {}
                                ELSE exH[i] = 0
     IN IF ok
          THEN /\ IF want[p] = "W" THEN /\ exH' = [exH EXCEPT ![i] = p]
                                        /\ shH' = shH
                                   ELSE /\ shH' = [shH EXCEPT ![i] = @ \cup {p}]
                                        /\ exH' = exH
               /\ pc' = [pc EXCEPT ![p] = "check"]
               /\ hdl' = hdl
          ELSE /\ ~blk[p]                       \* blocking: waits.  non-blocking: :107-108 fclose + throw
               /\ UNCHANGED <<exH, shH>>
               /\ pc' = [pc EXCEPT ![p] = "idle"]
               /\ hdl' = [hdl EXCEPT ![p] = 0]
  /\ UNCHANGED <<path, nextIno, want, blk, held>>

\* :111-138  inode check, then $key->setState()
Check(p) ==
  /\ pc[p] = "check"
  /\ LET i == hdl[p] IN
     IF ~RemoveOnRelease \/ ~InodeCheck \/ path = i
       THEN /\ pc' = [pc EXCEPT ![p] = "held"]
            /\ held' = [held EXCEPT ![p] = want[p]]
            /\ UNCHANGED <<exH, shH, hdl>>
       ELSE /\ Unlocked(p, i)                                \* :130-131
            /\ hdl' = [hdl EXCEPT ![p] = 0]
            /\ pc' = [pc EXCEPT ![p] = IF blk[p] THEN "open" ELSE "idle"]   \* :135-137
            /\ UNCHANGED held
  /\ UNCHANGED <<path, nextIno, want, blk>>

\* :149-168 delete(): unlink (exclusive locks only, :160) and then unlock + fclose
Release(p) ==
  /\ pc[p] = "held"
  /\ path' = IF RemoveOnRelease /\ held[p] = "W" THEN 0 ELSE path
  /\ held' = [held EXCEPT ![p] = "none"]
  /\ pc' = [pc EXCEPT ![p] = "unlock"]
  /\ UNCHANGED <<nextIno, exH, shH, want, blk, hdl>>

Unlock(p) ==
  /\ pc[p] = "unlock"
  /\ Unlocked(p, hdl[p])
  /\ hdl' = [hdl EXCEPT ![p] = 0]
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ UNCHANGED <<path, nextIno, want, blk, held>>

\* the process dies: the kernel closes its files, which drops its flocks; the file stays
Crash(p) ==
  /\ pc[p] # "idle"
  /\ \/ /\ hdl[p] # 0
        /\ Unlocked(p, hdl[p])
     \/ /\ hdl[p] = 0
        /\ UNCHANGED <<exH, shH>>
  /\ hdl' = [hdl EXCEPT ![p] = 0]
  /\ held' = [held EXCEPT ![p] = "none"]
  /\ pc' = [pc EXCEPT ![p] = "idle"]
  /\ UNCHANGED <<path, nextIno, want, blk>>

Next ==
  \E p \in Procs :
     \/ \E m \in {"R", "W"}, b \in BOOLEAN : Start(p, m, b)
     \/ \E b \in BOOLEAN : Convert(p, b)
     \/ Open(p) \/ Flock(p) \/ Check(p) \/ Release(p) \/ Unlock(p)
     \/ Crash(p)

Spec == Init /\ [][Next]_vars

\* ---- properties --------------------------------------------------------------------------------

\* Lock contract: an exclusive holder is alone.
MutualExclusion ==
  \A p, q \in Procs : p # q => ~(held[p] = "W" /\ held[q] # "none")

\* A holder really has the OS lock it claims, on the file the path names (so that others find it).
HolderHasFlock ==
  \A p \in Procs : held[p] # "none" =>
       /\ hdl[p] # 0
       /\ IF held[p] = "W" THEN exH[hdl[p]] = p ELSE p \in shH[hdl[p]]
HolderFileIsAtPath ==
  RemoveOnRelease => \A p \in Procs : held[p] # "none" => path = hdl[p]

\* The mutants must be caught: this is false when the model reaches a violation.
=============================================================================
