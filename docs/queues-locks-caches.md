# Queues, locks and caches

What a framework puts into a queue, a lock or a cache is an operation that others can come before or after. The rules below are those of the
frameworks: how long a lock lasts, when a job shows up, who gets it a second time.

## Locks of the cache

Whoever has a lock may be slow, so a wait with a limit may time out: `Cache::lock(...)->block(5)` in Laravel, and
`acquire()` with a timeout on a mutex of Yii. The report has a note when that happened in some order. Laravel's
`block()` does get the lock when the lock runs out before the wait does, as in `Cache::lock('import', 10)->block(30)`.

Some locks run out after a time, and others last until their process gives them back, ends or dies:

| Lock | Runs out |
| --- | --- |
| Laravel's `Cache::lock()` | After its seconds |
| Mutexes of Yii 2 and Yii 3 in the database or in files | Never |
| Mutexes of Yii in Redis | After `expire`, 30 seconds unless set |
| Symfony's `flock`, `semaphore`, `zookeeper` and `+advisory` stores | Never: their `ttl` does nothing |
| Symfony's Redis store and the others | After the `ttl` |

A lock of Symfony or Yii 3 is also given back when nothing refers to its object any more, as PHP then calls its destructor. So
`$factory->createLock('x')->acquire()`, without a variable for the lock, protects nothing, and the counterexample says why it was released. With
`autoRelease: false`, a lock of Symfony stays, unless its store is one that closes with the object. In the same way, destructors
of your own classes run at the moment PHP would run them. An object that is only in a cycle is destroyed when the process ends.

The store of Symfony is the one given to `LockFactory`, or that of `framework.lock` in `config/packages/lock.yaml` and `.env`.
When nothing says which, locks run out after their `ttl`: that shows more orders, and a note says it. The stores `null` and `InMemoryStore` are refused.

## The cache of Laravel

The store is read from `config/cache.php` and `.env`, since they do not answer alike:

| Store | What it does |
| --- | --- |
| `redis` | gives numbers back as text: after `put('n', 5)`, `get('n')` is `'5'` |
| `database` | `increment()` of a key that is not there is `false`, and tags are an exception |
| `file` | `increment()` is a read and a write, so one of two can get lost. Tags are an exception |
| `array` | belongs to one process in reality. The model shares it, with a note |

Without a store in the configuration, numbers stay numbers, everything is there, and a note says so when tags are used.

Some calls are more than one step, so another process can come in between: `remember()`, `pull()`, `add()` without a time, and `RateLimiter::hit()`,
which can lose a hit in every store. Changes to the `database` store inside a transaction are seen at once and survive a rollback here. In
MySQL they do not, and a note says so.

## Queues

A job goes through the queue as data, and models are read again when it runs. Retries, backoff,
`failed()`, unique jobs and middleware follow the framework.

In Laravel, what waits for the commit follows the `DatabaseTransactionsManager` of 13.x: callbacks of a nested transaction run
before those of the transaction around it, and a rollback only drops what was asked for inside of it. A
rollback also gives back the lock of a unique job that was waiting for the commit. Listeners and observers follow
`$afterCommit` and `ShouldHandleEventsAfterCommit`. `dispatchSync()` runs the middleware and `failed()` of the job, and needs no unique lock.

A queue that is a table of the same database takes part in the transaction: the job
appears at the commit. Any other queue shows it at once, so a worker can be faster than
the commit. TLA-PHP reads which one it is from Laravel's `config/queue.php` and `.env`,
Symfony's `messenger.yaml` and the queue class of Yii 2, and says so in the notes.

A queue only waits so long for a worker, and then gives its job to another one while the first still works. A
scenario shows that with `workers: 2` and a job that calls `sleep()` for longer. With one worker there is a note.

| Queue | Setting | Without it |
| --- | --- | --- |
| Laravel | `retry_after` of the connection | 60 s, or 90 s without `config/queue.php` |
| Yii 2 | `ttr` of the queue, `ttr()` or `getTtr()` of the job | 300 s |
| Symfony Messenger with Doctrine or Redis | `redeliver_timeout`, in the DSN or the options | 3600 s |

RabbitMQ has no such time. That of SQS is set at Amazon, so it is not modelled, and a note says so. A worker of Laravel
also stops a job at its `timeout`: the model does not stop it, and says so when a job runs that long.

The queue of Yii 2 calls `beforePush`, `afterPush`, `beforeExec`, `afterExec` and `afterError`, and reads `$event->retry` and `$event->handled`.

Symfony Messenger is modelled as in 8.3-dev:

- messages with `DispatchAfterCurrentBusStamp` wait for the end of the outermost dispatch, after its
  transaction, and are dropped when it fails;
- a retry skips the handlers that succeeded, except when their work was undone: by the rollback of
  `doctrine_transaction`, or because messages they sent were dropped. Older versions of Symfony may keep
  skipping them in the last case, and lose those messages.

## The cache of Symfony

`$cache->get()` keeps what the callback returns unless it sets `$save` to false. Under php-fpm, Symfony lets only
one process of a server compute an item, and the others wait. Several servers and commands
have no such lock, so the model lets every process compute it, and a note says so. A scenario that fails only
because an item is computed twice may be right on a single server.
