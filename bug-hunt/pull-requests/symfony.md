# symfony/symfony

- Branch to send it to: `7.4`
- Title: `[Lock] Keep the lifetime of a lock when acquiring it again fails`
- Change: [symfony.patch](symfony.patch)

## How it was found

A TLA+ model of the lock on Redis, [RedisLock.tla](../symfony-limits/specs/RedisLock.tla), checked with `tla check`. The rule was that two processes never both believe that they
have the lock. It breaks in 18 steps. The steps led to the line that resets the lifetime, and the simpler case in the text below was
then [reproduced](../reproductions/README.md) on the real component with Redis.

## Text

| Q             | A
| ------------- | ---
| Branch?       | 7.4
| Bug fix?      | yes
| New feature?  | no
| Deprecations? | no
| Issues        | -
| License       | MIT

A process that holds a read lock and fails to promote it still has the read lock, but `isExpired()` and `getRemainingLifetime()` then answer for a lock that it never got:

```php
$lock = $factory->createLock('report', 10);
$lock->acquireRead();
// 4 seconds later, while someone else reads too
$lock->acquire();              // false
$lock->getRemainingLifetime(); // about 300, should be 6
```

`acquire()` resets the lifetime of the key, and the store sets its initial TTL (300 seconds by default) before it finds the conflict. The TTL of the lock comes in `refresh()`, which is not reached. So after 10 seconds the lock is gone from the store and `isExpired()` still says `false`.

Now the lifetime that the key had is put back when `acquire()` or `acquireRead()` ends in a conflict. A key that had none is left as it was.

#66604 fixed the automatic release in the same case: stores such as `RedisStore` keep the lock that the key had before.

In `acquireRead()` the fallback for stores without read locks moved before the reset, so that `acquire()` sees the lifetime.

I found this with [TLA-PHP](https://github.com/fatzin/tla-php), a model checker for PHP: [the model and the steps](https://github.com/fatzin/tla-php/blob/main/bug-hunt/pull-requests/symfony.md).
