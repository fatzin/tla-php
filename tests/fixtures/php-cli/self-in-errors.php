<?php

// Types with `self` in errors, functions that autoloaders fail for, and values given for references.

function r(&$x) { return $x; } function v() { echo "v"; return 1; }
class G { function __construct() { echo "made "; } static function &s() { static $a = 1; return $a; } }
function t(callable $f): void { try { var_dump($f()); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; if ($p = $e->getPrevious()) echo '  after ', get_class($p), ': ', $p->getMessage(), "\n"; } }
t(fn() => r(new G)); t(fn() => r(v())); t(fn() => r(G::s())); t(fn() => sort(new G)); t(fn() => array_pop(v()));
class P { public ?self $a = null; public static ?self $b; }
class Q extends P { public ?self $c; public parent $d; public self|int $e; public static self|bool $f; }
t(function () { $o = new P; $o->a = 1; }); t(function () { P::$b = 1; }); t(function () { $o = new Q; $o->c = 'a'; }); t(function () { $o = new Q; $o->d = 'a'; }); t(function () { $o = new Q; $o->e = 'a'; }); t(function () { Q::$f = 'a'; }); t(function () { $o = new Q; $o->a = 'a'; });
t(function () { $q = new Q; $q->e = 1; $x = &$q->e; $x = 'a'; }); t(function () { $q = new Q; $q->e[] = 1; }); t(function () { (new ReflectionProperty('Q', 'c'))->setValue(new Q, 5); });
echo new ReflectionProperty('Q', 'c'), new ReflectionProperty('Q', 'd'), (new ReflectionProperty('Q', 'c'))->getType(), "\n";
spl_autoload_register(function ($n) { echo "[load $n]"; if ($n === 'Bad') throw new Exception('no'); });
t(fn() => call_user_func('Nope::f')); t(fn() => call_user_func('Bad::f')); t(fn() => call_user_func(['Bad', 'f'])); t(fn() => is_callable('Bad::f')); t(fn() => array_map('Bad::f', [1])); t(fn() => usort($GLOBALS['a'], 'Bad::f'));
set_error_handler(function ($n, $m) { throw new Exception($m); }); class Z { function f() { call_user_func('self::g'); } static function g() { echo 'g'; } }
t(fn() => (new Z)->f());
