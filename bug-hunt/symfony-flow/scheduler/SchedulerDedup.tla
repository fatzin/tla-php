--------------------------- MODULE SchedulerDedup ---------------------------
(***************************************************************************)
(* One scheduled occurrence (time t0, index 0) redispatched through a       *)
(* scheduler transport (RedispatchStamp + TrustStamp) with a DeduplicateStamp.*)
(* Scheduler worker W: MessageGenerator::getMessages() yields the message   *)
(* (:99-101), the Worker handles it = DeduplicateMiddleware acquires the    *)
(* lock (isRedispatch, DM:35-45) and SendMessageMiddleware sends it to the  *)
(* real queue; only when the Worker asks for the next envelope does the     *)
(* generator resume and run its finally block: Checkpoint::save() (:102-109).*)
(* W can crash at any point and restarts from the saved checkpoint          *)
(* (Checkpoint::acquire :41-72, MessageGenerator::heap :127-169).           *)
(* Consumer C handles from the queue and releases the lock (DM:67-69).      *)
(* No TTL expiry is modelled.                                               *)
(***************************************************************************)
EXTENDS Naturals

CONSTANT MaxCrashes

VARIABLES
  cp,        \* checkpoint saved: the occurrence is "done" for the scheduler
  pcW,       \* "start" (nothing yielded yet) | "yielded" (message handed to the Worker) | "sent" (sent, generator not resumed) | "done"
  lock,      \* the dedup lock is held
  Q,         \* copies in the real queue
  handled,   \* times the occurrence was handled
  crashes

vars == <<cp, pcW, lock, Q, handled, crashes>>

Init == cp = FALSE /\ pcW = "start" /\ lock = FALSE /\ Q = 0 /\ handled = 0 /\ crashes = 0

\* generator yields the occurrence unless the checkpoint already covers it (MessageGenerator.php:76-81)
Yield == /\ pcW = "start" /\ ~cp /\ pcW' = "yielded" /\ UNCHANGED <<cp, lock, Q, handled, crashes>>
\* Worker::handleMessage -> DM: acquire; if the lock is taken the message is dropped (DM:43-45), SM sends (:101-105)
Send  == /\ pcW = "yielded"
         /\ IF lock THEN /\ UNCHANGED <<lock, Q>>
                    ELSE /\ lock' = TRUE /\ Q' = Q + 1
         /\ pcW' = "sent" /\ UNCHANGED <<cp, handled, crashes>>
\* Worker asks for the next envelope: the generator resumes and its finally saves (MessageGenerator.php:102-109)
Save  == /\ pcW = "sent" /\ cp' = TRUE /\ pcW' = "done" /\ UNCHANGED <<lock, Q, handled, crashes>>
\* the consumer
Handle == /\ Q > 0 /\ Q' = Q - 1 /\ handled' = handled + 1 /\ lock' = FALSE /\ UNCHANGED <<cp, pcW, crashes>>
\* kill -9: the scheduler worker loses its memory; it restarts from the checkpoint
Crash == /\ crashes < MaxCrashes /\ pcW \notin {"start", "done"} /\ crashes' = crashes + 1
         /\ pcW' = "start" /\ UNCHANGED <<cp, lock, Q, handled>>

Next == Yield \/ Send \/ Save \/ Handle \/ Crash
Spec == Init /\ [][Next]_vars

\* never lose an occurrence: once the checkpoint says "done", the message is queued or was handled
NoLoss == cp => (Q > 0 \/ handled > 0)
\* the aim of the DeduplicateStamp: a restart does not run the occurrence twice
AtMostOnce == handled <= 1 /\ Q <= 1
==============================================================================
