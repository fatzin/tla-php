<?php
declare(ticks=1);
function t() { echo '.'; } register_tick_function('t'); function id($x) { return $x; }
echo "1 ", 2, "\n"; $a = $b = 3; unset($a, $b); echo "u\n"; const X = 1, Y = 2; echo "c\n"; ;;; echo "n\n";
class A {} echo "A\n"; class B extends A {} echo "B\n"; interface I {} class C implements I {} echo "C\n"; trait T { public $z; } class D { use T; } echo "D\n"; enum E { case A; } echo "E\n"; function late() { function inner() {} echo "l\n"; } late();
switch (id(1)) { case 1: echo "s\n"; } echo "a\n"; switch (2) { case 1: echo "no"; case 2: echo "two\n"; default: echo "d\n"; } echo "b\n"; switch ($q = 1) {} echo "e\n";
if (id(0)) echo 1; elseif (id(1)) { echo "ei\n"; } echo "z\n"; if (id(1)) {} echo "y\n"; while (id(0)); echo "w\n"; do { echo "do\n"; } while (id(0)); foreach ([1, 2] as $v): echo $v; endforeach; echo "\n";
try { throw new Exception; } catch (Exception) { echo "x\n"; } echo "k\n"; { echo "block\n"; } echo "g\n"; goto end; echo "skipped"; end: echo "end\n";
$f = function () { echo "f\n"; global $g, $h; static $i = 1, $j = 2; }; $f(); $h = fn () => id(1); $h(); echo match (true) { default => "m\n" }; "text"; id(1); ?>
html
<?php echo "p\n"; declare(ticks=0); echo "none\n"; declare(ticks=2); echo 1; echo 2; echo 3; echo "\n"; eval('echo "eval\n"; echo "eval2\n";'); echo "last\n"; return;
