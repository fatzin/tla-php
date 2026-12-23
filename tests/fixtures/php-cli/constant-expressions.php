<?php

// Properties in constant expressions, callables of magic methods, and the lines and arguments of a trace.

class A
{
    public $prop = 42;
}
enum E : string
{
    case X = 'x';
}
const EV = E::X->value;
echo EV, "\n";
class CC
{
    const V = E::X->name;
}
echo CC::V, "\n";
try {
    eval('const A_prop = (new A)->prop;');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
function foo($prop = (new A())->prop)
{
}
try {
    foo();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
function goo($prop = (new A())?->prop)
{
}
try {
    goo();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
class Bx
{
}
try {
    eval('const B_prop = (new A)->{new Bx};');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    (new A())->{new Bx()};
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
function sv()
{
    static $q = (new A())->prop;
    var_dump($q);
}
try {
    sv();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
function inc(&$x)
{
    $x++;
}
class Proxy
{
    function __call($name, $args)
    {
        echo "{$name}\n";
        call_user_func_array('inc', $args);
    }
}
$arg = 1;
$args = [&$arg];
$proxy = new Proxy();
call_user_func_array([$proxy, 'bar'], $args);
call_user_func_array([$proxy, 'bar'], [&$arg]);
var_dump($arg);
class LA
{
    static function test()
    {
        echo "A\n";
    }
    static function __callStatic($n, $a)
    {
        echo static::class, "\n";
    }
}
class LB extends LA
{
    static function test()
    {
        echo "B\n";
    }
    static function __callStatic($n, $a)
    {
        parent::__callStatic($n, $a);
        call_user_func_array('parent::__callStatic', [$n, $a]);
        parent::foo();
        call_user_func_array('parent::foo', $a);
        call_user_func_array(['parent', 'foo'], $a);
    }
}
LB::foo();
function thr()
{
    throw new Exception();
}
try {
    ('thr')();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
class Th
{
    function __construct()
    {
        throw new Exception();
    }
    static function s()
    {
        throw new Exception();
    }
}
try {
    new Th();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
try {
    new Th();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
try {
    thr();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
try {
    $x = 5;
    echo thr(...)();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
function tst($a, ...$rest)
{
    debug_print_backtrace();
    throw new Exception('T');
}
try {
    tst(1, 2, x: 3, y: 4);
} catch (Exception $e) {
    var_dump($e->getTrace());
    echo $e->getTraceAsString(), "\n";
}
function dd($a = SOME, $b = 'b')
{
}
try {
    dd(b: 'B');
} catch (Error $e) {
    echo $e->getTraceAsString(), "\n";
}
function t2($a = null, &$b = null)
{
    $b++;
}
$ary = ['b' => 0];
t2(...new ArrayIterator($ary));
function nonR($bar): void
{
}
(function () {
    var_dump('x' |> 'nonR' |> strlen(...));
})();
