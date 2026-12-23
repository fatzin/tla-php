# cakephp/queue

- Branch to send it to: `2.x`
- Title: `Store the id of a unique job before the message is sent`
- Change: [cakephp-queue.patch](cakephp-queue.patch)

## How it was found

Reading, with one question in mind: what if the worker is faster than the code that sent the job? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

`QueueManager::push()` stores the id of a unique job after it sends the message. A fast worker can take the message, finish the job and delete the id before that. The id is then stored for a job that is already done, and later pushes of the job are ignored until the cache entry expires.

Two processes that push the same job at the same time also both read "not there", and both send it.

`Cache::add()` now comes first and decides who sends. If sending fails, the id is deleted, so the job can be pushed again.

What gets worse: a process that is killed between the two steps leaves the id behind, and the job stays blocked until the cache entry expires. Before, such a process left no id, and at worst the job was sent twice.
