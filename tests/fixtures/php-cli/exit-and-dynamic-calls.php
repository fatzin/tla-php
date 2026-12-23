<?php

// exit() is a function; some functions may not be called by a name in a variable; what names of functions mean.

function t($f) { try { $f(); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), "\n", $e->getTraceAsString(), "\n"; } }
t(function () { exit(new stdClass); });
t(function () { exit([]); });
t(function () { die(a: 1); });
t(function () { exit(1, 2); });
t(function () { exit(...[1, 2]); });
t(function () { $f = 'exit'; $f([]); });
t(function () { $f = 'die'; $f([]); });
t(function () { call_user_func('exit', []); });
t(function () { array_map('exit', [[]]); });
var_dump(function_exists('exit'), function_exists('die'), is_callable('exit'), is_callable('die'));
var_dump((new ReflectionFunction('exit'))->getName());
foreach (['extract', 'compact', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'func_num_args'] as $n) { t(function () use ($n) { $n([]); }); t(function () use ($n) { call_user_func($n, []); }); t(function () use ($n) { array_map($n, [[]]); }); }
t(function () { (extract(...))([]); });
class DI { public $v; function __construct($v) { $this->v = $v; } function __debugInfo() { return $this->v; } }
print_r(new DI(null)); var_export(new DI(null)); echo "\n";
t(function () { $f = 'A::b'; $f(); });
t(function () { $f = '\foo\bar'; $f(); });
class NS { function m() { } }
t(function () { $f = 'NS::m'; $f(); });
t(function () { $f = ['NS', 'm']; $f(); });
t(function () { call_user_func(['NS', 'm']); });
t(function () { $n = 'NS'; $n::m(); });
t(function () { $m = 5; (new NS)->$m(); });
t(function () { exit(null); });
