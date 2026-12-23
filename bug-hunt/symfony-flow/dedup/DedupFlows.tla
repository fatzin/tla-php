------------------------------ MODULE DedupFlows ------------------------------
(***************************************************************************)
(* One deduplication key (DeduplicateStamp, Messenger).  A message with     *)
(* that key is dispatched up to MaxDispatch times; each dispatch has an id. *)
(* The lock is an owner token: lock = 0 (free) or the id of the dispatch    *)
(* that acquired it (a Key keeps the token of the lock it acquired,         *)
(* DeduplicateMiddleware.php:38).  Release by id only frees a lock held by  *)
(* that id (token compare in the lock stores).  No TTL expiry and no crash  *)
(* is modelled: every violation found is a flaw of the LOGIC, not of time.  *)
(*                                                                         *)
(* Source files (symfony 8.3, ceef123b), all under src/Symfony/Component/   *)
(* Messenger:                                                               *)
(*   DM  = Middleware/DeduplicateMiddleware.php                             *)
(*   SM  = Middleware/SendMessageMiddleware.php                             *)
(*   BC  = Transport/Sender/BatchCollector.php, BatchDispatcher.php         *)
(*   OS  = Transport/Sender/OutboxSender.php                                *)
(*   RL  = EventListener/ReleaseDeduplicationLockOnFailureListener.php      *)
(*   RT  = EventListener/SendFailedMessageForRetryListener.php              *)
(***************************************************************************)
EXTENDS Naturals, FiniteSets

CONSTANTS MaxDispatch,   \* number of dispatches of the same key
          Mode,          \* "direct" | "batch" | "outbox": how SendMessageMiddleware sends
          OnlyInQueue,   \* DeduplicateStamp::onlyDeduplicateInQueue()
          MaxRetry,      \* retries allowed by the retry strategy
          FixBatch,      \* proposed fix: BatchCollector gives the lock back of the messages it did not send
          FixRelay       \* proposed fix: the relay of an outbox does not release the lock (the consumer of the target does)

Ids == 1..MaxDispatch

VARIABLES
  lock,        \* 0 or the id of the dispatch that holds the lock
  dispatches,  \* number of dispatch() calls so far
  D,           \* ids deferred in the BatchCollector (BC: defer)
  T,           \* ids written to the outbox inside a still open DB transaction
  O,           \* ids committed in the outbox table, waiting for the relay worker
  Q,           \* ids in the target queue, waiting for the consumer worker
  F,           \* ids sent to the failure transport
  handled,     \* ids handled with success
  retries,     \* retries done for each id
  lostDispatch \* a dispatch was silently dropped by DM:43-45 while NO copy exists

vars == <<lock, dispatches, D, T, O, Q, F, handled, retries, lostDispatch>>

Copies == D \cup T \cup O \cup Q

Init == /\ lock = 0 /\ dispatches = 0
        /\ D = {} /\ T = {} /\ O = {} /\ Q = {} /\ F = {} /\ handled = {}
        /\ retries = [i \in Ids |-> 0]
        /\ lostDispatch = FALSE

\* DM:37-45 (not received: acquire), DM:50-51 next middleware, SM sends.
Dispatch ==
  /\ dispatches < MaxDispatch
  /\ LET id == dispatches + 1 IN
     /\ dispatches' = id
     /\ IF lock /= 0
        THEN \* DM:43-45  `if (!$lock->acquire()) return $envelope;`  silent drop
             /\ lostDispatch' = (lostDispatch \/ lock \notin Copies)
             /\ UNCHANGED <<lock, D, T, O, Q, F, handled, retries>>
        ELSE /\ UNCHANGED <<F, handled, retries, lostDispatch, O>>
             /\ \/ /\ Mode = "direct"
                   /\ \/ /\ lock' = id /\ Q' = Q \cup {id} /\ UNCHANGED <<D, T>>
                         \* DM:52-60 the send throws: the lock is released, rethrown
                      \/ /\ lock' = 0 /\ UNCHANGED <<D, T, Q>>
                \/ /\ Mode = "batch"      \* SM `BatchStamp::defer()` returns true, nothing sent yet
                   /\ lock' = id /\ D' = D \cup {id} /\ UNCHANGED <<T, Q>>
                \/ /\ Mode = "outbox"     \* OS:send -> outbox->send() inside the transaction of the caller
                   /\ lock' = id /\ T' = T \cup {id} /\ UNCHANGED <<D, Q>>

\* BC:flush -> sender->sendBatch(); no middleware is involved any more.
FlushOk ==
  /\ Mode = "batch" /\ D /= {}
  /\ Q' = Q \cup D /\ D' = {}
  /\ UNCHANGED <<lock, dispatches, T, O, F, handled, retries, lostDispatch>>
