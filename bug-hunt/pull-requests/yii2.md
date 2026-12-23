# yiisoft/yii2

- Branch to send it to: `master`
- Title: `Fix DbCache::add() for an expired key`
- Change: [yii2.patch](yii2.patch)

## How it was found

Reading, with one question in mind: do `get()` and `add()` agree on what "expired" means? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it. The control was `ArrayCache`, where they do.

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

`DbCache::add()` returns `false` for a key that has expired, until the garbage collection removes its row. `get()` already says that the key is not there, and the other caches, such as `ArrayCache`, return `true`.

With the default `gcProbability` of 100 (0.01 %) an expired row can stay for a long time, so code that uses `add()` as a flag ("once per minute") stops working.

When the insert fails, the expired row is now replaced with one `UPDATE … WHERE expire <= now`, so only one of several processes gets `true`.

yiisoft/yii2#21232 changes the same method for transactions in PostgreSQL. Whichever is merged second needs a small rebase.
