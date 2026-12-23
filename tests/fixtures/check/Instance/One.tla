---- MODULE One ----
EXTENDS Naturals
VARIABLE total
Take == total > 0 /\ total' \in 0..(total - 1)
Spec == total \in Nat /\ [][Take]_total /\ WF_total(Take)
Empty == <>(total = 0)
====
