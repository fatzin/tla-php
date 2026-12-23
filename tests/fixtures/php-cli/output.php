<?php

// What var_dump(), print_r() and var_export() print, and an exception that nobody catches.

enum S : string
{
    case A = 'x';
}
enum U
{
    case Q;
}
class P
{
    private $p = 1;
    protected ?int $q;
    public int $u;
    function __destruct()
    {
        echo static::class, "\n";
    }
}
class C extends P
{
    public $z = [1, 'a' => S::A];
}
class D extends P
{
}
$c = new C();
$c->dyn = -0.0;
$o = (object) ['a' => [], 'o' => null, '5' => U::Q, 'f' => [1.0, NAN, -INF, 1.0E+100, 0.1 + 0.2]];
$r = 1;
$arr = [&$r, 'x' => [true, "a'b\\c\x00d"], 'c' => $c];
$arr['self'] =& $arr;
var_dump($c, $o, $arr);
print_r($c);
print_r($o);
print_r($arr);
echo "\n";
print_r([]);
print_r(1.0);
$rec = new stdClass();
$rec->me = $rec;
$rec->l = [$rec];
var_dump($rec);
print_r($rec);
unset($arr['self']);
$arr2 = [1, [2, []], 'x' => $c, 'e' => S::A, 's' => $o, 'n' => null, 'k\'y' => -5, 'f' => 2.0];
unset($arr2['x']);
var_export($arr2);
echo "\n";
var_export($c);
echo "\n";
var_export(S::A);
echo "\n";
var_export(['a' => ['b' => $c]]);
echo "\n";
var_export(new stdClass());
var_export((object) []);
var_export("a\x00b");
$f = function (int $a, &$b = 2) use ($r): int {
    return 1;
};
var_dump($f, strlen(...), $c instanceof P, fn() => $r);
print_r($f);
class M
{
    function m($x)
    {
        return function () {
            return $this;
        };
    }
}
var_dump((new M())->m(1), (new M())->m(...));
function g()
{
    yield 1;
}
var_dump(g());
print_r(g());
$d = new D();
$a1 = new P();
$keep = [$d];
throw new LogicException('x', 3, new Exception('inner'));
