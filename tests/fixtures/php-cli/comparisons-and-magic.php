<?php

// Comparing objects, isset() on all kinds of things, and what magic methods are asked.

class Bar
{
}
class G
{
    public static int $a;
    public int $b;
    public int $c = 1;
    protected $p;
}
class H extends G
{
    public $z = 1;
    public $c2;
    public int $c = 2;
}
$b = new Bar();
var_dump($b == 1, $b == 1.0, $b < 1, 1.5 < $b, $b < "", "" < $b, "" > $b, $b <=> "a", "a" <=> $b, $b <=> [1], [1] <=> $b, $b < [], $b > []);
try {
    var_dump(isset($this->foo));
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    var_dump(isset($this->foo->bar), isset($this[0]));
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump(isset($this));
function side($x)
{
    echo "side {$x}\n";
    return $x;
}
var_dump(isset($none[side(1)][side(2)]), isset($none->{side(3)}->{side(4)}), $none[side(5)] ?? 6, isset($none?->a->{side(6)}));
$s = 'test0123';
var_dump(isset($s['1.5']), isset($s['3 and']), isset($s['0'][0]), isset($s[1][5]), isset($s['x']['y']), $s['3 x'] ?? 'no');
try {
    new stdClass(x: 1);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    new Bar(x: 1);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    Bar::__construct();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $undef::class;
} catch (Error $e) {
    echo get_class($e), $e->getMessage(), "\n";
}
try {
    $x = 'a';
    $x::class;
} catch (Error $e) {
    echo get_class($e), $e->getMessage(), "\n";
}
try {
    get_called_class(1);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
function fna()
{
    try {
        func_num_args(1);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        func_get_args(1, 2);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
fna();
var_dump($GLOBALS['nothing']);
var_dump($GLOBALS['nothing'] ?? 1);
var_dump(array_map(assert(...), [true]));
try {
    array_map(assert(...), [false]);
} catch (Error $e) {
    echo get_class($e), "[", $e->getMessage(), "]\n";
}
try {
    $f = 'assert';
    $f(false);
} catch (Error $e) {
    echo get_class($e), "[", $e->getMessage(), "]\n";
}
try {
    call_user_func('assert', false);
} catch (Error $e) {
    echo get_class($e), "[", $e->getMessage(), "]\n";
}
class St
{
    static $bar = 5;
    function __get($n)
    {
        echo "get {$n}\n";
        return 1;
    }
    function __set($n, $v)
    {
        echo "set {$n}\n";
    }
}
$st = new St();
$st->bar = 3;
var_dump($st->bar);
class No
{
    static $bar = 5;
}
$no = new No();
$no->bar = 3;
var_dump($no->bar, isset($no->bar));
unset($no->bar);
$z = "\x00";
foreach (['get', 'set', 'unset', 'isset'] as $how) {
    try {
        $o = new Bar();
        match ($how) {
            'get' => $o->{$z},
            'set' => $o->{$z} = 1,
            'unset' => (function () use ($o, $z) {
                unset($o->{$z});
            })(),
            'isset' => var_dump(isset($o->{$z})),
        };
    } catch (Error $e) {
        echo $how, ' ', $e->getMessage(), "\n";
    }
}
class Mg
{
    private $priv = 1;
    protected $prot;
    public $pub;
    function __construct()
    {
        unset($this->pub, $this->prot);
    }
    function __set($n, $v)
    {
        echo "set {$n}\n";
        $this->{$n} = $v;
    }
    function __get($n)
    {
        echo "get {$n}\n";
        return $this->{$n};
    }
}
class Mh extends Mg
{
    private $x = 1;
}
$m = new Mh();
$m->prot = 1;
$m->pub = 2;
$m->priv = 3;
try {
    $m->x = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $m->x;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump($m);
$v = NAN;
var_dump((bool) NAN, (string) NAN);
