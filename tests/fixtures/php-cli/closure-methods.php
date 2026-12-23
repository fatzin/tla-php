<?php

// The methods of closures, what they refuse, and their frames.

error_reporting(-1);
$c = function (&$x, $y = 1) { static $i, $j = 2, $k = FOO; static $l = [1, 2]; return $x; };
function t($f) { try { $f(); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n", $e->getTraceAsString(), "\n"; } }
t(fn () => var_dump($c->a));
t(function () use ($c) { $c->b = 1; });
t(function () use ($c) { $c->b[] = 1; });
t(function () use ($c) { unset($c->b); });
t(function () use ($c) { var_dump(isset($c->b)); });
t(function () { var_dump(Closure::$x); });
t(function () { new Closure; });
t(function () { new Closure(1); });
t(function () use ($c) { foreach ($c as $x) { echo "no"; } echo "ok\n"; });
var_dump($c);
$z = 1;
t(function () use ($c, $z) { $c->__invoke($z); });
define('FOO', 5);
$c($z);
var_dump($c);
var_dump([$c, '__invoke'](...));
call_user_func([$c, '__invoke'], null);
call_user_func($c, null);
$d = function (int $a) { throw new Exception('x'); };
t(fn () => $d->__invoke('a'));
t(fn () => $d->__invoke(1));
t(fn () => call_user_func([$d, '__invoke'], 1));
t(fn () => call_user_func([$d, '__invoke'], 'a'));
t(fn () => $d('a'));
t(fn () => $d->foo());
t(fn () => Closure::foo());
t(fn () => $d->bindTo(1));
t(fn () => $d->bindTo());
t(fn () => $d->bindTo(null, []));
t(fn () => $d->call(1));
t(fn () => $d->call());
t(fn () => Closure::bind($d));
t(fn () => Closure::bind(1, null));
t(fn () => Closure::fromCallable('nope'));
t(fn () => Closure::fromCallable());
t(fn () => Closure::getCurrent());
t(fn () => var_dump(strlen(...) == strlen(...), $d == $d, t(...) == t(...), $d->__invoke(...) == $d->__invoke(...)));
$u = $d->bindTo(new stdClass, null);
t(fn () => $u(1));
t(fn () => (fn () => throw new Exception(self::class))->bindTo(new stdClass, null)());
var_dump(is_callable('foo::bar', true, $n), $n, is_callable($d, false, $n), $n, is_callable([$d, '__invoke'], true, $n), $n, is_callable(t(...), true, $n), $n, is_callable(5, true, $n), $n, is_callable([1], false, $n), $n, is_callable(1.5, true, $n), $n);
