<?php

// The iterators and structures of SPL.

$rii = new RecursiveIteratorIterator(new RecursiveArrayIterator(['a' => 1, 'b' => [2, 'c' => [3, 4], []], 'd' => 5]), 1);
foreach ($rii as $k => $v) {
    echo $rii->getDepth(), " {$k}=>", is_array($v) ? 'arr' : $v, "\n";
}
foreach (new RecursiveIteratorIterator(new RecursiveArrayIterator([1, [2, [3]]])) as $k => $v) {
    echo "{$k}=>{$v}\n";
}
foreach (new RecursiveIteratorIterator(new RecursiveArrayIterator([1, [2, [3]]]), 2) as $k => $v) {
    echo "{$k}=>", json_encode($v), "\n";
}
foreach (new RecursiveTreeIterator(new RecursiveArrayIterator(['a' => 'x', 'b' => 'y', 'z' => 'w'])) as $k => $v) {
    echo "[{$k}] => {$v}\n";
}
$c = new CachingIterator(new ArrayIterator(['x', 'y', 'z']));
foreach ($c as $v) {
    echo $v, $c->hasNext() ? ',' : "\n";
}
foreach (new LimitIterator(new InfiniteIterator(new ArrayIterator([1, 2, 3])), 1, 7) as $k => $v) {
    echo "{$k}{$v} ";
}
$ap = new AppendIterator();
$ap->append(new ArrayIterator([1, 2]));
$ap->append(new ArrayIterator([]));
$ap->append(new ArrayIterator([3]));
foreach ($ap as $k => $v) {
    echo $ap->getIteratorIndex(), ":{$k}=>{$v} ";
}
echo "\n";
var_dump($ap->current(), $ap->valid());
$m = new MultipleIterator(MultipleIterator::MIT_KEYS_ASSOC);
$m->attachIterator(new ArrayIterator([1, 2, 3]), 'a');
$m->attachIterator(new ArrayIterator([4, 5]), 'b');
foreach ($m as $k => $v) {
    echo json_encode([$k, $v]);
}
echo "\n";
echo implode(',', iterator_to_array(new CallbackFilterIterator(new ArrayIterator(range(1, 10)), fn($v, $k, $i) => $v % 3 == 0), false)), "\n";
echo json_encode(iterator_to_array(new RegexIterator(new ArrayIterator(['apple', 'bob', 'avocado']), '/^a/'))), json_encode(iterator_to_array(new RegexIterator(new ArrayIterator(['a1', 'b', 'a22']), '/a(\d+)/', RegexIterator::GET_MATCH))), "\n";
$h = new SplMinHeap();
foreach ([5, 1, 9, 3, 7, 2, 8] as $x) {
    $h->insert($x);
}
foreach ($h as $k => $x) {
    echo "{$k}:{$x} ";
}
echo count($h), "\n";
$q = new SplPriorityQueue();
foreach (['lo' => 1, 'hi' => 9, 'mid' => 5, 'mid2' => 5, 'mid3' => 5] as $n => $p) {
    $q->insert($n, $p);
}
while (!$q->isEmpty()) {
    echo $q->extract(), ' ';
}
echo "\n";
class TH extends SplHeap
{
    protected function compare($a, $b): int
    {
        return strlen($a) - strlen($b);
    }
}
$t = new TH();
foreach (['aaa', 'b', 'cc', 'dddd'] as $x) {
    $t->insert($x);
}
echo implode(',', iterator_to_array($t, false)), "\n";
$l = new SplDoublyLinkedList();
foreach ([1, 2, 3] as $x) {
    $l->push($x);
}
$l->add(1, 'n');
foreach ($l as $k => $v) {
    echo "{$k}=>{$v} ";
    foreach ($l as $w) {
        echo $w;
    }
}
$l->setIteratorMode(SplDoublyLinkedList::IT_MODE_DELETE);
foreach ($l as $k => $v) {
    echo "{$k}=>{$v} ";
}
echo count($l), "\n";
$s = new SplStack();
$s->push(1);
$s->push(2);
foreach ($s as $k => $v) {
    echo "{$k}=>{$v} ";
}
for ($s->rewind(); $s->valid(); $s->next()) {
    echo $s->current();
}
echo "\n";
$o = new ArrayObject(['b' => 1, 'a' => ['x' => 1]]);
$o['a']['y'] = 2;
$o['n'][] = 3;
$o[] = 4;
$o->ksort();
foreach ($o as $k => $v) {
    echo $k, json_encode($v);
    if ($k === 'a') {
        unset($o['b']);
    }
}
echo count($o), json_encode($o), isset($o['zz']) ? 1 : 0, "\n";
$it = $o->getIterator();
$it['new'] = 1;
echo count($o), "\n";
foreach ($it as $k => $v) {
    if ($k === 'new') {
        $it['more'] = 1;
    }
    echo $k, ' ';
}
echo "\n";
$st = new SplObjectStorage();
$a1 = new stdClass();
$st[$a1] = 'info';
$st[new stdClass()] = 2;
foreach ($st as $i => $ob) {
    echo $i, get_class($ob), $st[$ob], "\n";
}
echo count($st), isset($st[$a1]) ? 'y' : 'n', "\n";
unset($st[$a1]);
echo count($st), "\n";
$f = SplFixedArray::fromArray([1, 2, 3]);
$sum = 0;
foreach ($f as $v) {
    $sum += $v;
}
echo $sum, $f->getSize(), json_encode($f->toArray()), "\n";
print_r($f);
function gg()
{
    yield 1;
    yield 2;
}
foreach (new IteratorIterator(gg()) as $v) {
    echo $v;
}
echo "\n";
foreach (new NoRewindIterator(gg()) as $v) {
    echo $v;
}
echo "\n";
class RD implements IteratorAggregate
{
    function getIterator(): Iterator
    {
        return new ArrayIterator([1, 2]);
    }
}
foreach (new IteratorIterator(new RD()) as $v) {
    echo $v;
}
echo iterator_count(new RD()), "\n";
try {
    (new EmptyIterator())->current();
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
