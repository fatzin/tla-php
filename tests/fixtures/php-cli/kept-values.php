<?php
date_default_timezone_set('UTC');
class Tagged extends SplObjectStorage { public string $tag = 't'; protected int $n = 1; }
$q = new SplPriorityQueue(); $q->insert('a', 1); $q->insert('b', 2);
$h = new SplMinHeap(); $h->insert(3); $h->insert(1);
$l = new SplQueue(); $l[] = 1; $l[] = 'x';
$s = new Tagged(); $s[$o = new stdClass()] = [5]; $s->tag = 'mine';
foreach ([$q, $h, $l, $s, new ArrayObject([1]), SplFixedArray::fromArray([1, 2])] as $value) {
    echo $text = serialize($value), "\n";
    $back = unserialize($text);
    echo $back::class, ' ', count($back), ' ', serialize($back) === $text ? 'same' : 'other', "\n";
}
try { unserialize('O:16:"SplObjectStorage":1:{i:0;i:1;}'); } catch (Exception $e) { echo $e::class, ': ', $e->getMessage(), "\n"; }
foreach (['EST', 'UTC', 'Europe/Paris', '+02:00'] as $zone) echo serialize(new DateTimeZone($zone)), "\n";
echo date('c', strtotime('26th Nov', 1134340285)), ' ', date('c', strtotime('26 Nov 10:15', 1134340285)), ' ', date('c', strtotime('+1 day', 1134340285)), ' ', date('c', strtotime('10:00 +02:00', 1134340285)), "\n";
echo (new DateTime('26 November'))->format('m-d H:i:s'), ' ', date_create('UTC')->getTimezone()->getName(), "\n";
echo (new DateTimeImmutable('1850-04-01', new DateTimeZone('Europe/Paris')))->modify('+1 day')->format('Y-m-d H:i:s e'), "\n";
foreach ([2.5, -2.5, 3.5] as $number) echo round($number, 0, PHP_ROUND_HALF_EVEN), ' ', round($number, mode: PHP_ROUND_HALF_ODD), "\n";
$list = ['a' => 1, 'b' => 2]; $list['c'] = &$list['a'];
echo $text = serialize($list), "\n";
$back = unserialize($text); $back['c'] = 9; echo json_encode($back), "\n";
$one = (object) ['5' => 'five', 'n' => 1]; $one->self = $one; $one->again = &$one->n;
echo $text = serialize($one), "\n";
$back = unserialize($text); $back->again = 4; echo $back->n, $back->{'5'}, $back->self === $back ? 'same' : 'other', "\n";
enum Kind: string { case A = 'a'; }
var_dump(unserialize(serialize([Kind::A, Kind::A])));
