<?php
// Which loaders count as the same one. PHP 8.6 compares what `f(...)` calls.
function fnn($c) {} function gnn($c) {}
class L { static function a($c) {} function b($c) {} function __invoke($c) {} function __call($n, $x) {} static function __callStatic($n, $x) {} }
$l = new L; $l2 = new L; $f = fnn(...); $g = fnn(...);
$pairs = ['str/fcc' => ['fnn', fnn(...)], 'fcc/str' => [fnn(...), 'fnn'], 'fcc/fcc' => [$f, $g], 'fcc/same' => [$f, $f], 'fromCallable' => ['fnn', Closure::fromCallable('fnn')], 'other' => ['fnn', gnn(...)], 'static' => ['L::a', L::a(...)], 'static arr' => [['L', 'a'], L::a(...)], 'method' => [[$l, 'b'], $l->b(...)], 'method2' => [$l->b(...), $l->b(...)], 'method other' => [[$l2, 'b'], $l->b(...)], 'invoke' => [$l, $l->__invoke(...)], 'inv2' => [[$l, '__invoke'], $l], 'magic' => [[$l, 'zz'], $l->zz(...)], 'magic2' => [$l->zz(...), $l->zz(...)], 'magic3' => [$l->zz(...), $l->yy(...)], 'closure' => [function ($c) {}, function ($c) {}], 'str/str' => ['fnn', 'FNN']];
foreach ($pairs as $n => [$a, $b]) { spl_autoload_register($a); spl_autoload_register($b); echo $n, ' ', count(spl_autoload_functions()); spl_autoload_unregister($b); echo ' ', count(spl_autoload_functions()); foreach (spl_autoload_functions() as $x) spl_autoload_unregister($x); echo ' ', count(spl_autoload_functions());
 echo "\n"; }
var_dump(fnn(...) == fnn(...), $f == $g, $l->b(...) == $l->b(...), $l->b(...) == $l2->b(...), fnn(...) == gnn(...), fnn(...) == Closure::fromCallable('fnn'));
