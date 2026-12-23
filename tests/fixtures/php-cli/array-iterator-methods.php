<?php
// The methods of ArrayIterator that PHP 8.6 calls deprecated.
class S extends ArrayIterator { function getFlags(): int { echo "own "; return parent::getFlags(); } }
class R2 extends ArrayIterator {}
$do = function ($n, $c) { echo "$n: "; try { $c(); } catch (Throwable $e) { echo get_class($e), $e->getMessage(); } echo "\n"; };
foreach (['ArrayIterator', 'RecursiveArrayIterator', 'S', 'R2', 'ArrayObject'] as $k) { $o = new $k([3, 1, 2]); foreach (['asort' => [], 'getFlags' => [], 'ksort' => [], 'natcasesort' => [], 'natsort' => [], 'serialize' => [], 'setFlags' => [0], 'uasort' => ['strcmp'], 'uksort' => ['strcmp'], 'unserialize' => ['x:i:0;a:0:{};m:a:0:{}'], 'count' => [], 'getArrayCopy' => []] as $m => $a) $do("$k::$m", fn () => $o->$m(...$a)); }
$o = new ArrayIterator([1]); $s = serialize($o); echo $s, "\n"; unserialize($s); $do('cuf', fn () => call_user_func([$o, 'getFlags'])); $do('fcc', fn () => $o->getFlags(...)()); $do('refl', fn () => (new ReflectionMethod($o, 'getFlags'))->invoke($o));
var_dump((new ArrayObject([1]))->getIterator()); clone $o;
