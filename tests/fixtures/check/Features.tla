---- MODULE Features ----
EXTENDS Naturals, TLC
CONSTANTS Procs, Max
VARIABLES pc, count, box

Chan == INSTANCE Channel WITH Data <- 0..Max, chan <- box

vars == <<pc, count, box>>

Init == /\ pc \in [Procs -> {"idle"}]
        /\ count = 0
        /\ box = 0

Work(p) == /\ pc[p] = "idle"
           /\ count < Max
           /\ pc' = [pc EXCEPT ![p] = "busy"]
           /\ count' = count + 1
           /\ Chan!Send(count + 1)

Rest(p) == LET done == "idle"
           IN /\ pc[p] = "busy"
              /\ pc' = [pc EXCEPT ![p] = done]
              /\ UNCHANGED <<count, box>>

Next == \E p \in Procs : Work(p) \/ Rest(p)

Spec == Init /\ [][Next]_vars

TypeOK == /\ pc \in [Procs -> {"idle", "busy"}]
          /\ count \in 0..Max
          /\ Chan!TypeOK

Grows == [][count' >= count]_count
CanMove == ENABLED Next \/ count = Max
LevelOK == TLCGet("level") = count + 1 \/ count > 0
Bounded == count < 2
Small == count <= 1
OnlyCount == count
Symm == Permutations(Procs)
====
