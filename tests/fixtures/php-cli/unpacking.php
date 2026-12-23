<?php

// Unpacking, pipes and clone() with new values.

function counter()
{
    $n = 0;
    return function () use (&$n) {
        return ++$n;
    };
}
$c = counter();
echo $c(), $c(), $c(), "\n";
class A
{
    const K = 'a';
    static function t()
    {
        return defined('static::OK') ? constant('static::K') . constant('static::OK') : 'no';
    }
    static function __callStatic($n, $a)
    {
        return static::class . $n;
    }
}
class B extends A
{
    const K = 'b';
    const OK = 1;
    static function u()
    {
        return parent::zed();
    }
}
echo A::t(), B::t(), B::u(), "\n";
class C
{
    private function f()
    {
    }
    static function __callStatic($n, $a)
    {
    }
}
class D
{
    function g()
    {
        return is_callable([new C(), 'f']);
    }
}
var_dump((new D())->g());
function gen()
{
    yield '42' => 42;
    yield 'k' => 1;
}
var_dump([...gen()]);
foreach ([null, 5, 'x'] as $v) {
    try {
        var_dump([...$v]);
    } catch (Error $e) {
        echo get_class($e), $e->getMessage(), "\n";
    }
    try {
        max(...$v);
    } catch (Error $e) {
        echo get_class($e), $e->getMessage(), "\n";
    }
}
function ob()
{
    yield new stdClass() => 1;
}
try {
    var_dump([...ob()]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
echo 5 |> (fn($x) => $x + 1) |> strval(...) |> 'strrev', "\n";
class P
{
    function m($x)
    {
        return $x * 2;
    }
    static function s($x)
    {
        return $x . 's';
    }
}
echo 5 |> [new P(), 'm'] |> 'P::s', "\n";
function sq(array &$x)
{
    $x[] = 1;
}
try {
    [1] |> sq(...);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$o = clone new P();
$q = clone $o;
echo get_class($q), "\n";
class R
{
    public function __construct(public readonly int $a, public $b = 2)
    {
    }
    function with($b)
    {
        return clone($this, ['b' => $b, 'a' => 9]);
    }
}
var_dump((new R(1))->with(5));
$arr = array_map(fn($x) => $x |> abs(...), [-1, -2]);
echo json_encode($arr), "\n";
