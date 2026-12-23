<?php
// PHP 8.6 does not count an assignment.
declare(ticks=1);
function t() { echo '.'; } register_tick_function('t'); function id($x) { return $x; } class A { public $p; static $s; }
echo "a\n"; $x = 3; echo "b\n"; $x = 1; $y = 2; $z = id(3); echo "c\n"; $x += 1; echo "d\n"; $x++; echo "e\n"; $arr[] = 1; $arr['k'] = 2; echo "f\n"; $o = new A; $o->p = 1; A::$s = 2; echo "g\n";
[$x, $y] = [1, 2]; echo "h\n"; $r = &$x; echo "i\n"; $n ??= 3; echo "j\n"; @$x = 1; echo "k\n"; ($x = 1); echo "l\n"; { $x = 1; } echo "m\n"; { echo "n\n"; $x = 1; } echo "o\n"; if ($x) { $y = 1; } echo "p\n"; if ($x) { echo "q\n"; $y = 1; } echo "r\n";
for ($i = 0; $i < 2; $i++) { $y = $i; } echo "s\n"; foreach ([1, 2] as $v) $y = $v; echo "t\n"; while ($x) { $x = 0; } echo "u\n"; do { $x = 0; } while ($x); echo "v\n"; switch ($y) { case 2: $x = 1; } echo "w\n"; switch ($y) { case 2: $x = 1; break; } echo "x\n";
try { $x = 1; } catch (Exception) {} echo "y\n"; try { $x = 1; } finally { $y = 1; } echo "z\n"; lab: $x = 1; echo "A\n"; $x = 1; class B {} echo "B\n"; $x = 1; ; echo "C\n"; function f() { $a = 1; $b = 2; return $a + $b; } $x = f(); echo "D\n"; f(); echo "E\n"; $x = 1; function g() {} echo "F\n"; $f = function () { $a = 1; }; $f(); echo "G\n"; $x = 1; unset($x); echo "H\n"; declare(ticks=2) { $x = 1; $y = 2; echo "I\n"; echo "J\n"; } echo "K\n"; $x = 1; ?>
html
<?php $x = 1; $y = 2;
