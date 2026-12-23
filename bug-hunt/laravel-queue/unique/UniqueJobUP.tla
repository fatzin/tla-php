---- MODULE UniqueJobUP ----
\* Lifecycle of a ShouldBeUnique / ShouldBeUniqueUntilProcessing job instance and its cache lock.
\* (UniqueJob.tla plus: a middleware that may release the job, and the UntilProcessing variant.)
\*   Queue/CallQueuedHandler.php:129-159  dispatchThroughMiddleware: then() releases an UntilProcessing lock when the
\*                                       job passes the middleware (uniqueJobLockShouldBeReleased, lines 232-238)
\*   Queue/CallQueuedHandler.php:416-418  failed(): `if (! commandShouldBeUniqueUntilProcessing) release`
\* Sources (laravel/framework 13.x, commit 09afe3a):
\*   Foundation/Bus/PendingDispatch.php:204-224  shouldDispatch -> UniqueLock::acquire
\*   Bus/UniqueLock.php:37-86                    acquire / release (owner token, else forceRelease)
\*   Queue/CallQueuedHandler.php:67-101          call(): release the lock after the handler, then delete
\*   Queue/CallQueuedHandler.php:321-365         handleModelNotFound + ensureUniqueJobLockIsReleasedViaContext
\*   Queue/CallQueuedHandler.php:402-430         failed(): getCommand() BEFORE ensureUniqueJobLockIsReleased()
\*   Queue/Jobs/Job.php:184-227                  fail(): delete() THEN failed()
\*   Queue/Worker.php:613-662, 673-712, 726-743  process / handleJobException / "already exceeds max attempts"
EXTENDS Integers, FiniteSets

CONSTANTS Insts,          \* job instances (messages), numbered 1..N; the number is also its lock owner token
          Tries,          \* $tries
          UniqueFor,      \* TRUE: the lock has a TTL and may expire at any time (uniqueFor > 0); FALSE: uniqueFor = 0
          OwnerlessOK,    \* TRUE: an instance may be queued without having acquired the lock (Bus::batch, Bus::dispatch)
          MaxCrashes,     \* how many worker kills (SIGKILL, OOM, deploy)
          UntilProcessing,\* TRUE: ShouldBeUniqueUntilProcessing
          MwMayRelease,   \* TRUE: a job middleware (WithoutOverlapping, RateLimited, ...) may release() the job instead of running it
          ModelMayVanish  \* TRUE: a model serialized in the job may be deleted at any time (SerializesModels)

VARIABLES lock,     \* 0 = free, otherwise the owner token that holds the lock
          inst,     \* "fresh" | "queued" | "reserved" | "gone"
          own,      \* own[i]: owner token stored in the job (0 = none: "uniqueLockOwner" is "")
          pc,       \* where the worker handling i is
          attempts, \* attempts[i]
          crashes, modelGone

vars == <<lock, inst, own, pc, attempts, crashes, modelGone>>

\* an instance that still needs the lock: queued, or being processed before the lock is released
Live(i) == \/ inst[i] = "queued"
           \/ inst[i] = "reserved" /\ pc[i] \in {"unserialize", "mw", "run", "relOk", "failDelete"}
           \/ pc[i] = "failedHook"

\* CallQueuedHandler.php:89-90 ensureUniqueJobLockIsReleased -> UniqueLock::release:
\*   owner token -> restoreLock($key, $owner)->release() (only if the lock is still ours)
\*   no token    -> lock($key)->forceRelease()
ReleaseLock(i) == IF own[i] = 0 THEN 0 ELSE IF lock = own[i] THEN 0 ELSE lock

Init == /\ lock = 0
        /\ inst = [i \in Insts |-> "fresh"]
        /\ own = [i \in Insts |-> 0]
        /\ pc = [i \in Insts |-> "none"]
        /\ attempts = [i \in Insts |-> 0]
        /\ crashes = 0
        /\ modelGone = FALSE

\* PendingDispatch::shouldDispatch: UniqueLock::acquire (lock->get()); on failure the job is not dispatched
Dispatch(i) ==
  /\ inst[i] = "fresh"
  /\ IF lock = 0
        THEN /\ lock' = i /\ own' = [own EXCEPT ![i] = i] /\ inst' = [inst EXCEPT ![i] = "queued"]
        ELSE /\ UNCHANGED <<lock, own>> /\ inst' = [inst EXCEPT ![i] = "gone"]   \* UniqueJobSkipped
  /\ UNCHANGED <<pc, attempts, crashes, modelGone>>

