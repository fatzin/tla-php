# CakePHP, CodeIgniter, Laminas, Slim and Yii

The third round, in December 2026, looked at the caches, locks, queues and rate limiters
of the other frameworks. Unlike the first two it began with reading: the real code was
read for the mistakes that the first rounds had shown to be common, and each suspicion was then
reproduced on the real classes, next to a control where all goes well.

`tla php` finds four of them by itself, in the packages as they are published:

| Check | What happens |
| --- | --- |
| [SlimHttpCacheCheck](SlimHttpCacheCheck.php) | A page that changes twice in one second gets a 304, although its ETag changed. |
| [YiiCacheDependencyCheck](YiiCacheDependencyCheck.php) | Yii 3: a value whose tag is invalidated while it is computed is stored as fresh. |
| [CakeFixedWindowResetCheck](CakeFixedWindowResetCheck.php) | CakePHP: `reset()` of the fixed window limiter only works when the window is one hour. |
| [YiiRateLimiterCheck](YiiRateLimiterCheck.php) | Yii 3: a limit of N lets N - 1 through, and a limit of 1 lets nothing through. |

```bash
cd bug-hunt/more-frameworks
composer install
../../bin/tla php SlimHttpCacheCheck.php
```

With the corrected classes, the first two end in "No error found".

## All findings

"Change ready" links the text and the patch of a [pull request](../pull-requests/README.md).

| Where | What happens | |
| --- | --- | --- |
| CakePHP `FileLockEngine` | Two processes get the same lock: 109,030 of 204,237 times with 6 processes. | [change ready](../pull-requests/cakephp.md) |
| CakePHP `FixedWindowRateLimiter::reset()` | It deletes the key of a window of 3,600 seconds, whatever the window is. | |
| CakePHP `acquireBlocking()` | With a timeout of 0 it does not try at all, so a free lock is refused. | |
| cakephp/queue, unique jobs | A job that ends before `push()` returns leaves its id behind, and later pushes are ignored. | [change ready](../pull-requests/cakephp-queue.md) |
| CodeIgniter 4 `FileHandler::increment()` | Processes that count at the same time lose updates: 21 instead of 1,000. | [change ready](../pull-requests/codeigniter4.md) |
| Laminas memory cache | With `max_items` reached, a live item is removed although an expired one made room. | [change ready](../pull-requests/laminas-memory.md) |
| Laminas filesystem cache, `checkAndSetItem()` | It overwrites a value of the same size that was written in the same second. | [change ready](../pull-requests/laminas-filesystem.md) |
| Slim-HttpCache | The first row of the table above. | [change ready](../pull-requests/slim-httpcache.md) |
| Slim-HttpCache | A weak ETag, `W/"v1"`, never matches. | |
| Yii 2 `DbCache::add()` | It fails for a key that expired, until the garbage collection removes the row. | [change ready](../pull-requests/yii2.md) |
| yii2-queue, Redis `clear()` | Clearing `mail` also deletes the jobs of `mail.urgent`. | [change ready](../pull-requests/yii2-queue.md) |
| yiisoft/mutex | An object that did not get the lock releases that of another object when it is destroyed. | [change ready](../pull-requests/yii-mutex.md) |
| yiisoft/cache | The second row of the table above. | [change ready](../pull-requests/yii-cache.md) |
| yiisoft/cache-db | The key `"0"` can be written, but not read or deleted. | [change ready](../pull-requests/yii-cache-db.md) |
| yiisoft/cache-file | `set()` throws when two processes collect the same expired file. | [#114](https://github.com/yiisoft/cache-file/pull/114) is open |
| yiisoft/rate-limiter | The last row of the table above. Its tests expect a limit of 2 to stop the second request, so this may be intended. | |

## Packages for Laravel and Symfony

A fourth round read packages that are not part of a framework: laravel/pennant, bavix/laravel-wallet, spatie/eloquent-sortable, spatie/period, scheb/2fa and symfony/scheduler.

| Where | What happens | |
| --- | --- | --- |
| bavix/laravel-wallet | A withdrawal right after a refused one is stored, but the balance is not: the money can be spent twice. `tla php` finds it with [WalletPaymentScenario](WalletPaymentScenario.php). Reported before ([#1139](https://github.com/bavix/laravel-wallet/issues/1139)) and half fixed. | [change ready](../pull-requests/laravel-wallet.md) |
| laravel/pennant | `Feature::for([$user, $user])->load('x')` fails with the database driver when the same user comes twice. Read, not run; a [change](https://github.com/laravel/pennant/pull/188) was closed without being merged. | |

## Not bugs

These looked wrong and are wanted, or did not happen:

- Yii 2 `RateLimiter`: a client that keeps trying a little too fast is never served again.
  The maintainers [say that this is expected](https://github.com/yiisoft/yii2/issues/17237).
- CodeIgniter `Throttler`: a cost above the number of tokens is let through. Its test asks for that.
- yii2-queue: delayed jobs that are due together did not run twice, in 5,000 jobs with 3 workers.
- CodeIgniter: a session did not come back after it was destroyed.
