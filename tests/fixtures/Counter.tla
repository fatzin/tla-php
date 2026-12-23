This text before the header is ignored, as SANY does.

---------------------------- MODULE Counter ----------------------------
EXTENDS Naturals

CONSTANT Limit
VARIABLES count, \* the current value
          done

(* A block comment (* with a nested one *) *)
TypeOK == /\ count \in 0..Limit
          /\ done \in BOOLEAN

Init == /\ count = 0
        /\ done = FALSE

Increment == /\ count < Limit
             /\ count' = count + 1
             /\ UNCHANGED done

Finish == /\ count = Limit
          /\ done' = TRUE
          /\ UNCHANGED count

Next == Increment \/ Finish

vars == <<count, done>>

Spec == Init /\ [][Next]_vars /\ WF_vars(Next)

Terminates == <>done
=============================================================================
Text after the end is ignored too.
