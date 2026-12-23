---- MODULE Grid ----
\* Enough states at a time for several workers.
EXTENDS Integers
VARIABLES x, y, z
Init == x = 0 /\ y = 0 /\ z = 0
Next == \/ x < 12 /\ x' = x + 1 /\ y' = y /\ z' = z
        \/ y < 12 /\ y' = y + 1 /\ x' = x /\ z' = z
        \/ z < 12 /\ z' = z + 1 /\ x' = x /\ y' = y
Small == x + y + z < 34
====
