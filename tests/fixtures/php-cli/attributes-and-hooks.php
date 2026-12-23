<?php

// #[Deprecated], hidden parameters, class constants and property hooks.

#[Deprecated('use g', since: '1.2')]
function f()
{
    return 1;
}
class A
{
    #[Deprecated]
    const X = 1;
    protected const Y = 2;
    #[Deprecated("no")]
    public function m()
    {
        return 2;
    }
    public function secret(
        #[SensitiveParameter]
        $p,
        $q
    )
    {
        throw new Exception('x');
    }
    public string $h {
        get => strtoupper($this->h);
        set => trim($value);
    }
    public int $v {
        get => 42;
    }
    public $list = [3];
}
class B extends A
{
    public string $h {
        get => parent::$h::get() . '!';
    }
    public $list {
        get {
            return parent::$list::get();
        }
    }
}
class C
{
    public $a {
        get => $this->a ?? 'none';
    }
    public int $n = 1 {
        set(int $x) {
            if ($x < 0) {
                throw new ValueError('neg');
            }
            $this->n = $x;
        }
    }
}
echo f();
echo A::X;
$a = new A();
echo $a->m(), "\n";
try {
    $a->secret('p', 1);
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
try {
    echo A::Y;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    echo A::Z;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$b = new B();
$b->h = '  hi ';
echo $b->h, $a->v, "\n";
var_dump($b, $b->list);
print_r($a);
var_export($b);
foreach ($b as $k => $v) {
    echo $k, '=', json_encode($v), "\n";
}
echo json_encode($b), "\n";
print_r(get_object_vars($b));
print_r((array) $b);
$c = new C();
var_dump($c);
$c->n = 5;
try {
    $c->n = -1;
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
echo $c->n, $c->a, "\n";
try {
    $a->v = 3;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    unset($c->n);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$c->n += 2;
$c->n++;
echo $c->n, "\n";
var_dump(isset($c->a), isset($a->v));
foreach (['$x > 1', 1] as $x) {
    try {
        assert($x === 'a' && count([1, 'k' => $x]) > 1 || $a?->v ?? false);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
try {
    assert(is_int("a{$x} b{$a->v}") and !(1 + 2) * 3);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    assert(false, 'mine');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
define('K', 3);
echo K;
const L = K + 1;
echo L, "\n";
class S
{
    public function __toString()
    {
        return 5;
    }
}
echo new S(), "\n";
trait T
{
    private $x = 1;
    public static function st()
    {
        return static::class;
    }
    public function hello()
    {
    }
    abstract function z();
}
class U
{
    public function own()
    {
    }
    use T;
    function z()
    {
    }
}
class V extends U
{
    function vv()
    {
    }
    function own()
    {
    }
}
print_r(get_class_methods('V'));
echo V::st(), "\n";
class W
{
    public readonly array $r;
    private static $p = 1;
    function __construct()
    {
        $this->r = [1];
    }
}
$w = new W();
var_dump(isset(W::$p), isset($w->r[0]));
try {
    $w->r[] = 2;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
enum E : string
{
    case A = 'a';
    const D = self::A;
    public static function mk()
    {
        return self::D;
    }
}
try {
    $x = E::A;
    $x->value = 'b';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump(E::mk(), E::tryFrom('z'), E::from('a'));
echo json_encode(['e' => E::A]), "\n";
try {
    E::from('q');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
