# yiisoft/cache-db

- Branch to send it to: `master`
- Title: `Fix the key "0"`
- Change: [yii-cache-db.patch](yii-cache-db.patch)

## How it was found

Reading, with one question in mind: which valid keys does `empty()` refuse? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

| Q             | A
| ------------- | ---
| Is bugfix?    | yes
| New feature?  | no
| Breaks BC?    | no

`set('0', $value)` returns `true`, and then `get('0')` returns `null`, `has('0')` returns `false` and `delete('0')` does nothing, because `empty('0')` is `true`. It is a valid key in PSR-16. The checks now look for an empty string and an empty array.
