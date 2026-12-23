# yiisoft/cache-file

- Branch to send it to: `master`
- Title: `Fix an exception when two processes remove the same expired file`
- Change: [yii-cache-file.patch](yii-cache-file.patch)

## How it was found

Reading, with one question in mind: what if another process removes the file first? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it. Four processes threw 11,731 exceptions in 186,230 calls, with garbage collected at each one.

**Not to be sent.** A maintainer opened [#114](https://github.com/yiisoft/cache-file/pull/114) for the same problem in October 2026, before this hunt. It also keeps the directories that others write to.

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

`set()` sometimes collects garbage. When two processes do it at the same time, both find the same expired file and only one can remove it. The other one throws `CacheException: Unable to remove file`, from a `set()` that had nothing to do with that file. `clear()` has the same problem.

A file that is already gone is now what was wanted. Other failures still throw.
