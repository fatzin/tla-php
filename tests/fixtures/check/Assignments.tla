---- MODULE Assignments ----
(* Every way of naming the variable that an action assigns. *)
EXTENDS Naturals
VARIABLES a, b, c
vars == <<a, b, c>>
rest == <<b, c>>

C(max) == INSTANCE Cell WITH Max <- max, cell <- c

Init == a = 0 /\ b \in {0} /\ c \in 0..0

\* The variable is an argument, passed on once.
Set(v, e) == v' = e
Pass(w, e) == Set(w, e)
ByArgument == a < 2 /\ Pass(a, a + 1) /\ UNCHANGED rest

\* The primed variable is a LET definition.
ByLet == LET next == b' IN
         /\ a = 2 /\ b < 2
         /\ next \in {b + 1, b + 2}
         /\ next < 3
         /\ UNCHANGED <<a, c>>

\* The assignment is an operator argument.
Apply(F(_), x) == F(x)
ByLambda == /\ b = 2
            /\ Apply(LAMBDA x : a' = x, 0)
            /\ Apply(LAMBDA x : b' = x, 0)
            /\ UNCHANGED c

\* A recursive action finds its variable a call at a time.
RECURSIVE Down(_, _)
Down(v, n) == IF n = 0 THEN v' = 0 ELSE Down(v, n - 1)
ByRecursion == a = 1 /\ Down(a, 3) /\ UNCHANGED rest

\* The instance depends on a bound value.
ByInstance == /\ \E m \in {1, 2} : C(m)!Fill(1) \/ C(m)!Clear
              /\ UNCHANGED a /\ UNCHANGED b

\* The instance's variable is an argument.
V(v) == INSTANCE Cell WITH Max <- 1, cell <- v
ByVariable == c = 2 /\ V(b)!Fill(1) /\ UNCHANGED <<a, c>>

\* Assignments in \A meet: only equal ones hold.
ByForAll == /\ a = 2
            /\ \A i \in 1..3 : a' = i \div 4
            /\ UNCHANGED rest

Next == ByArgument \/ ByLet \/ ByLambda \/ ByRecursion \/ ByInstance \/ ByVariable \/ ByForAll
Spec == Init /\ [][Next]_vars

TypeOK == a \in 0..2 /\ b \in 0..2 /\ c \in 0..2
\* ENABLED with arguments: the same action over different variables.
CanSet(v) == ENABLED (Set(v, 1) /\ v = 0)
Lazy(v) == [][v' >= v \/ v' = 0]_v
OnlyIf(p, e) == IF p THEN e ELSE TRUE
Enabled == OnlyIf(FALSE, 1 + "a") /\ (CanSet(a) <=> a = 0) /\ (CanSet(b) <=> b = 0) /\ (CanSet(c) <=> c = 0)
GrowsOrClears == Lazy(a) /\ Lazy(b) /\ Lazy(c)
====
