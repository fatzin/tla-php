---- MODULE BatchAdd ----
\* Batch::add() racing with the end of the batch.
\* Sources (laravel/framework 13.x, commit 09afe3a):
\*   Bus/Batch.php:158-201                add(): repository->transaction(incrementTotalJobs + bulk push)
\*   Bus/DatabaseBatchRepository.php:116-123  incrementTotalJobs: total+n, pending+n, finished_at = NULL (one UPDATE)
\*   Bus/DatabaseBatchRepository.php:130-144  decrementPendingJobs (transaction, lockForUpdate)
\*   Bus/DatabaseBatchRepository.php:190-195  markAsFinished: a separate UPDATE
\*   Bus/Batch.php:258-270                    if pending === 0: markAsFinished, ..., then callbacks
\* Jobs: 1 = the batch's first job, 2 = a job added later.
EXTENDS Integers

CONSTANT AddFromInsideJob   \* TRUE: add() is only called while job 1 is running (what the docs allow)

VARIABLES pending, finishedAt, pc1, pc2, added, thenCalls, cnt1, cnt2

vars == <<pending, finishedAt, pc1, pc2, added, thenCalls, cnt1, cnt2>>

Init == /\ pending = 1 /\ finishedAt = FALSE
        /\ pc1 = "handling" /\ pc2 = "none" /\ added = FALSE
        /\ thenCalls = 0 /\ cnt1 = -9 /\ cnt2 = -9

\* Batch::add(): UPDATE (total, pending + 1, finished_at = NULL), then the job is queued (same transaction)
Add ==
  /\ ~added
  /\ (AddFromInsideJob => pc1 = "handling")
  /\ pending' = pending + 1 /\ finishedAt' = FALSE
  /\ added' = TRUE /\ pc2' = "handling"
  /\ UNCHANGED <<pc1, thenCalls, cnt1, cnt2>>

\* job 1 / job 2 finish: decrementPendingJobs (atomic), markAsFinished, then callbacks
Dec1 == /\ pc1 = "handling" /\ pending' = pending - 1 /\ cnt1' = pending - 1 /\ pc1' = "fin"
        /\ UNCHANGED <<finishedAt, pc2, added, thenCalls, cnt2>>
Fin1 == /\ pc1 = "fin" /\ finishedAt' = (finishedAt \/ cnt1 = 0) /\ pc1' = "then"
        /\ UNCHANGED <<pending, pc2, added, thenCalls, cnt1, cnt2>>
Then1 == /\ pc1 = "then" /\ thenCalls' = (IF cnt1 = 0 THEN thenCalls + 1 ELSE thenCalls) /\ pc1' = "done"
         /\ UNCHANGED <<pending, finishedAt, pc2, added, cnt1, cnt2>>
Dec2 == /\ pc2 = "handling" /\ pending' = pending - 1 /\ cnt2' = pending - 1 /\ pc2' = "fin"
        /\ UNCHANGED <<finishedAt, pc1, added, thenCalls, cnt1>>
Fin2 == /\ pc2 = "fin" /\ finishedAt' = (finishedAt \/ cnt2 = 0) /\ pc2' = "then"
        /\ UNCHANGED <<pending, pc1, added, thenCalls, cnt1, cnt2>>
Then2 == /\ pc2 = "then" /\ thenCalls' = (IF cnt2 = 0 THEN thenCalls + 1 ELSE thenCalls) /\ pc2' = "done"
         /\ UNCHANGED <<pending, finishedAt, pc1, added, cnt1, cnt2>>

Next == Add \/ Dec1 \/ Fin1 \/ Then1 \/ Dec2 \/ Fin2 \/ Then2
Spec == Init /\ [][Next]_vars

\* Batch::finished() must not be true while jobs are pending; "then" is a once-only success callback
FinishedMeansNothingPending == finishedAt => pending <= 0
ThenAtMostOnce == thenCalls <= 1
\* then must not run while a job is still to run
ThenNotEarly == (thenCalls > 0) => (pc1 \in {"fin", "then", "done"} /\ pc2 \in {"none", "fin", "then", "done"})
\* sanity: must be violated
N_Added == ~added
N_Then == thenCalls = 0
====
