---- MODULE Peterson ----
EXTENDS Integers, NaturalsInduction, TLAPS
Not(i) == IF i = 0 THEN 1 ELSE 0
VARIABLES flag, turn, pc
vars == <<flag, turn, pc>>
ProcSet == {0, 1}
Init == /\ flag = [i \in {0, 1} |-> FALSE]
        /\ turn = 0
        /\ pc = [self \in ProcSet |-> "a0"]
a0(self) == /\ pc[self] = "a0" /\ pc' = [pc EXCEPT ![self] = "a1"] /\ UNCHANGED <<flag, turn>>
a1(self) == /\ pc[self] = "a1" /\ flag' = [flag EXCEPT ![self] = TRUE] /\ pc' = [pc EXCEPT ![self] = "a2"] /\ turn' = turn
a2(self) == /\ pc[self] = "a2" /\ turn' = Not(self) /\ pc' = [pc EXCEPT ![self] = "a3a"] /\ flag' = flag
a3a(self) == /\ pc[self] = "a3a" /\ IF flag[Not(self)] THEN pc' = [pc EXCEPT ![self] = "a3b"] ELSE pc' = [pc EXCEPT ![self] = "cs"]
             /\ UNCHANGED <<flag, turn>>
a3b(self) == /\ pc[self] = "a3b" /\ IF turn = Not(self) THEN pc' = [pc EXCEPT ![self] = "a3a"] ELSE pc' = [pc EXCEPT ![self] = "cs"]
             /\ UNCHANGED <<flag, turn>>
cs(self) == /\ pc[self] = "cs" /\ pc' = [pc EXCEPT ![self] = "a4"] /\ UNCHANGED <<flag, turn>>
a4(self) == /\ pc[self] = "a4" /\ flag' = [flag EXCEPT ![self] = FALSE] /\ pc' = [pc EXCEPT ![self] = "a0"] /\ turn' = turn
proc(self) == a0(self) \/ a1(self) \/ a2(self) \/ a3a(self) \/ a3b(self) \/ cs(self) \/ a4(self)
Next == \E self \in {0, 1} : proc(self)
Spec == Init /\ [][Next]_vars
MutualExclusion == ~(pc[0] = "cs" /\ pc[1] = "cs")
TypeOK == /\ pc \in [{0, 1} -> {"a0", "a1", "a2", "a3a", "a3b", "cs", "a4"}]
          /\ turn \in {0, 1} /\ flag \in [{0, 1} -> BOOLEAN]
I == \A i \in {0, 1} :
       /\ (pc[i] \in {"a2", "a3a", "a3b", "cs", "a4"} => flag[i])
       /\ (pc[i] \in {"cs", "a4"} => /\ pc[Not(i)] \notin {"cs", "a4"}
                                     /\ (pc[Not(i)] \in {"a3a", "a3b"} => turn = i))
Inv == TypeOK /\ I
THEOREM Safety == Spec => []MutualExclusion
<1>1. Init => Inv
  BY DEF Init, Inv, TypeOK, I, ProcSet, Not
<1>2. Inv /\ [Next]_vars => Inv'
  <2> SUFFICES ASSUME Inv, [Next]_vars PROVE Inv'
    OBVIOUS
  <2>1. TypeOK'
    BY DEF Inv, TypeOK, Next, proc, a0, a1, a2, a3a, a3b, cs, a4, vars, Not
  <2>2. I'
    <3>1. CASE UNCHANGED vars
      BY <3>1 DEF Inv, I, vars, TypeOK
    <3>2. ASSUME NEW self \in {0, 1}, proc(self) PROVE I'
      BY <3>2 DEF Inv, TypeOK, I, proc, a0, a1, a2, a3a, a3b, cs, a4, Not
    <3>. QED BY <3>1, <3>2 DEF Next
  <2>3. QED BY <2>1, <2>2 DEF Inv
<1>3. Inv => MutualExclusion
  BY DEF Inv, I, MutualExclusion, Not, TypeOK
<1>4. QED
  BY <1>1, <1>2, <1>3, PTL DEF Spec
THEOREM Sum == \A n \in Nat : n * 2 = n + n
<1> DEFINE P(n) == n * 2 = n + n
<1>1. P(0) OBVIOUS
<1>2. \A n \in Nat : P(n) => P(n + 1) OBVIOUS
<1>3. \A n \in Nat : P(n)
  <2> HIDE DEF P
  <2> QED BY <1>1, <1>2, NatInduction
<1>4. QED BY <1>3
====