\* Bus::batch([...]) -> Batch::add -> Queue::bulk: no lock is taken, uniqueLockOwner stays ''
DispatchOwnerless(i) ==
  /\ OwnerlessOK
  /\ inst[i] = "fresh"
  /\ inst' = [inst EXCEPT ![i] = "queued"]
  /\ UNCHANGED <<lock, own, pc, attempts, crashes, modelGone>>

\* Queue::pop: attempts + 1.  Worker::process, Worker.php:621: markJobAsFailedIfAlreadyExceedsMaxAttempts
\* runs BEFORE the job is fired (the command is not unserialized yet).
Pop(i) ==
  /\ inst[i] = "queued"
  /\ attempts' = [attempts EXCEPT ![i] = @ + 1]
  /\ inst' = [inst EXCEPT ![i] = "reserved"]
  /\ pc' = [pc EXCEPT ![i] = IF attempts[i] + 1 > Tries THEN "failDelete" ELSE "unserialize"]
  /\ UNCHANGED <<lock, own, crashes, modelGone>>

\* CallQueuedHandler::call line 70: getCommand(); ModelNotFoundException -> handleModelNotFound
Unserialize(i) ==
  /\ pc[i] = "unserialize"
  /\ IF modelGone
        THEN \* handleModelNotFound (line 323): ensureUniqueJobLockIsReleasedViaContext (owner token -> restoreLock()->release,
             \* none -> forceRelease), then $job->fail($e)
             /\ lock' = IF own[i] = 0 THEN 0 ELSE IF lock = own[i] THEN 0 ELSE lock
             /\ pc' = [pc EXCEPT ![i] = "failDelete"]
        ELSE /\ pc' = [pc EXCEPT ![i] = "mw"] /\ UNCHANGED lock
  /\ UNCHANGED <<inst, own, attempts, crashes, modelGone>>

\* the job passes the middleware: an UntilProcessing lock is released now (CallQueuedHandler.php:144-149)
MwPass(i) ==
  /\ pc[i] = "mw"
  /\ lock' = IF UntilProcessing /\ (attempts[i] <= 1 \/ own[i] # 0) THEN ReleaseLock(i) ELSE lock
  /\ pc' = [pc EXCEPT ![i] = "run"]
  /\ UNCHANGED <<inst, own, attempts, crashes, modelGone>>

\* the middleware releases the job: lock kept (finally-closure, line 140, checks isReleased())
MwRelease(i) ==
  /\ MwMayRelease
  /\ pc[i] = "mw"
  /\ inst' = [inst EXCEPT ![i] = "queued"] /\ pc' = [pc EXCEPT ![i] = "none"]
  /\ UNCHANGED <<lock, own, attempts, crashes, modelGone>>

\* The handler runs: it returns, or it throws
RunOk(i) ==
  /\ pc[i] = "run"
  /\ pc' = [pc EXCEPT ![i] = "relOk"]
  /\ UNCHANGED <<lock, inst, own, attempts, crashes, modelGone>>

RunThrow(i) ==
  /\ pc[i] = "run"
  \* Worker::handleJobException: attempts >= maxTries -> fail(); otherwise release() with the lock kept
  /\ IF attempts[i] >= Tries
        THEN /\ pc' = [pc EXCEPT ![i] = "failDelete"] /\ UNCHANGED inst
        ELSE /\ pc' = [pc EXCEPT ![i] = "none"] /\ inst' = [inst EXCEPT ![i] = "queued"]
  /\ UNCHANGED <<lock, own, attempts, crashes, modelGone>>


RelOk(i) ==
  /\ pc[i] = "relOk"
  /\ lock' = IF UntilProcessing THEN lock ELSE ReleaseLock(i)
  /\ pc' = [pc EXCEPT ![i] = "delete"]
  /\ UNCHANGED <<inst, own, attempts, crashes, modelGone>>

