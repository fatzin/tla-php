---- MODULE Main ----
EXTENDS Helper, Sequences, FiniteSets, TLC
CONSTANTS N, Procs, Combine(_, _)
VARIABLES x, box

ASSUME NIsSmall == N \in 1..10

Quad(n) == Double(Double(n))
fact[n \in Nat] == IF n = 0 THEN 1 ELSE n * fact[n - 1]

C == INSTANCE Channel WITH Data <- 0..N, chan <- box
Ch(d) == INSTANCE Channel WITH Data <- d, chan <- box

Init == x = 0 /\ box = 1
Next == x' = x + 1 /\ UNCHANGED box
Spec == Init /\ [][Next]_<<x, box>>
Combined == Combine(N, 1)
MyPlus(a, b) == a + b
====
