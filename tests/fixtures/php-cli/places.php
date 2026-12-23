<?php

// unset() of what is not there, goto into blocks, static variables, and properties with hooks.

unset($u[0]);
unset($u[0][0]);
unset($u->a);
unset($u->a->b);
unset($u[0]->c);
$n = null;
unset($n[0], $n[0][0]);
$f = false;
unset($f[0]);
unset($f[0][1]);
$o = new stdClass();
try {
    unset($o[0]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    unset($o[0][0]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
foreach ([true, 1, 'str'] as $x) {
    try {
        unset($x[0]);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        unset($x[0][0]);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
class T
{
    public string $s = 'a';
    public int $i = 1;
}
class Sx
{
    function __toString()
    {
        return 'sx';
    }
}
$t = new T();
$r =& $t->s;
$r = new Sx();
var_dump($t);
try {
    try {
        throw new Exception('q');
    } catch (Exception $r) {
        echo "un\n";
    }
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
var_dump(strlen($t->s) > 5);
$nn = 'i';
$name = new class
{
    function __toString()
    {
        return 'i';
    }
};
var_dump($t->{$name}, $t->{$name});
$t->{$name} = 5;
$q = 'foobar';
try {
    $t->{$name} =& $q;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
var_dump($t);
function &r3(int &$abc): string
{
    return $abc;
}
$a = 123;
var_dump(r3($a), $a);
function st($i)
{
    static $a = $i <= 3 ? st($i + 1) : "Done {$i}";
    var_dump($a);
    return $i;
}
st(0);
st(2);
function br(&$x)
{
    $x = 1;
}
try {
    br($GLOBALS);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$fn = function (&$ref) {
};
try {
    $fn([0, 1][0]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $fn([0, 1]->prop);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $fn("abc"[0]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$fn(st(9));
function fin(): array
{
    try {
        throw new Exception('xxxx');
    } finally {
        return null;
    }
}
try {
    fin();
} catch (Error $e) {
    echo $e->getMessage(), $e->getPrevious()?->getMessage(), "\n";
}
function &nr(array &$in): array
{
    return null;
}
try {
    nr($a2);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
goto a;
e:
goto end;
try {
    a:
    print 1;
    goto b;
    try {
        b:
        print 2;
        goto c;
    } catch (Exception $e) {
        c:
        print 3;
        goto d;
    }
} catch (Exception $e) {
    d:
    print 4;
    goto e;
}
end:
echo "\n";
goto z;
if (0) {
    echo 'no';
} elseif (0) {
    z:
    echo "z\n";
} else {
    echo 'no';
}
goto y;
try {
    echo 'no';
} catch (Exception $e) {
    echo 'no';
    y:
    echo 'y';
} finally {
    echo "fin\n";
}
class Hk
{
    public $v {
        get => $this->v;
        set {
            $this->v = $value;
        }
    }
    public $so {
        set {
            $this->so = $value;
        }
    }
    public $w = 'w';
}
$h = new Hk();
$h->v = [];
try {
    $h->v[] = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $h->v =& $q;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$h->so = [];
try {
    $h->so[] = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $rr =& $h->so;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump($h);
class P1
{
    public $a = 1;
    public int $b = 1;
}
class P2 extends P1
{
    public $a {
        get => parent::$a::get();
    }
    public int $b {
        get => parent::$b::get();
    }
}
$p = new P2();
var_dump($p->a);
try {
    $p->b;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
class Q1
{
    public mixed $prop1;
    public mixed $prop2 {
        set(mixed $custom) => $custom;
    }
}
class Q2 extends Q1
{
    public mixed $prop1 {
        set {
            parent::$prop1::set(value: 42);
            parent::$prop1::set(unknown: 43);
        }
    }
    public mixed $prop2 {
        set {
            parent::$prop2::set(custom: 42);
            parent::$prop2::set(value: 43);
        }
    }
}
$b = new Q2();
try {
    $b->prop1 = 0;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $b->prop2 = 0;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump($b->prop1, $b->prop2);
class A
{
    private $changed {
        get => 'A';
    }
    private $shadowed = 'A';
    public function test()
    {
        foreach ($this as $k => $v) {
            var_dump($k, $v);
        }
    }
}
#[AllowDynamicProperties]
class B extends A
{
    public $changed {
        get => 'B';
    }
}
$b = new B();
$b->shadowed = 'Global';
$b->test();
foreach ($b as $k => $v) {
    var_dump($k, $v);
}
class Br
{
    private $_v = 'x';
}
class Bv extends Br
{
    public $_v {
        get => null;
        set {
        }
    }
}
foreach (new Bv() as $k => $v) {
    var_dump($k, $v);
}
