# The changes for the frameworks

One change for each project, with a test that fails without it. **Three are sent**, on 23 December 2026: [Symfony](https://github.com/symfony/symfony/pull/70047), which merged it the same day,
[Slim](https://github.com/slimphp/Slim-HttpCache/pull/63) and [yiisoft/cache](https://github.com/yiisoft/cache/pull/168). Eleven more are to be sent, and one is not:
a maintainer of yiisoft/cache-file has [a change of the same kind](https://github.com/yiisoft/cache-file/pull/114) open.
Each page has how the bug was found and the text to send, which explains the problem and the change. For Laravel it is only an explanation: they ask
that whoever sends a change writes its description.

Two of the fifteen came out of a model (Laravel and Symfony). Three were read first and then shown by `tla php` on the real
code (Slim, yiisoft/cache and laravel-wallet). The other ten came from reading alone. Only the texts of the first five mention TLA-PHP.

| Project | Change | Tests of the project that were run |
| --- | --- | --- |
| laravel/framework | [Two processes hold the same file lock](laravel.md) | cache and filesystem |
| symfony/symfony | [The lifetime of a lock after a failed attempt](symfony.md) | the Lock component, without the servers |
| cakephp/cakephp | [Two processes hold the same file lock](cakephp.md) | Lock |
| cakephp/queue | [Unique jobs that stay blocked](cakephp-queue.md) | all |
| codeigniter4/CodeIgniter4 | [Lost updates of the file cache](codeigniter4.md) | the handler of the file cache |
| slimphp/Slim-HttpCache | [A 304 for a page that changed](slim-httpcache.md) | all |
| laminas-cache-storage-adapter-memory | [A live item is removed](laminas-memory.md) | all |
| laminas-cache-storage-adapter-filesystem | [A change is overwritten](laminas-filesystem.md) | all |
| yiisoft/yii2 | [`DbCache::add()` for an expired key](yii2.md) | `DbCache` on MySQL |
| yiisoft/yii2-queue | [`clear()` removes other channels](yii2-queue.md) | the Redis driver |
| yiisoft/mutex | [The lock of another object is released](yii-mutex.md) | all |
| yiisoft/cache | [An old value is stored as fresh](yii-cache.md) | all |
| yiisoft/cache-db | [The key `"0"`](yii-cache-db.md) | all on SQLite |
| bavix/laravel-wallet | [A balance that is not saved](laravel-wallet.md) | all on SQLite |
| yiisoft/cache-file | [An exception of the garbage collection](yii-cache-file.md), not to be sent | all |

In the container that ran them, seven tests failed with and without the changes: four of laravel-wallet, Laravel's
`testImage` and one for FTP need extensions, and one of Laminas expects a directory that cannot
be written. The code style and static analysis of the projects pass where they could be run; those of
CodeIgniter, and the static analysis of CakePHP, Laminas and Symfony, are left to their CI.
The numbers in the changelogs of Yii are guesses until the pull requests exist, except for yiisoft/cache.

## The file lock of Laravel, checked before it was written

[FileLockFixed.tla](../laravel-locks/filelock/FileLockFixed.tla) models each call to the
file system as one step, with three processes. The change has two halves, and the model says that
both are needed:

| | Two owners? |
| --- | --- |
| as it is | yes |
| `get()` looks again before it deletes | yes |
| `add()` checks that its file is still there | yes |
| both | no, in all 101,742 states |

It assumes that no process stands still for a second between two calls. A lock with a
time limit cannot exclude a process that does.

```bash
cd bug-hunt/laravel-locks/filelock
../../../bin/tla check FileLockFixed.tla -config FixedModel_BothHalves.cfg -deadlock
```

On the real classes, with 7 processes for 15 seconds, two had the lock 7,848 times out of
56,181 before the change, and never in 48,452 after it.
