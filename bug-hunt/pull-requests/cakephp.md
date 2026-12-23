# cakephp/cakephp

- Branch to send it to: `5.x`
- Title: `Fix FileLockEngine giving a lock to two processes`
- Change: [cakephp.patch](cakephp.patch)

## How it was found

Reading, with one question in mind: what if another process comes between closing the file and deleting it? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it. It is the kind of mistake that the model of the Laravel lock had shown.

## Text

`FileLockEngine` can give the same lock to two processes.

- `release()` closes the handle first and then removes the file. In between, another process can lock that file, and then it is removed. The next one creates a new file and gets the lock too.
- `acquire()` removes a file that is older than the TTL *it was called with*, even when it is locked. A lock taken with a TTL of 300 was given away after 10 seconds to a caller that asked with 5.
- A `release()` with a wrong token returned `false` but let the lock go.

The TTL is not meant to end a lock that is still held: the class says that it "does not support TTL-based automatic expiration", and that the lock lasts until it is released or the process ends. The cleanup is for files that a dead process left, and it still removes those.

With 6 processes on one lock, 109,030 of 204,237 acquisitions happened while another process had it. Now it is 0 of 85,868.

The file is now removed only by who has it locked, and `acquire()` tries again when the file that it locked is no longer the one at that path.
