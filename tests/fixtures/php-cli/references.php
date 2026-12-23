<?php

// References to variables, properties with types, elements and what methods return.

class Test
{
    public int $i = 1;
    public ?string $s = null;
    public static int $n = 5;
    public float $f = 1.5;
    public int|string $u = 1;
    public array $list = [];
    public $any;
}
$t = new Test();
$r =& $t->i;
$r = "42";
var_dump($t);
try {
    $r = "x";
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
try {
    $t->f =& $t->i;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$n =& Test::$n;
$n += 1.0;
var_dump(Test::$n);
try {
    $n = [];
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$n = PHP_INT_MAX;
try {
    $n++;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
foreach ($t as $k => &$v) {
    if (is_int($v)) {
        $v = "7";
    }
}
unset($v);
var_dump($t);
$x =& $t->s;
try {
    $x[] = 1;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
try {
    settype($r, "array");
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
var_dump($r);
class M
{
    private $d = ['a' => 1];
    function &__get($n)
    {
        echo "get {$n}\n";
        return $this->d[$n];
    }
    function __set($n, $v)
    {
        echo "set {$n}\n";
        $this->d[$n] = $v;
    }
}
$m = new M();
$p =& $m->a;
$p++;
$m->b[] = 5;
$m->c['x']['y'] = 1;
var_dump($m);
try {
    $m->zz =& $p;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
class V
{
    function __get($n)
    {
        return [1];
    }
}
$v = new V();
$v->q[] = 2;
$w =& $v->q;
$w = 3;
var_dump($v);
foreach (new ArrayIterator([1, 2]) as $k => $v) {
    echo "{$k}={$v} ";
}
try {
    foreach (new ArrayObject([1, 2]) as &$v) {
        $v++;
    }
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
unset($v);
foreach (5 as &$v) {
}
unset($v);
foreach ($undefined as &$v) {
}
unset($v);
function &gen(array &$a)
{
    foreach ($a as $k => &$v) {
        yield $k => $v;
    }
}
$a = [1, 2, 3];
foreach (gen($a) as &$v) {
    $v *= 2;
}
unset($v);
print_r($a);
$src = ['k' => [1, 2], 5];
['k' => [, &$ref], 0 => $five] = $src;
$ref = 'changed';
print_r($src);
function g()
{
    global $glob;
    $glob = 3;
    static $c = 0;
    return ++$c;
}
g();
g();
var_dump($glob, g());
$arr = [[1], [2]];
foreach ($arr as $i => &$row) {
    $row[] = $i;
    if ($i === 0) {
        $arr[] = [9];
    }
}
unset($row);
echo json_encode($arr), "\n";
$name = 'dyn';
${$name} = 5;
${'a b'} = 6;
var_dump($dyn, ${'a b'}, $GLOBALS['a b']);
$GLOBALS['new'] = 1;
var_dump($new);
unset($GLOBALS['new']);
var_dump(isset($new));
$str = 'abc';
try {
    $q =& $str[0];
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$ao = new ArrayObject();
try {
    $ao[0] =& $str;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