\* CallQueuedHandler.php:98-100 $job->delete()
Delete(i) ==
  /\ pc[i] = "delete"
  /\ inst' = [inst EXCEPT ![i] = "gone"] /\ pc' = [pc EXCEPT ![i] = "none"]
  /\ UNCHANGED <<lock, own, attempts, crashes, modelGone>>

\* Job::fail, Job.php:219: $this->delete() ... then (221) $this->failed($e)
FailDelete(i) ==
  /\ pc[i] = "failDelete"
  /\ inst' = [inst EXCEPT ![i] = "gone"] /\ pc' = [pc EXCEPT ![i] = "failedHook"]
  /\ UNCHANGED <<lock, own, attempts, crashes, modelGone>>

\* CallQueuedHandler::failed: line 405 getCommand() throws ModelNotFoundException (the unique lock is not
\* released on that path, lines 406-410); otherwise line 416-418 releases the lock.
FailedHook(i) ==
  /\ pc[i] = "failedHook"
  /\ IF UntilProcessing \/ modelGone
        THEN UNCHANGED lock
        ELSE lock' = ReleaseLock(i)
  /\ pc' = [pc EXCEPT ![i] = "none"]
  /\ UNCHANGED <<inst, own, attempts, crashes, modelGone>>

\* The worker is killed. A reserved job is delivered again after retry_after (DatabaseQueue::isReservedButExpired).
Crash(i) ==
  /\ crashes < MaxCrashes
  /\ pc[i] \in {"unserialize", "mw", "run", "relOk", "delete", "failDelete", "failedHook"}
  /\ crashes' = crashes + 1
  /\ IF inst[i] = "reserved"
        THEN inst' = [inst EXCEPT ![i] = "queued"]   \* redelivered
        ELSE UNCHANGED inst
  /\ pc' = [pc EXCEPT ![i] = "none"]
  /\ UNCHANGED <<lock, own, attempts, modelGone>>

\* The lock's TTL (uniqueFor) elapses
Expire ==
  /\ UniqueFor /\ lock # 0
  /\ lock' = 0
  /\ UNCHANGED <<inst, own, pc, attempts, crashes, modelGone>>

\* Somebody deletes the model
VanishModel ==
  /\ ModelMayVanish /\ ~modelGone
  /\ modelGone' = TRUE
  /\ UNCHANGED <<lock, inst, own, pc, attempts, crashes>>

Next == \/ \E i \in Insts : Dispatch(i) \/ DispatchOwnerless(i) \/ Pop(i) \/ Unserialize(i) \/ MwPass(i) \/ MwRelease(i) \/ RunOk(i)
                            \/ RunThrow(i) \/ RelOk(i) \/ Delete(i) \/ FailDelete(i) \/ FailedHook(i) \/ Crash(i)
        \/ Expire \/ VanishModel

Spec == Init /\ [][Next]_vars

TypeOK == /\ lock \in 0..Cardinality(Insts)
          /\ inst \in [Insts -> {"fresh", "queued", "reserved", "gone"}]

\* Documentation (Laravel docs, "Unique Jobs"): "the job ... will not be dispatched while another instance is queued
\* or processing"; the lock is released "after the job has finished processing or has failed all of its retry attempts".
\* (a) the lock is not held when nothing it protects exists (no stuck lock)
NoStuckLock == lock # 0 => \E i \in Insts : own[i] = lock /\ (Live(i) \/ pc[i] = "delete")
LockHeldWhileLiveUP == \A i \in Insts : (own[i] # 0 /\ inst[i] = "queued") => lock = own[i]
\* (b) while an instance that acquired the lock is alive, the lock is still held by it
LockHeldWhileLive == \A i \in Insts : (own[i] # 0 /\ Live(i)) => lock = own[i]\* ---- sanity: these claim that interesting things never happen; each must be violated
N_Finish == \A i \in Insts : inst[i] # "gone" \/ pc[i] # "none" \/ attempts[i] = 0 \/ lock # 0
N_Skip   == \A i \in Insts : ~(inst[i] = "gone" /\ attempts[i] = 0)
N_Retry  == \A i \in Insts : attempts[i] < 2
N_FailHook == \A i \in Insts : pc[i] # "failedHook"
N_Redeliver == \A i \in Insts : ~(attempts[i] = 1 /\ inst[i] = "queued" /\ crashes > 0)
====
