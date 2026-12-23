<?php
class L { static function a($c) { echo __METHOD__, static::class, $c, "\n"; } function b($c) { echo __METHOD__, $c, "\n"; } function __call($n, $a) { echo $n, "\n"; } static function __callStatic($n, $a) { echo "st$n\n"; } function __invoke($c) { echo "inv\n"; } }
class M extends L {}
function fnn($c) { echo "f$c\n"; }
spl_autoload_register('L::a'); spl_autoload_register(['M', 'a']); $l = new L; spl_autoload_register([$l, 'b']); spl_autoload_register([$l, 'nope']); spl_autoload_register('L::nope'); spl_autoload_register($l); spl_autoload_register('FNN'); spl_autoload_register(); spl_autoload_register('spl_autoload', false, true);
spl_autoload_register($f = fn($c) => print("cl\n"), true, true); spl_autoload_register(fnn(...)); spl_autoload_register([$l, 'NOPE']);
var_dump(count($x = spl_autoload_functions())); foreach ($x as $y) echo is_array($y) ? (is_object($y[0]) ? 'obj' : $y[0]) . '::' . $y[1] : (is_object($y) ? get_class($y) : $y), "\n";
var_dump(class_exists('\Foo\Bar')); spl_autoload_call('\Xyzzy'); var_dump(class_exists('Foo', false));
foreach ($x as $y) var_dump(spl_autoload_unregister($y)); var_dump(spl_autoload_functions(), spl_autoload_unregister('fnn'));
foreach (['class_implements', 'class_uses', 'class_parents'] as $g) { var_dump($g('Nope'), $g('Nope', false), $g('M')); }
spl_autoload_register(function ($c) { throw new Exception("no $c"); }); try { class_implements('Zed'); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
try { spl_autoload_register('spl_autoload_call'); } catch (Error $e) { echo $e->getMessage(), "\n"; } try { spl_autoload_register('zork'); } catch (Error $e) { echo $e->getMessage(), "\n"; } try { spl_autoload_unregister('zork'); } catch (Error $e) { echo $e->getMessage(), "\n"; }
var_dump(spl_autoload_unregister('spl_autoload_call'), spl_autoload_extensions(), spl_autoload_extensions('.x,.y'), spl_autoload('Hey'), count(spl_classes()));
foreach ([1, null, []] as $v) try { class_implements($v); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
new Q;
