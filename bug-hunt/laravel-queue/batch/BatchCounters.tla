---- MODULE BatchCounters ----
\* Model of Illuminate\Bus\Batch::recordSuccessfulJob / recordFailedJob and
\* DatabaseBatchRepository::{decrementPendingJobs, incrementFailedJobs, markAsFinished, cancel}.
\* One program counter per job (a job is handled by one worker at a time).
\* Operator retries (queue:retry / queue:retry-batch) are modelled by Retry.
\* Source: laravel/framework 13.x commit 09afe3a, src/Illuminate/Bus/{Batch,DatabaseBatchRepository,UpdatedBatchJobCounts}.php
EXTENDS Integers, FiniteSets

CONSTANTS Jobs,           \* the jobs of the batch
          MaxRetries,     \* how many times an operator retries one failed job
          AllowFailures,  \* Batch::allowsFailures()
          RetryResults,   \* what a retried run may do: subset of {"ok", "fail"}
          MayFail,        \* jobs whose first run may fail
          MaxCrashes      \* how many times a worker may be killed (SIGKILL, OOM) in the recording steps

VARIABLES pc,            \* pc[j]: where job j is
          willFail,      \* willFail[j]: what the next run of j does ("ok" or "fail")
          retries,       \* retries[j]: operator retries so far
          crashes,       \* number of worker kills so far
          pending,       \* batches.pending_jobs
          failedCnt,     \* batches.failed_jobs
          failedIds,     \* batches.failed_job_ids (as a set)
          finishedAt,    \* finished_at is not null
          cancelledAt,   \* cancelled_at is not null
          cnt,           \* cnt[j]: the UpdatedBatchJobCounts job j holds
          thenCalls, catchCalls, finallyCalls,
          earlyFinally,  \* history: finally ran while a job was queued or running
          earlyThen      \* history: then ran while a job was not done

vars == <<pc, willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt,
          cnt, thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

Unfinished == {j \in Jobs : pc[j] \in {"queued", "handling"}}

TypeOK ==
  /\ pc \in [Jobs -> {"queued", "handling", "okDec", "okFin", "okThen", "okFinally", "okDel", "done",
                      "failInc", "failCancel", "failCatch", "failFinally", "failed"}]
  /\ pending \in Int /\ failedCnt \in Nat

Init ==
  /\ pc = [j \in Jobs |-> "queued"]
  /\ willFail \in [Jobs -> {"ok", "fail"}]
  /\ \A j \in Jobs : j \notin MayFail => willFail[j] = "ok"
  /\ retries = [j \in Jobs |-> 0]
  /\ crashes = 0
  /\ pending = Cardinality(Jobs)          \* Batch::add -> incrementTotalJobs
  /\ failedCnt = 0
  /\ failedIds = {}
  /\ finishedAt = FALSE
  /\ cancelledAt = FALSE
  /\ cnt = [j \in Jobs |-> [p |-> 0, f |-> 0]]
  /\ thenCalls = 0 /\ catchCalls = 0 /\ finallyCalls = 0
  /\ earlyFinally = FALSE /\ earlyThen = FALSE

\* Worker pops j and runs the handler (CallQueuedHandler::call, line 84).
Start(j) ==
  /\ pc[j] = "queued"
  /\ pc' = [pc EXCEPT ![j] = "handling"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

\* Handler returns (call(): lines 93-96) -> ensureSuccessfulBatchJobIsRecorded
HandlerOk(j) ==
  /\ pc[j] = "handling" /\ willFail[j] = "ok"
  /\ pc' = [pc EXCEPT ![j] = "okDec"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

\* Handler throws and attempts are exhausted -> Job::fail -> CallQueuedHandler::failed (line 424)
HandlerFail(j) ==
  /\ pc[j] = "handling" /\ willFail[j] = "fail"
  /\ pc' = [pc EXCEPT ![j] = "failInc"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

