# yiisoft/mutex

- Branch to send it to: `master`
- Title: `Don't release a lock that another object holds`
- Change: [yii-mutex.patch](yii-mutex.patch)

## How it was found

Reading, with one question in mind: how does an object know that the lock is its own? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

```php
$a = $factory->create('report');
$b = $factory->create('report');
$a->acquire(); // true
$b->acquire(); // false
unset($b);     // releases the lock of $a
```

`release()`, which the destructor calls, only looks whether *some* object of this process has the lock. With `FileMutex` this throws `MutexReleaseException` from the destructor. With `MysqlMutex` on the same connection it really frees the lock, and another process can take it while `$a` works.

An object now remembers whether it acquired the lock itself. Code that acquires with one object and releases with another one of the same name no longer releases it. The README always uses the same object for both. `testReleaseFailure` set the static list by reflection to get there; it now acquires the lock first.
