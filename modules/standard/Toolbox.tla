------------------------------ MODULE Toolbox -------------------------------
(* The names that a trace exploration specification uses (-generateSpecTE). *)
(* Its configuration replaces _TETrace by the states of the trace.         *)
LOCAL INSTANCE Naturals
LOCAL INSTANCE Sequences
LOCAL INSTANCE TLC

_TETrace == <<>>

_TEPosition ==
    CASE TLCGet("level") = 0 -> 1
      [] TLCGet("level") > Len(_TETrace) -> Len(_TETrace)
      [] OTHER -> TLCGet("level")
=============================================================================
