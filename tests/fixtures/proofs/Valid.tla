---- MODULE Valid ----
\* The true neighbors of the theorems in Invalid.tla.
EXTENDS Integers, Sequences, FiniteSets, TLAPS
CONSTANTS S, T, a, b, c, f, g, P(_), Q(_, _), Op(_)
VARIABLES x, y
RECURSIVE Fact(_)
Fact(n) == IF n = 0 THEN 1 ELSE n * Fact(n - 1)
Hidden == x = 1
Ch(z) == CHOOSE w \in S : w # z
fr[n \in Nat] == IF n = 0 THEN 0 ELSE fr[n - 1] + 1
Act == x' = x + 1
THEOREM g4 == (-7) \div 2 = -4 OBVIOUS
THEOREM g5 == (-7) % 2 = 1 OBVIOUS
THEOREM g6 == a \in DOMAIN f => [f EXCEPT ![a] = b][a] = b OBVIOUS
THEOREM g7 == \A s \in Seq(S) : s # <<>> => Tail(s) \in Seq(S) OBVIOUS
THEOREM g8 == \A s \in Seq(S) : s # <<>> => Head(s) \in S OBVIOUS
THEOREM g10 == Hidden => x = 1 BY DEF Hidden
THEOREM g19 == ENABLED (x' = 1 /\ y' = 2) BY ExpandENABLED
THEOREM g21 == [](x = 1) => (x = 1) BY PTL
THEOREM g22 == [](x = 1) => <>(x = 1) BY PTL
THEOREM g28 == \A i \in Int : i > 0 => \E j \in Nat : j < i OBVIOUS
THEOREM g30 == f \in [S -> T] /\ g \in [S -> T] /\ (\A i \in S : f[i] = g[i]) => f = g OBVIOUS
THEOREM g31 == {i \in S : P(i)} = {} => \A i \in S : ~P(i) OBVIOUS
THEOREM g32 == UNION {S, T} = S \cup T OBVIOUS
THEOREM g34 == (\E j \in T : \A i \in S : Q(i, j)) => (\A i \in S : \E j \in T : Q(i, j)) OBVIOUS
THEOREM g37 == S # {} => (CHOOSE i \in S : TRUE) \in S OBVIOUS
THEOREM g39 == <<a, b>> \in S \X T => a \in S OBVIOUS
THEOREM g40 == a \in Nat /\ a # 1 /\ a # 0 => a >= 2 OBVIOUS
THEOREM g48 == Append(<<1>>, 2) = <<1, 2>> OBVIOUS
THEOREM g49 == \A s \in Seq(S) : Len(s) > 0 => Len(Tail(s)) = Len(s) - 1 OBVIOUS
THEOREM g55 == a \in 1..3 => a \in {1, 2, 3} OBVIOUS
THEOREM g60 == UNCHANGED <<x, y>> => UNCHANGED x OBVIOUS
THEOREM g62 == ASSUME NEW CONSTANT k \in Nat, k > 3 PROVE k >= 4 OBVIOUS
THEOREM g65 == ASSUME S # {}, \A i \in S : P(i) PROVE \E i \in S : P(i)
<1>1. PICK i \in S : TRUE OBVIOUS
<1> QED BY <1>1
THEOREM g68 == [](x = 1) => <>[](x = 1) BY PTL
====
