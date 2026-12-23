<?php
// PHP 8.6 does not count a class or function after an assignment either.
function t() { echo '.'; } register_tick_function('t'); function id($x) { return $x; }
declare(ticks=2); echo 0; echo 1; echo 2; $x = 5; echo 3; echo 4; echo 5; echo "|";
declare(ticks=3) { echo 0; echo 1; $x = 1; echo 2; echo 3; echo 4; echo 5; } echo "|\n";
declare(ticks=1); echo "a"; $x = 1; class B {} echo "b"; $x = 1; function g() {} echo "c"; $x = 1; class C extends B {} echo "d"; $x = 1; interface I {} echo "e"; $x = 1; use Foo\Bar; echo "f"; $x = 1; if (true) { class D {} } echo "g"; if (true) { $x = 1; class E {} } echo "h"; if (true) { $x = 1; function h() {} } echo "i";
$x = 1; class F {} class G {} echo "j"; $x = 1; ; class H {} echo "k"; { $x = 1; } class J {} echo "l"; $x = 1; const Q = 1; echo "m"; function k() { $x = 1; function k2() {} echo "n"; $x = 1; class K2 {} echo "o"; } k(); echo "p"; $x = 1; goto z; z: echo "q"; $x = 1; w: class W {} echo "r"; if ($x) { $x = 1; } class Y {} echo "s"; for (;$x;) { $x = 0; } class Z {} echo "t"; echo "u"; class AA {} echo "v";
