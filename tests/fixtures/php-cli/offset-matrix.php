<?php

// Every kind of offset on every kind of container, in every way to use it.

class Log implements ArrayAccess {
    function offsetSet($o, $v): void { echo 'S(', show($o), ',', show($v), ') '; }
    function offsetGet($o): mixed { echo 'G(', show($o), ') '; return 5; }
    function offsetUnset($o): void { echo 'U(', show($o), ') '; }
    function offsetExists($o): bool { echo 'E(', show($o), ') '; return true; }
}
class Sub extends ArrayObject {
    function offsetSet($o, $v): void { echo 'S(', show($o), ',', show($v), ') '; }
    function offsetGet($o): mixed { echo 'G(', show($o), ') '; return 5; }
    function offsetUnset($o): void { echo 'U(', show($o), ') '; }
    function offsetExists($o): bool { echo 'E(', show($o), ') '; return true; }
}
function show($v) { return is_object($v) ? get_class($v) . ($v instanceof ArrayObject ? json_encode($v->getArrayCopy(), JSON_PARTIAL_OUTPUT_ON_ERROR) : '') : (is_resource($v) ? 'res' : (is_float($v) ? var_export($v, true) : json_encode($v, JSON_PARTIAL_OUTPUT_ON_ERROR))); }
set_error_handler(function ($l, $m) { echo "[$l $m] "; return true; });
$containers = ['null' => fn () => null, 'false' => fn () => false, 'true' => fn () => true, 'int' => fn () => 4, 'float' => fn () => 5.5, 'empty' => fn () => '', 'str' => fn () => 'string', 'arr' => fn () => [], 'arr2' => fn () => [7, 'k' => [1, 'q' => 2], '' => 3], 'std' => fn () => new stdClass, 'ao' => fn () => new ArrayObject, 'ao2' => fn () => new ArrayObject([7, 'k' => 1]), 'log' => fn () => new Log, 'sub' => fn () => new Sub, 'res' => fn () => STDERR];
$offsets = [null, false, true, 4, -4, 5.5, 6.0, -13.5, 1e50, NAN, '7', '-1', '8.5', '9.0', '2e3', '20a', '0x14', ' 1', '1 ', 'k', '', [], STDERR, new stdClass, new Log];
$ops = [
 'read' => function ($c, $o) { return $c[$o]; },
 'write' => function ($c, $o) { $c[$o] = 5; return $c; },
 'write2' => function ($c, $o) { return $c[$o] = 'xy'; },
 'op' => function ($c, $o) { $c[$o] += 20; return $c; },
 'coal' => function ($c, $o) { return $c[$o] ?? 'def'; },
 'coalass' => function ($c, $o) { $c[$o] ??= 9; return $c; },
 'isset' => function ($c, $o) { return isset($c[$o]); },
 'empty' => function ($c, $o) { return empty($c[$o]); },
 'ref' => function ($c, $o) { $r = &$c[$o]; $r = 100; return $c; },
 'unset' => function ($c, $o) { unset($c[$o]); return $c; },
 'inc' => function ($c, $o) { $c[$o]++; return $c; },
 'nread' => function ($c, $o) { return $c[$o][$o]; },
 'nwrite' => function ($c, $o) { $c[$o][$o] = 5; return $c; },
 'nop' => function ($c, $o) { $c[$o][$o] += 5; return $c; },
 'nisset' => function ($c, $o) { return isset($c[$o][$o]); },
 'nempty' => function ($c, $o) { return empty($c[$o][$o]); },
 'ncoal' => function ($c, $o) { return $c[$o][$o] ?? 'def'; },
 'nunset' => function ($c, $o) { unset($c[$o][$o]); return $c; },
 'list' => function ($c, $o) { [$o => $q] = $c; return $q; },
];
$appends = [
 'a' => function ($c) { $c[] = 1; return $c; }, 'aa' => function ($c) { $c[][] = 1; return $c; }, 'aop' => function ($c) { $c[] .= 'x'; return $c; }, 'aref' => function ($c) { $r = &$c[]; $r = 3; return $c; }, 'akey' => function ($c) { $c[]['k'] = 1; return $c; }, 'acoal' => function ($c) { $c['z'][] = 1; return $c; },
];
foreach ($containers as $cn => $make) {
    foreach ($offsets as $on => $o) foreach ($ops as $name => $op) {
        echo $cn, '[', show($o), "] $name: ";
        try { echo show($op($make(), $o)), "\n"; } catch (Throwable $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    }
    foreach ($appends as $name => $op) { echo "$cn $name: "; try { echo show($op($make())), "\n"; } catch (Throwable $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; } }
}
