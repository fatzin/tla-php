<?php
class I extends DateInterval { public int $prop = 3; }
foreach ([new DateInterval('P1DT2H'), new I('P2D'), (new DateTime('2020-01-01'))->diff(new DateTime('2020-02-03'))] as $o) {
    foreach ($o as $k => $v) { echo "$k=", var_export($v, true), ' '; } echo "\n";
}
$i = new DateInterval('P1D');
foreach ($i as $k => &$v) { if ($k === 'd') { $v = 7; } } unset($v); echo $i->format('%d'), "\n"; var_dump($i);
foreach ($i as $k => $v) { if ($k === 'y') { $i->d = 9; } if ($k === 'd') { var_dump($v); } }
foreach (new DateTime('2020-01-01') as $k => $v) { echo "never $k\n"; }

class Moment extends DateTimeImmutable { private $a = 1; protected $b = 2; public $c = 3; }
$s = str_replace('!', "\0", 'O:6:"Moment":6:{s:4:"date";s:26:"2023-03-09 17:03:11.123456";s:13:"timezone_type";i:3;s:8:"timezone";s:3:"UTC";s:4:"!J!a";i:5;s:4:"!*!b";i:6;s:9:"!Moment!a";i:7;}');
var_dump(unserialize($s));
