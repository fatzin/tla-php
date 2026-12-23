# yiisoft/yii2-queue

- Branch to send it to: `master`
- Title: `Fix Redis clear() removing the jobs of other channels`
- Change: [yii2-queue.patch](yii2-queue.patch)

## How it was found

Reading, with one question in mind: what else matches this pattern? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

`clear()` of the Redis driver deletes `KEYS channel.*`. If there are channels `mail` and `mail.urgent`, clearing `mail` also deletes all jobs of `mail.urgent`.

It now deletes the seven keys that the driver uses, by name. This also avoids `KEYS`, which reads the whole database.
