# yiisoft/cache

- Branch to send it to: `master`
- Title: `Evaluate the dependency before the value is computed`
- Change: [yii-cache.patch](yii-cache.patch)

## How it was found

Reading showed that the dependency is evaluated after the value. [YiiCacheDependencyCheck](../more-frameworks/YiiCacheDependencyCheck.php) then runs the real class, with data that may
change before, during or after the computation. `tla php` finds the old value in 3 steps: the check starts, a read during which the data changes, and a read that gets the old
value. With the change it ends in "No error found".

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

`getOrSet()` computes the value first and evaluates the dependency after that. If the data changes and its tag is invalidated in between, the old value is stored together with the new version of the tag. It counts as fresh until it expires or the tag is invalidated again.

With the dependency evaluated first, the same change makes the value outdated, and the next call computes it again. In the worst case a value is computed once more than needed.

One case behaves differently: when the callable itself changes what the dependency watches, such as the file of a `FileDependency`, the value counts as outdated at the next call.

[TLA-PHP](https://github.com/fatzin/tla-php), a model checker for PHP, shows it on this class in three steps: [the check](https://github.com/fatzin/tla-php/blob/main/bug-hunt/pull-requests/yii-cache.md).
