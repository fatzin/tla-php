------------------------------ MODULE FileLockFixed ------------------------------
(***************************************************************************)
(* Illuminate\Cache\FileLock (extends CacheLock) on Illuminate\Cache\FileStore, *)
(* Laravel 13.x commit 09afe3a.  One lock name = one cache file.             *)
(*                                                                           *)
(* Every action below is ONE system call or one clock read of the real code: *)
(*  add()     FileStore.php:119-148   fopen('c+') | flock(LOCK_EX|LOCK_NB) | read+truncate+write+close *)
(*  get()     FileStore.php:397-437   fopen('rb') | flock(LOCK_SH) + read | unlink if expired *)
(*  forget()  FileStore.php:330-341   exists + unlink (no flock, no check of the content) *)
(*  release() CacheLock.php:53-60     isOwnedByCurrentProcess() = get(); then forget() *)
(*                                                                           *)
(* Property (Lock contract, "atomic locks"): while two processes both hold an *)
(* unexpired lease obtained with add()==true and neither has begun to release, *)
(* that is a violation of mutual exclusion.                                   *)
(***************************************************************************)
EXTENDS Naturals

CONSTANTS Procs,          \* the processes, e.g. {1, 2, 3}
          TTL,            \* seconds given to the lock
          MaxTime,        \* the clock stops here
          MaxInodes,      \* bound on files ever created
          GetUnlinks,     \* TRUE as in FileStore.php:417-421 (get() deletes an expired or empty file)
          ReleaseAtomic,  \* FALSE as in CacheLock.php:53-60 (check, then forget, as two calls)
          OpenLockAtomic, \* FALSE as in FileStore.php:123-126 (fopen 'c+' and flock are two calls); TRUE only to isolate other races
          RecheckExpired, \* TRUE: get() deletes only under LOCK_EX, after reading the content and the inode again
          RecheckInode,   \* TRUE: add() starts again when the path no longer names the file that it locked
          FastSyscalls    \* TRUE: the clock cannot tick in the middle of add()/get()/release() (a call takes
                         \* microseconds, a tick is a second); FALSE: a process may be stalled for seconds

Programs == {"A", "AR", "G"}   \* add only | add then release | get only (isLocked())

VARIABLES now,       \* time()
          path,      \* inode that the path names, 0 = no file
          content,   \* inode -> [owner, exp]; owner 0 / exp 0 = empty file (as created by fopen 'c+')
          nextIno,
          ex,        \* inode -> process that holds flock LOCK_EX, 0 = none
          prog, st, h,   \* per process: program, program counter, open handle (inode)
          ctx,           \* "get" or "rel": why the process is inside get()
          exp,           \* per process: expiry of the lease it got from add()
          inCS           \* per process: add() returned true and release not begun

vars == <<now, path, content, nextIno, ex, prog, st, h, ctx, exp, inCS>>

Empty == [owner |-> 0, exp |-> 0]

Init ==
  /\ now = 0
  /\ path = 0
  /\ content = [i \in 1..MaxInodes |-> Empty]
  /\ nextIno = 1
  /\ ex = [i \in 1..MaxInodes |-> 0]
  /\ prog \in [Procs -> Programs]
  /\ st = [p \in Procs |-> IF prog[p] = "G" THEN "g_open" ELSE "a_open"]
  /\ h = [p \in Procs |-> 0]
  /\ ctx = [p \in Procs |-> "get"]
  /\ exp = [p \in Procs |-> 0]
  /\ inCS = [p \in Procs |-> FALSE]

Busy(p) == st[p] \in {"a_lock", "a_check", "a_rw", "g_unlink", "g_read", "g_forget", "r_del", "r_atomic"}

Tick == now < MaxTime /\ now' = now + 1
        /\ (FastSyscalls => \A p \in Procs : ~Busy(p))
        /\ UNCHANGED <<path, content, nextIno, ex, prog, st, h, ctx, exp, inCS>>

