# laravel/framework

- Branch to send it to: `13.x`
- Title: `[13.x] Fix two processes holding the same file lock`
- Change: [laravel.patch](laravel.patch)

## How it was found

A TLA+ model of the lock file, checked with `tla check`: each call to the file system is one step, and three processes take them in every order.
The first counterexample already had two owners. The model also shaped the change: it showed that the first half alone is
[not enough](README.md#the-file-lock-of-laravel-checked-before-it-was-written). Real processes then confirmed both, before and after.

## The bug and the change

Laravel [asks](https://laravel.com/docs/contributions#ai-generated-contributions) that whoever sends a change writes its description. So this is not a text to paste: it is what the description has to explain.

`Cache::lock()` on the `file` driver can be held by two processes at the same time.

`FileStore::getPayload()` deletes an expired file without a lock, after it read it:

1. The lock of A expires. A calls `release()`, which reads the expired file.
2. B, which was waiting, takes the lock: it writes its own owner to the file.
3. A goes on and deletes the file, which is now that of B.
4. C finds no file and takes the lock too. B and C both have it.

`isLocked()` or any other read of an expired lock in step 1 does the same. An empty file also counts as expired, so a read can delete the file that `add()` has just created.

With 7 processes on one lock where half of the owners release late, two of them had it 7,848 times out of 56,181. With this change it is 0 out of 48,452.

The change:

- `get()` deletes an expired file only while it has the file locked, and after it read it again.
- `add()` starts again when the file that it locked was deleted in the meantime. Otherwise it writes to a file that nobody else finds.

Both are needed. An expired item is still deleted when it is read, and nothing changes for the other methods. The first new test replays the four steps in one process.

I found this with [TLA-PHP](https://github.com/fatzin/tla-php), a model checker for PHP. The [model, the steps and the numbers](https://github.com/fatzin/tla-php/blob/main/bug-hunt/pull-requests/laravel.md) are there.
