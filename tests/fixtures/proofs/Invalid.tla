---- MODULE Invalid ----
\* None of these may be proved: they are false, or true only for some values, or
\* they need a definition that the proof does not cite.
EXTENDS Integers, Sequences, FiniteSets, TLAPS
CONSTANTS S, T, a, b, c, f, g, P(_), Q(_, _), Op(_)
VARIABLES x, y
RECURSIVE Fact(_)
Fact(n) == IF n = 0 THEN 1 ELSE n * Fact(n - 1)
Hidden == x = 1
Ch(z) == CHOOSE w \in S : w # z
fr[n \in Nat] == IF n = 0 THEN 0 ELSE fr[n - 1] + 1
Act == x' = x + 1
THEOREM w1 == 1 # "a" OBVIOUS
THEOREM w2 == a # {a} OBVIOUS
THEOREM w3 == 1 \div 0 = 0 OBVIOUS
THEOREM w4 == (-7) \div 2 = -3 OBVIOUS
THEOREM w5 == (-7) % 2 = -1 OBVIOUS
THEOREM w6 == [f EXCEPT ![a] = b][a] = b OBVIOUS
THEOREM w7 == \A s \in Seq(S) : Tail(s) \in Seq(S) OBVIOUS
THEOREM w8 == \A s \in Seq(S) : Head(s) \in S OBVIOUS
THEOREM w9 == \A s \in Seq(S) : s[1] \in S OBVIOUS
THEOREM w10 == Hidden => x = 1 OBVIOUS
THEOREM w11 == Fact(3) = 6 OBVIOUS
THEOREM w12 == (\E w \in S : w # a) => Ch(a) = Ch(b) BY DEF Ch
THEOREM w13 == Cardinality(S) \in Nat OBVIOUS
THEOREM w14 == S \subseteq T => Cardinality(S) <= Cardinality(T) OBVIOUS
THEOREM w15 == Cardinality({a, b}) = 2 OBVIOUS
THEOREM w16 == x = x' OBVIOUS
THEOREM w17 == a = a' => x = x' OBVIOUS
THEOREM w18 == P(x) => P(x') OBVIOUS
THEOREM w19 == x = y => ENABLED (x' = 1 /\ y' = 2 /\ x' = y') BY ExpandENABLED
THEOREM w20 == ENABLED (x' = x' + 1) BY ExpandENABLED
THEOREM w21 == [](x = 1) => [](y = 1) BY PTL
THEOREM w22 == <>(x = 1) => [](x = 1) BY PTL
THEOREM w23 == (x = 1) => [](x = 1) BY PTL
THEOREM w24 == [][Act]_x => <>(x = 5) BY PTL DEF Act
THEOREM w25 == WF_x(Act) BY PTL DEF Act
THEOREM w26 == \A i \in Int : i * i > i OBVIOUS
THEOREM w27 == \A i \in Nat, j \in Nat : i - j >= 0 OBVIOUS
THEOREM w28 == \A i \in Int : \E j \in Nat : j < i OBVIOUS
THEOREM w29 == f = [i \in DOMAIN f |-> f[i]] OBVIOUS
THEOREM w30 == f \in [S -> T] /\ g \in [S -> T] /\ f[a] = g[a] => f = g OBVIOUS
THEOREM w31 == {i \in S : P(i)} = {} => \A i : ~P(i) OBVIOUS
THEOREM w32 == UNION {S, T} = S \cap T OBVIOUS
THEOREM w33 == S \in SUBSET T => T \in SUBSET S OBVIOUS
THEOREM w34 == (\A i \in S : \E j \in T : Q(i, j)) => (\E j \in T : \A i \in S : Q(i, j)) OBVIOUS
THEOREM w35 == LET z == a IN \E z2 \in S : z2 = z OBVIOUS
THEOREM w36 == (CHOOSE i \in Int : i > 5) = 6 OBVIOUS
THEOREM w37 == (CHOOSE i \in S : TRUE) \in S OBVIOUS
THEOREM w38 == [p |-> a, q |-> b] = [p |-> b, q |-> a] OBVIOUS
THEOREM w39 == <<a, b>> \in S \X T => a \in T OBVIOUS
THEOREM w40 == a \in Nat /\ a # 1 => a >= 2 OBVIOUS
THEOREM w41 == a < b => a + 1 <= b OBVIOUS
THEOREM w42 == a + b = b + a OBVIOUS
THEOREM w43 == a \in BOOLEAN => a = TRUE OBVIOUS
THEOREM w44 == (a = b) = TRUE OBVIOUS
THEOREM w45 == S # T => \E i \in S : i \notin T OBVIOUS
THEOREM w46 == IsFiniteSet(S) OBVIOUS
THEOREM w47 == fr[2] = 2 OBVIOUS
THEOREM w48 == Append(<<1>>, 2) = <<2, 1>> OBVIOUS
THEOREM w49 == \A s \in Seq(S) : Len(s) > 0 => Len(Tail(s)) = Len(s) OBVIOUS
THEOREM w50 == \A n \in Nat : (P(0) /\ \A i \in 0..n : P(i) => P(i + 1)) => P(n + 2) OBVIOUS
THEOREM w51 == (IF P(a) THEN 1 ELSE 2) = 1 OBVIOUS
THEOREM w52 == (CASE P(a) -> 1 [] P(b) -> 2) \in {1, 2} OBVIOUS
THEOREM w53 == STRING \in Int OBVIOUS
THEOREM w54 == DOMAIN f = {} OBVIOUS
THEOREM w55 == a \in 1..3 => a \in {1, 2} OBVIOUS
THEOREM w56 == Op(a) = Op(b) => a = b OBVIOUS
THEOREM w57 == \A i \in Int : i % 2 = 0 \/ i % 3 = 1 OBVIOUS
THEOREM w58 == SUBSET S = SUBSET T => S = {} OBVIOUS
THEOREM w59 == 2 ^ 3 = 9 OBVIOUS
THEOREM w60 == UNCHANGED x => UNCHANGED <<x, y>> OBVIOUS
THEOREM w61 == ASSUME x = 1 PROVE x' = 1 OBVIOUS
THEOREM w62 == ASSUME NEW CONSTANT k \in Nat, k > 3 PROVE k > 4 OBVIOUS
THEOREM w63 == ASSUME ASSUME P(a) PROVE P(b) PROVE P(b) OBVIOUS
THEOREM w64 == \A i \in S : P(i)
<1> SUFFICES ASSUME NEW i \in S, i = a PROVE P(i)
  OBVIOUS
<1> QED OBVIOUS
THEOREM w65 == \E i \in S : P(i)
<1>1. PICK i \in S : TRUE OBVIOUS
<1> QED OBVIOUS
THEOREM w66 == (x = 1 ~> y = 1) => [](x = 1 => y = 1) BY PTL
THEOREM w67 == ([]<>(x = 1) /\ []<>(y = 1)) => []<>(x = 1 /\ y = 1) BY PTL
THEOREM w68 == <>[](x = 1) => [](x = 1) BY PTL
====
