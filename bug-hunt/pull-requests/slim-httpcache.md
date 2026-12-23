# slimphp/Slim-HttpCache

- Branch to send it to: `1.x`
- Title: `Ignore If-Modified-Since when If-None-Match is sent`
- Change: [slim-httpcache.patch](slim-httpcache.patch)

## How it was found

Reading showed that the date still counts after the ETag did not match. [SlimHttpCacheCheck](../more-frameworks/SlimHttpCacheCheck.php) then runs the real class
with a page that changes and a browser that reloads, in every order. `tla php` finds the old page in 4 steps:

1. the check starts
2. the browser loads the page
3. the page changes within the same second
4. the browser reloads, and gets a 304

With the change it ends in "No error found".

## Text

When a page changes twice within one second, a browser that has the first version gets a `304` and keeps it:

1. The browser has the ETag `"old"` and the `Last-Modified` of that second.
2. The page changes in the same second: the ETag is now `"new"`, `Last-Modified` is the same.
3. The browser sends both headers. The ETag does not match, but the date does, so the answer is `304`.

[RFC 9110, 13.1.3](https://www.rfc-editor.org/rfc/rfc9110#section-13.1.3) says that `If-Modified-Since` must be ignored when the request has `If-None-Match`, which is the more accurate of the two. #26 put the two checks in the right order; this change also skips the second one.

The new test gets a `304` without the change. The others pass as before.

[TLA-PHP](https://github.com/fatzin/tla-php), a model checker for PHP, shows it on this class in four steps: [the check](https://github.com/fatzin/tla-php/blob/main/bug-hunt/pull-requests/slim-httpcache.md).