\* BC:flush throws BatchSendFailedException (transport down) -- nothing sent, DM is not told.
FlushFails ==
  /\ Mode = "batch" /\ D /= {}
  /\ D' = {}
  /\ lock' = IF FixBatch /\ lock \in D THEN 0 ELSE lock
  /\ UNCHANGED <<dispatches, T, O, Q, F, handled, retries, lostDispatch>>
\* BatchDispatcher::run(): the callback throws; "none of the messages is sent" (BatchDispatcher.php:35, 68-73).
BatchCallbackThrows ==
  /\ Mode = "batch" /\ D /= {}
  /\ D' = {}
  /\ lock' = IF FixBatch /\ lock \in D THEN 0 ELSE lock
  /\ UNCHANGED <<dispatches, T, O, Q, F, handled, retries, lostDispatch>>

\* the application transaction that wrote to the outbox commits / rolls back
Commit ==
  /\ Mode = "outbox" /\ T /= {}
  /\ O' = O \cup T /\ T' = {}
  /\ UNCHANGED <<lock, dispatches, D, Q, F, handled, retries, lostDispatch>>
Rollback ==
  /\ Mode = "outbox" /\ T /= {}
  /\ T' = {}
  /\ UNCHANGED <<lock, dispatches, D, O, Q, F, handled, retries, lostDispatch>>

\* Relay worker: the outbox message is received (ReceivedStamp), DM:34, goes through DM, then SM forwards
\* it to the target (SM getOutboxSenders branch) and returns; DM:67-69 then sees a ReceivedStamp.
Relay ==
  /\ Mode = "outbox" /\ O /= {}
  /\ \E i \in O :
       /\ O' = O \ {i} /\ Q' = Q \cup {i}
       /\ lock' = IF lock = i /\ ~FixRelay THEN 0 ELSE lock      \* DM:46-48 (onlyInQueue) or DM:67-69: release(Key of i)
  /\ UNCHANGED <<dispatches, D, T, F, handled, retries, lostDispatch>>

\* Consumer worker: message received from the target queue, handled, DM:67-69 releases (or DM:46-48 before handling)
Consume ==
  /\ Q /= {}
  /\ \E i \in Q :
       \/ \* handled with success
          /\ handled' = handled \cup {i} /\ Q' = Q \ {i}
          /\ lock' = IF lock = i THEN 0 ELSE lock
          /\ UNCHANGED <<F, retries>>
       \/ \* handler throws, the retry strategy says "retry": RT:60-73 sends the message again (it stays in Q);
          \* DM keeps the lock (DM:52-60: $lock is null for a received message), unless onlyInQueue released it at DM:46-48
          /\ retries[i] < MaxRetry
          /\ retries' = [retries EXCEPT ![i] = @ + 1]
          /\ lock' = IF OnlyInQueue /\ lock = i THEN 0 ELSE lock
          /\ UNCHANGED <<F, handled, Q>>
       \/ \* handler throws, no retry: RL:47-59 releases (unless onlyInQueue, already released), then the failure transport
          /\ retries[i] >= MaxRetry
          /\ F' = F \cup {i} /\ Q' = Q \ {i}
          /\ lock' = IF lock = i THEN 0 ELSE lock
          /\ UNCHANGED <<handled, retries>>
  /\ UNCHANGED <<dispatches, D, T, O, lostDispatch>>

Next == \/ Dispatch \/ FlushOk \/ FlushFails \/ BatchCallbackThrows \/ Commit \/ Rollback \/ Relay \/ Consume

Spec == Init /\ [][Next]_vars

TypeOK == /\ lock \in 0..MaxDispatch /\ D \subseteq Ids /\ T \subseteq Ids /\ O \subseteq Ids /\ Q \subseteq Ids

\* "The DeduplicateMiddleware keeps the lock held when a handler throws, so that a message still being retried
\*  cannot be enqueued again" (RL docblock): a held lock must mean that a copy of the message exists.
NoLeakedLock == lock /= 0 => (lock \in Copies)

\* the purpose of the stamp: at most one copy of the key waits in the pipeline
NoDuplicateInFlight == Cardinality(Copies) <= 1

\* a dispatch silently dropped while no copy exists is a message lost
NoSilentLoss == ~lostDispatch

\* ---- liveness (fair worker processes): a held lock is eventually released ----
FairSpec == Spec /\ WF_vars(Consume) /\ WF_vars(FlushOk) /\ WF_vars(Commit) /\ WF_vars(Relay)
LockEventuallyReleased == [](lock /= 0 => <>(lock = 0))

\* ---- sanity: each of these MUST be violated, otherwise the action it guards never happens ----
SanityNeverHandled == handled = {}
SanityNeverFailed == F = {}
SanityNeverRetried == \A i \in Ids : retries[i] = 0
SanityNeverDropped == dispatches = Cardinality(Copies \cup handled \cup F) \* a dispatch always leaves a copy, a result or nothing
==============================================================================
