---- MODULE Random ----
EXTENDS Naturals, TLC
VARIABLES x, y
vars == <<x, y>>
Limit == 40 + RandomElement(0..20)
Init == x \in 0..5 /\ y = 0
Jump(n) == x' = x + n
Next == /\ x < Limit
        /\ Jump(RandomElement(1..9))
        /\ y' \in {y, RandomElement(0..9)}
Spec == Init /\ [][Next]_vars
Below == x < Limit
====
