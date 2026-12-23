---- MODULE Cell ----
EXTENDS Naturals
CONSTANT Max
VARIABLE cell
Fill(n) == cell < Max /\ cell' = cell + n
Clear == cell = Max /\ cell' = 0
====
