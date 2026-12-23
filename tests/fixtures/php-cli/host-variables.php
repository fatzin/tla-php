<?php

class P { public string $t = "\xe9"; private $p = "\xe9"; public array $l = ["\xe9"]; public int $n = 3; }
$a = "\xe9"; $b = [&$a, 'k' => [&$a]]; $c = $b; mb_convert_variables('UTF-8', 'ISO-8859-1', $c); var_dump($a, $b, $c);
$in = ["\xe9"]; $b = [&$in]; mb_convert_variables('UTF-8', 'ISO-8859-1', $b); var_dump($in, $b);
$p = new P; $r = &$p->t; mb_convert_variables('UTF-8', 'ISO-8859-1', $p); var_dump($p, $r);
$x = "\xe9"; $y = &$x; mb_convert_variables('UTF-8', 'ISO-8859-1', $y); var_dump($x);
$q = new P; $w = [$q, $q]; mb_convert_variables('UTF-8', 'ISO-8859-1', $w); var_dump($w);
