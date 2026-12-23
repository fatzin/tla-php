<?php

// Before PHP 8.5 a period shows its own properties before those of a subclass, and keeps the objects in it.
class My extends DatePeriod { public int $prop = 3; }
$own = new My(new DateTime('2012-07-01 UTC'), new DateInterval('P7D'), 4);
var_dump(array_keys(get_object_vars($own)), json_encode($own)); var_dump((array) $own); var_export($own); echo serialize($own);
class P extends DatePeriod { public int $prop = 3; protected $q = 1; public $u; }
class T extends DateTime { public int $prop = 3; }
class I extends DateInterval { public int $prop = 3; }
class Z extends DateTimeZone { public int $prop = 3; }
$objects = [new P(new DateTime('2012-07-01 UTC'), new DateInterval('P7D'), 4), new T('2012-07-01 UTC'), new I('P1D'), new Z('UTC')];
$objects[0]->dyn = 5;
foreach ($objects as $o) {
    echo get_class($o), "\n";
    echo ' vars ', implode(' ', array_keys(get_object_vars($o))), "\n cast ", str_replace("\0", '~', implode(' ', array_keys((array) $o))), "\n json ", implode(' ', array_keys(json_decode(json_encode($o), true))), "\n";
    $l = []; foreach ($o as $k => $v) { $l[] = $k; } echo ' loop ', implode(' ', $l), "\n";
    echo ' ser ', str_replace("\0", '~', serialize($o)), "\n";
    var_dump($o);
}
var_dump($objects[0]); var_export($objects[0]); print_r($objects[0]); $c = clone $objects[0]; var_dump($c == $objects[0]); var_dump($c);

function ids($o) { ob_start(); var_dump($o); preg_match_all('/#(\d+)/', ob_get_clean(), $m); echo implode(' ', $m[1]), "\n"; }
$p = new DatePeriod(new DateTime('2012-07-01 UTC'), new DateInterval('P7D'), 4);
ids($p); ids($p); ids($p); $x = new stdClass; var_dump($x); ids($p);
$v = get_object_vars($p); ids($p); unset($v); ids($p); $a = (array) $p; ids($p); json_encode($p); ids($p); unset($a); ids($p);
foreach ($p as $d) {} ids($p); serialize($p); ids($p); $c = clone $p; ids($c); ids($p); ids($c);
ids($p); print_r($p, true); ids($p); var_export($p, true); ids($p); var_dump($p == $c); ids($p);
var_dump($p->start === $p->start);
