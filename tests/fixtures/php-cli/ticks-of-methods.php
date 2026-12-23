<?php
$a; $a->b; $a['x']; $$a; (function () { $q; echo "in\n"; })();
class T { public function __call($n, $a) { echo "call $n ", count($a), "\n"; } public function m() { echo "m\n"; } }
$o = new T; $c = [$o, 'magic'];
register_tick_function($c, 1, 2); register_tick_function([$o, 'm']); register_tick_function([$o, 'other']);
declare(ticks=1);
echo "one\n";
unregister_tick_function([$o, 'other']);
unregister_tick_function($c);
echo "two\n";
unregister_tick_function([new T, 'm']);
echo "three\n";
unregister_tick_function([$o, 'm']);
echo "four\n";
