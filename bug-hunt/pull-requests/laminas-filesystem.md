# laminas/laminas-cache-storage-adapter-filesystem

- Branch to send it to: `3.3.x`
- Title: `Notice a change within the same second in checkAndSetItem()`
- Change: [laminas-filesystem.patch](laminas-filesystem.patch)
- Needs: `Signed-off-by` in the commit (DCO)

## How it was found

Reading, with one question in mind: can two different values have the same token? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

The CAS token is the time of modification and the size of the file. The time has a precision of one second, so a value of the same size that was written in the same second gives the same token, and `checkAndSetItem()` overwrites it:

```php
$cache->setItem('key', 'one');
$cache->getItem('key', $success, $token);
$cache->setItem('key', 'two');                 // another process
$cache->checkAndSetItem($token, 'key', 'six'); // true, "two" is lost
```

The token is now a hash of the contents of the file. It comes from the same read as the value, so the two always belong together. If the file is removed before the check, the answer is still `false`.

This does not make the check and the write one step: that needs a lock around both, and is another change.
