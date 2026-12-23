<?php
function t($a = '') { echo "[t$a]"; }
declare(ticks=1);
register_tick_function('t', 1);
echo 1, 2; $x = 3;
if ($x) { echo 'a'; foreach ([1, 2] as $y) { echo $y; } } else { echo 'b'; }
function f() { echo 'in'; return 5; } f();
class A { static function s() { echo '{s}'; } function __call($n, $a) { echo "<$n>"; } static function __callStatic($n, $a) {} function m() { echo 'm'; } }
$o = new A; register_tick_function([$o, 'm']); register_tick_function([$o, 'zz'], 7); register_tick_function('A::s');
echo "x"; unregister_tick_function([$o, 'm']); echo 'y'; unregister_tick_function([$o, 'zz']); unregister_tick_function(['A', 's']); unregister_tick_function([new A, 'm']);
; $c = fn() => 1; echo "\n";
switch (1) { case 1: echo 'c'; break; } while ($x-- > 1) echo 'w'; for ($i = 0; $i < 2; $i++); do { echo 'd'; } while (0); try { echo 'try'; throw new Exception; } catch (Exception $e) { echo 'catch'; } finally { echo 'fin'; }
?>
html
<?php declare(ticks=3) { echo 1; echo 2; echo 3; echo 4; echo 5; } echo 'z'; echo 'z'; { echo 'q'; } const Q = 1; static $st = 1; global $gg; unset($x);
unregister_tick_function('t'); try { register_tick_function('nope'); } catch (TypeError $e) { echo $e->getMessage(); } echo "end\n"; register_tick_function(function () { static $n = 0; echo $n++; if ($n > 3) return; $z = 1; }); $q = 1; $r = 2; 
$k = 5; function g() { static $a = 1, $b = 2; global $c, $d; if ($a) { echo 'g'; } elseif ($b) {} else { return 1; } unset($a, $b); $f = function () { echo 'cl'; return 1; }; $f(); switch ($b ?? 1) { default: echo 'dd'; } if (1) { function h() { echo 'h'; } } h(); } g(); try { echo 'T'; } finally { echo 'F'; }