\* ---- success path: Batch::recordSuccessfulJob (Batch.php:242)
\* DatabaseBatchRepository::decrementPendingJobs, lines 130-144 (one transaction with lockForUpdate)
OkDec(j) ==
  /\ pc[j] = "okDec"
  /\ pending' = pending - 1
  /\ failedIds' = failedIds \ {j}                 \* array_diff(failed_job_ids, [$jobId]); failed_jobs unchanged
  /\ cnt' = [cnt EXCEPT ![j] = [p |-> pending - 1, f |-> failedCnt]]
  /\ pc' = [pc EXCEPT ![j] = "okFin"]
  /\ UNCHANGED <<willFail, retries, crashes, failedCnt, finishedAt, cancelledAt, thenCalls, catchCalls,
                 finallyCalls, earlyFinally, earlyThen>>

\* Batch.php:258-259: if pendingJobs === 0 -> markAsFinished
OkFin(j) ==
  /\ pc[j] = "okFin"
  /\ finishedAt' = (finishedAt \/ cnt[j].p = 0)
  /\ pc' = [pc EXCEPT ![j] = "okThen"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, cancelledAt, cnt, thenCalls,
                 catchCalls, finallyCalls, earlyFinally, earlyThen>>

\* Batch.php:268: pendingJobs === 0 && hasThenCallbacks -> invokeCallbacks('then')
OkThen(j) ==
  /\ pc[j] = "okThen"
  /\ IF cnt[j].p = 0
       THEN /\ thenCalls' = thenCalls + 1
            /\ earlyThen' = (earlyThen \/ \E k \in Jobs : pc[k] \notin {"done", "okDec", "okFin", "okThen", "okFinally", "okDel"})
       ELSE UNCHANGED <<thenCalls, earlyThen>>
  /\ pc' = [pc EXCEPT ![j] = "okFinally"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 catchCalls, finallyCalls, earlyFinally>>

\* Batch.php:272: allJobsHaveRanExactlyOnce() (= pending - failed === 0) && hasFinallyCallbacks -> finally
OkFinally(j) ==
  /\ pc[j] = "okFinally"
  /\ IF cnt[j].p - cnt[j].f = 0
       THEN /\ finallyCalls' = finallyCalls + 1
            /\ earlyFinally' = (earlyFinally \/ Unfinished # {})
       ELSE UNCHANGED <<finallyCalls, earlyFinally>>
  /\ pc' = [pc EXCEPT ![j] = "done"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, earlyThen>>

\* ---- failure path: Batch::recordFailedJob (Batch.php:355)
\* DatabaseBatchRepository::incrementFailedJobs, lines 151-165
FailInc(j) ==
  /\ pc[j] = "failInc"
  /\ failedCnt' = failedCnt + 1                    \* unconditional, even if $jobId is already in failed_job_ids
  /\ failedIds' = failedIds \cup {j}               \* array_unique(array_merge(..))
  /\ cnt' = [cnt EXCEPT ![j] = [p |-> pending, f |-> failedCnt + 1]]
  /\ pc' = [pc EXCEPT ![j] = "failCancel"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, finishedAt, cancelledAt, thenCalls, catchCalls,
                 finallyCalls, earlyFinally, earlyThen>>

\* Batch.php:367: failedJobs === 1 && !allowsFailures -> cancel()  (cancelled_at and finished_at)
FailCancel(j) ==
  /\ pc[j] = "failCancel"
  /\ IF cnt[j].f = 1 /\ ~AllowFailures
       THEN /\ cancelledAt' = TRUE /\ finishedAt' = TRUE
       ELSE UNCHANGED <<cancelledAt, finishedAt>>
  /\ pc' = [pc EXCEPT ![j] = "failCatch"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, cnt, thenCalls, catchCalls,
                 finallyCalls, earlyFinally, earlyThen>>

\* Batch.php:381: failedJobs === 1 && hasCatchCallbacks -> catch
FailCatch(j) ==
  /\ pc[j] = "failCatch"
  /\ catchCalls' = IF cnt[j].f = 1 THEN catchCalls + 1 ELSE catchCalls
  /\ pc' = [pc EXCEPT ![j] = "failFinally"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, finallyCalls, earlyFinally, earlyThen>>

