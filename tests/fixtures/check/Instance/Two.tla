---- MODULE Two ----
EXTENDS Naturals
CONSTANT Last
VARIABLES a, b
One == INSTANCE One WITH total <- a + b
Next == (a > 0 /\ a' = a - 1 /\ b' = b) \/ (b > 1 /\ b' = b - 1 /\ a' = a)
Spec == a = 1 /\ b = Last /\ [][Next]_<<a, b>> /\ WF_<<a, b>>(Next)
Refines == One!Spec
Empties == One!Empty
====
