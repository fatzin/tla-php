---- MODULE Parallel ----
EXTENDS Naturals, TLC
CONSTANT Mode
VARIABLES x, y
Init == x \in 0..299 /\ y = 0
Step == /\ y < 6
        /\ y' = y + 1
        /\ x' \in {x, (x * 7 + 3) % 300}
        /\ (Mode = "assert") => Assert(~(x = 151 /\ y = 4), "boom")
Broken == Mode = "incomplete" /\ x = 222 /\ y = 3 /\ x' = 0
Next == Step \/ Broken
Inv == (Mode = "inv") => ~(x = 150 /\ y = 4)
Prop == [][(Mode = "prop") => ~(x' = 77 /\ y' = 5)]_<<x, y>>
Constr == (Mode = "constraint") => x < 250
====
