<?php

// When a generator is done, and which number its object had.

$l = (function () {
    yield 1;
})();
var_dump($l);
var_dump(new stdClass());
function r()
{
    return 42;
    yield 24;
}
var_dump(r()->getReturn());
var_dump(new stdClass());
function f()
{
    yield 1;
    throw new Exception('x');
}
$f = f();
try {
    foreach ($f as $_) {
    }
} catch (Exception $e) {
}
var_dump(new stdClass());
function run()
{
    global $k;
    try {
        $k->next();
    } catch (Error $e) {
    }
    yield 1;
}
$k = run();
foreach ($k as $v) {
}
var_dump(new stdClass());
$f = SplFixedArray::fromArray([1, 2, 3]);
$sum = 0;
foreach ($f as $v) {
    $sum += $v;
}
echo $sum, "\n";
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
