# laminas/laminas-cache-storage-adapter-memory

- Branch to send it to: `3.3.x`
- Title: `Keep live items when an expired one makes room`
- Change: [laminas-memory.patch](laminas-memory.patch)
- Needs: `Signed-off-by` in the commit (DCO)

## How it was found

Reading, with one question in mind: what does the loop do after it found what it looked for? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it.

## Text

With `max_items` reached, adding an item first looks for an expired one to remove. When it finds one, it only leaves the loop, and then removes the oldest item that it has seen as well. So an item that is still valid is lost although there was room.

Example with `max_items` 2: `foo` never expires, `bar` has expired, `baz` is added. Both `foo` and `bar` were removed. Now it is only `bar`.
