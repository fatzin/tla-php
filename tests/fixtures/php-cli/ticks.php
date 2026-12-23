<?php
function t(...$a) { static $n = 0; echo '[', ++$n, $a ? ' ' . implode(',', $a) : '', ']'; }
var_dump(register_tick_function('t', 'x', 2)); echo "before\n";
declare(ticks=1);
$a = 1; echo "a\n"; ; if ($a) { echo "if\n"; } else echo "never\n";
for ($i = 0; $i < 2; $i++) echo "loop$i\n";
function g() { echo "in g\n"; return 5; } g(); class K { const A = 1; public $p; function m() { $x = 1; unset($x); return $x ?? 2; } } (new K)->m();
unset($a); label: switch (1) { case 1: echo "case\n"; break; } try { echo "try\n"; } finally { echo "fin\n"; }
unregister_tick_function('t'); echo "none\n";
declare(ticks=3) { register_tick_function('t'); echo 1; echo 2; echo 3; echo 4; echo 5; } echo "\nafter\n"; echo "x\n"; echo "y\n";
class M { function tick() { echo '<', __FUNCTION__, '>'; $q = 1; $r = 2; } static function s() { echo '<s>'; } } $m = new M;
unregister_tick_function('t'); register_tick_function([$m, 'tick']); register_tick_function('M::s'); $f = function () { echo '<c>'; }; register_tick_function($f); echo "\nobj\n";
unregister_tick_function([$m, 'tick']); unregister_tick_function('M::s'); unregister_tick_function($f); echo "\nend\n";
try { register_tick_function('nope'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; } var_dump(unregister_tick_function('t'));
register_tick_function(function () { throw new Exception('tick'); }); 
