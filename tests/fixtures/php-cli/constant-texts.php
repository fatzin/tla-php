<?php

// Values of constants, properties and parameters as Reflection writes them.

class A { const T = true; const F = false; const N = null; const S = 'x'; const L = 1.0; public $p = true; public $q = false; public static $z = false; function m($a = true, $b = false, $c = null, $d = 1.0, $e = 'long text of more than fifteen', $f = [1, true], $g = PHP_INT_SIZE) {} }
define('F', false); const O = new stdClass; const LONG = 'a long text of more than fifteen letters'; const DEEP = 1.0; const NL = "a\nb";
echo new ReflectionClass('A');
foreach (['T', 'F', 'N', 'S', 'L'] as $c) echo new ReflectionClassConstant('A', $c);
foreach (['F', 'O', 'LONG', 'DEEP', 'NL', 'false', 'M_PI', 'PHP_EOL', 'NAN', 'E_STRICT'] as $c) try { echo new ReflectionConstant($c); } catch (Throwable $e) { echo get_class($e), $e->getMessage(), "\n"; }
