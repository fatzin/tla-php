<?php
// What a generator holds is free again when it is gone, and so are the numbers of the objects.
function attempt(callable $run): void { try { $run(); } catch (Throwable $error) { echo get_class($error), "\n"; } }
function n($w) { $a = new stdClass; $b = new stdClass; $c = new stdClass; echo $w, ' ', spl_object_id($a), spl_object_id($b), spl_object_id($c), "\n"; }
n('start');
attempt(function () { $l = new ArrayObject; $v = 1; $l->append(); }); n('append');
attempt(function () { $l = new ArrayObject; throw new Exception; }); n('throw');
attempt(function () { $l = new ArrayObject; $l->foo(); }); n('undefined');
attempt(fn () => Fiber::suspend()); n('suspend');
function g() { yield 1; throw new Exception('broken'); } function p($f) { yield from $f; }
attempt(function () { $g = g(); try { foreach ($g as $_); } catch (Exception) {} }); n('failed generator');
attempt(function () { $g = g(); try { foreach ($g as $_); } catch (Exception) {} p($g)->current(); }); n('aborted');
attempt(function () { $g = g(); foreach ($g as $_) break; }); n('stopped');
$k = new ArrayObject; n('kept');
$w = WeakReference::create($k); n('weak');