(* ---- FileStore::add() ---- *)
\* L123  $file = new LockableFile($path, 'c+');   creates an empty file if there is none
AOpen(p) ==
  /\ st[p] = "a_open"
  /\ (path = 0 => nextIno <= MaxInodes)
  /\ LET target == IF path = 0 THEN nextIno ELSE path IN
       /\ path' = target
       /\ nextIno' = IF path = 0 THEN nextIno + 1 ELSE nextIno
       /\ h' = [h EXCEPT ![p] = target]
       /\ IF OpenLockAtomic
            THEN IF ex[target] = 0
                   THEN /\ ex' = [ex EXCEPT ![target] = p]
                        /\ st' = [st EXCEPT ![p] = "a_rw"]
                   ELSE /\ st' = [st EXCEPT ![p] = "done"]
                        /\ UNCHANGED ex
            ELSE /\ st' = [st EXCEPT ![p] = "a_lock"]
                 /\ UNCHANGED ex
  /\ UNCHANGED <<now, content, prog, ctx, exp, inCS>>

\* L126  $file->getExclusiveLock();  LOCK_EX|LOCK_NB; on failure close() and return false (L127-131)
ALock(p) ==
  /\ st[p] = "a_lock"
  /\ IF ex[h[p]] = 0
       THEN /\ ex' = [ex EXCEPT ![h[p]] = p]
            /\ st' = [st EXCEPT ![p] = IF RecheckInode THEN "a_check" ELSE "a_rw"]
       ELSE /\ st' = [st EXCEPT ![p] = "done"]
            /\ UNCHANGED ex
  /\ UNCHANGED <<now, path, content, nextIno, prog, h, ctx, exp, inCS>>

\* the fix: while (! $file->isCurrent()) { close(); open and lock again }
ACheck(p) ==
  /\ st[p] = "a_check"
  /\ IF path = h[p]
       THEN /\ st' = [st EXCEPT ![p] = "a_rw"]
            /\ UNCHANGED ex
       ELSE /\ st' = [st EXCEPT ![p] = "a_open"]
            /\ ex' = [ex EXCEPT ![h[p]] = 0]
  /\ UNCHANGED <<now, path, content, nextIno, prog, h, ctx, exp, inCS>>

\* L133-143  $expire = $file->read(10); if (empty($expire) || currentTime() >= $expire) { truncate, write, close; return true }
\*           else close(); return false.   The lock is released by close() in the same step.
ARW(p) ==
  /\ st[p] = "a_rw"
  /\ LET c == content[h[p]] IN
     IF c.exp = 0 \/ now >= c.exp
       THEN /\ content' = [content EXCEPT ![h[p]] = [owner |-> p, exp |-> now + TTL]]
            /\ exp' = [exp EXCEPT ![p] = now + TTL]
            /\ inCS' = [inCS EXCEPT ![p] = TRUE]
            /\ st' = [st EXCEPT ![p] = IF prog[p] = "AR" THEN "have" ELSE "done"]
       ELSE /\ st' = [st EXCEPT ![p] = "done"]
            /\ UNCHANGED <<content, exp, inCS>>
  /\ ex' = [ex EXCEPT ![h[p]] = 0]
  /\ UNCHANGED <<now, path, nextIno, prog, h, ctx>>

(* ---- the critical section is over, release() begins ---- *)
\* ReleaseAtomic = FALSE: CacheLock.php:55 isOwnedByCurrentProcess() -> get() ...
BeginRelease(p) ==
  /\ st[p] = "have"
  /\ inCS' = [inCS EXCEPT ![p] = FALSE]
  /\ IF ReleaseAtomic
       THEN /\ st' = [st EXCEPT ![p] = "r_atomic"]
            /\ UNCHANGED ctx
       ELSE /\ st' = [st EXCEPT ![p] = "g_open"]
            /\ ctx' = [ctx EXCEPT ![p] = "rel"]
  /\ UNCHANGED <<now, path, content, nextIno, ex, prog, h, exp>>