\* Batch.php:385
FailFinally(j) ==
  /\ pc[j] = "failFinally"
  /\ IF cnt[j].p - cnt[j].f = 0
       THEN /\ finallyCalls' = finallyCalls + 1
            /\ earlyFinally' = (earlyFinally \/ Unfinished # {})
       ELSE UNCHANGED <<finallyCalls, earlyFinally>>
  /\ pc' = [pc EXCEPT ![j] = "failed"]
  /\ UNCHANGED <<willFail, retries, crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, earlyThen>>

\* Job::delete() after recording (CallQueuedHandler.php:98-100)
OkDel(j) == FALSE   \* folded into OkFinally for this model

\* Operator: queue:retry / queue:retry-batch of a permanently failed job (RetryBatchCommand.php:57-62).
\* The retried run may succeed or fail again.
Retry(j) ==
  /\ pc[j] = "failed" /\ retries[j] < MaxRetries
  /\ pc' = [pc EXCEPT ![j] = "queued"]
  /\ retries' = [retries EXCEPT ![j] = @ + 1]
  /\ \E r \in RetryResults : willFail' = [willFail EXCEPT ![j] = r]
  /\ UNCHANGED <<crashes, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt, thenCalls, catchCalls,
                 finallyCalls, earlyFinally, earlyThen>>

\* The worker process is killed while recording the outcome of j.
\* Success path: Job::delete() (CallQueuedHandler.php:98) has not run yet, the job stays reserved and is
\* delivered again after retry_after: the handler runs again.
\* Failure path: Job::fail() already ran $this->delete() (Job.php:219) before $this->failed() (Job.php:221): the
\* job is gone and the rest of the recording is lost.
CrashOk(j) ==
  /\ crashes < MaxCrashes
  /\ pc[j] \in {"okDec", "okFin", "okThen", "okFinally"}
  /\ crashes' = crashes + 1
  /\ pc' = [pc EXCEPT ![j] = "queued"]
  /\ UNCHANGED <<willFail, retries, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

CrashFail(j) ==
  /\ crashes < MaxCrashes
  /\ pc[j] \in {"failInc", "failCancel", "failCatch", "failFinally"}
  /\ crashes' = crashes + 1
  /\ pc' = [pc EXCEPT ![j] = "failed"]          \* deleted from the queue, but the rest of failed() never ran
  /\ UNCHANGED <<willFail, retries, pending, failedCnt, failedIds, finishedAt, cancelledAt, cnt,
                 thenCalls, catchCalls, finallyCalls, earlyFinally, earlyThen>>

Next == \E j \in Jobs : CrashOk(j) \/ CrashFail(j) \/ Start(j) \/ HandlerOk(j) \/ HandlerFail(j) \/ OkDec(j) \/ OkFin(j) \/ OkThen(j)
                        \/ OkFinally(j) \/ FailInc(j) \/ FailCancel(j) \/ FailCatch(j)
                        \/ FailFinally(j) \/ Retry(j)

Spec == Init /\ [][Next]_vars

\* ---- properties
\* Source (PendingBatch::finally docblock, "Add a callback to be executed after the batch has finished executing")
NoEarlyFinally == ~earlyFinally
\* Source (PendingBatch::then: "after all jobs in the batch have completed successfully")
NoEarlyThen == ~earlyThen
FinallyAtMostOnce == finallyCalls <= 1
ThenAtMostOnce == thenCalls <= 1

\* Every job settled (done or failed), nobody is working: finally must have run at least once.
Settled == \A j \in Jobs : pc[j] \in {"done", "failed"}
FinallyNotMissed == Settled => finallyCalls >= 1
\* The counters should be consistent with the failed ids and the job states.
FailedCountMatchesIds == failedCnt = Cardinality(failedIds)
====