\* hypothetical atomic compare-and-delete (what RedisLock's Lua script does)
RAtomic(p) ==
  /\ st[p] = "r_atomic"
  /\ IF path # 0 /\ content[path].owner = p /\ now < content[path].exp
       THEN path' = 0 ELSE UNCHANGED path
  /\ st' = [st EXCEPT ![p] = "done"]
  /\ UNCHANGED <<now, content, nextIno, ex, prog, h, ctx, exp, inCS>>

(* ---- FileStore::get() = getPayload() ---- *)
\* L405  $this->files->get($path, true)  -> isFile(), then sharedGet(): fopen('rb')
GOpen(p) ==
  /\ st[p] = "g_open"
  /\ IF path = 0
       THEN /\ st' = [st EXCEPT ![p] = "done"]      \* FileNotFoundException caught (L410): null
            /\ UNCHANGED h
       ELSE /\ st' = [st EXCEPT ![p] = "g_read"]
            /\ h' = [h EXCEPT ![p] = path]
  /\ UNCHANGED <<now, path, content, nextIno, ex, prog, ctx, exp, inCS>>
  \* (when path = 0 inside release(): owner is null, nothing to forget: done)

\* sharedGet(): flock(LOCK_SH) blocks while an exclusive lock is held, then fread.
\* L417  if ($this->currentTime() >= $expire)  -> forget($key); an empty file has $expire = "" which is "expired"
GRead(p) ==
  /\ st[p] = "g_read"
  /\ ex[h[p]] = 0
  /\ LET c == content[h[p]] IN
     IF now >= c.exp
       THEN st' = [st EXCEPT ![p] = IF GetUnlinks THEN "g_forget" ELSE "done"]
       ELSE st' = [st EXCEPT ![p] = IF ctx[p] = "rel" /\ c.owner = p THEN "r_del" ELSE "done"]
  /\ UNCHANGED <<now, path, content, nextIno, ex, prog, h, ctx, exp, inCS>>

\* L419 / L332-337  forget(): if (files->exists($path)) files->delete($path)   -- unconditional
GForget(p) ==
  /\ st[p] = "g_forget"
  /\ IF ~RecheckExpired
       THEN /\ path' = 0
            /\ st' = [st EXCEPT ![p] = "done"]
            /\ UNCHANGED <<ex, h>>
       \* the fix: forgetIfExpired(): fopen('r+'), flock(LOCK_EX|LOCK_NB)
       ELSE IF path = 0 \/ ex[path] # 0
              THEN /\ st' = [st EXCEPT ![p] = "done"]
                   /\ UNCHANGED <<path, ex, h>>
              ELSE /\ h' = [h EXCEPT ![p] = path]
                   /\ ex' = [ex EXCEPT ![path] = p]
                   /\ st' = [st EXCEPT ![p] = "g_unlink"]
                   /\ UNCHANGED path
  /\ UNCHANGED <<now, content, nextIno, prog, ctx, exp, inCS>>

GUnlink(p) ==
  /\ st[p] = "g_unlink"
  /\ LET c == content[h[p]] IN
       path' = IF path = h[p] /\ c.exp # 0 /\ now >= c.exp THEN 0 ELSE path
  /\ ex' = [ex EXCEPT ![h[p]] = 0]
  /\ st' = [st EXCEPT ![p] = "done"]
  /\ UNCHANGED <<now, content, nextIno, prog, h, ctx, exp, inCS>>

\* CacheLock.php:56  return $this->store->forget($this->name);   (only if the get() said "mine")
RDel(p) ==
  /\ st[p] = "r_del"
  /\ path' = 0
  /\ st' = [st EXCEPT ![p] = "done"]
  /\ UNCHANGED <<now, content, nextIno, ex, prog, h, ctx, exp, inCS>>

\* the owner works for a while, then releases: BeginRelease is enabled as soon as the lease was taken
Next == Tick
        \/ \E p \in Procs : AOpen(p) \/ ALock(p) \/ ARW(p) \/ BeginRelease(p) \/ RAtomic(p)
                            \/ GOpen(p) \/ GRead(p) \/ GForget(p) \/ RDel(p)
                            \/ ACheck(p) \/ GUnlink(p)

Spec == Init /\ [][Next]_vars

\* Mutual exclusion: two unexpired leases, both still inside the critical section.
MutualExclusion ==
  \A p, q \in Procs : p # q => ~(inCS[p] /\ inCS[q] /\ now < exp[p] /\ now < exp[q])

\* ---- sanity (each of these is meant to be VIOLATED, to show the action happens) ----
SanityAddSucceeds == \A p \in Procs : ~inCS[p]
SanityReleaseUnlinks == ~(\E p \in Procs : st[p] = "r_del")
SanityGetUnlinks == ~(\E p \in Procs : st[p] = "g_forget")
SanityFixUnlinks == ~(\E p \in Procs : st[p] = "g_unlink" /\ path = h[p] /\ content[path].exp # 0 /\ now >= content[path].exp)
SanityStartsAgain == ~(\E p \in Procs : st[p] = "a_check" /\ path # h[p])
SanityTwoFiles == nextIno <= 2
=============================================================================
