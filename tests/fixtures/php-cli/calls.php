<?php

// Callables, visibility, magic methods and the errors of functions of PHP.

class A
{
    private function pm()
    {
    }
    protected function pr()
    {
    }
    private function __clone()
    {
    }
}
class B extends A
{
}
function t($f)
{
    try {
        var_dump($f());
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
t(fn() => clone new B());
t(fn() => (new B())->pm());
t(fn() => (new B())->pr());
t(fn() => array_diff_ukey(['a' => 1], ['b' => 1], 'nofn'));
t(fn() => array_udiff(1, [], 'strcmp'));
t(fn() => array_udiff([], 5, 'strcmp'));
var_dump(method_exists('B', 'pm'), method_exists(new B(), 'pm'));
t(fn() => max(new stdClass()));
t(fn() => get_class_methods('Nope'));
function f()
{
    echo 'f';
    return ['a' => 1, 'o' => new C()];
}
class C
{
    public $p = 1;
    public ?C $n = null;
    private $h = 2;
    function me()
    {
        echo 'm';
        return $this;
    }
    function __isset($n)
    {
        echo "is({$n})";
        return $n !== 'none';
    }
    function __get($n)
    {
        echo "get({$n})";
        return $n === 'nul' ? null : [$n => 1];
    }
}
var_dump(isset(f()['a']), isset(f()['z']), isset(f()['o']->p), empty(f()['a']), f()['a'] ?? 2, isset((new C())->me()->p), isset((new C())->me()->h), isset((new C())->me()->h['h']), isset((new C())->nul), empty((new C())->nul), (new C())->none ?? 'd', (new C())->me()->nul ?? 'd', isset((new C())->n->n->p), isset((new C())?->n?->n));
$i = 0;
$a = [1, 2, 3];
var_dump(isset($a[$i++]), $i, empty($a[$i++]), $i, $a[$i++] ?? 1, $i);
$s = 'str';
var_dump(isset($s[1]), isset($s['x']), isset($s['1']), isset($s[1][0]), isset($s[1.0]), $s[9] ?? 'no', isset($nope->a->b['c']), isset($a[0]->x));
function id($a)
{
    echo "id({$a}) ";
    return $a;
}
$ary = [];
$ary[id('foo')] ??= 123;
$ary[id('foo')] ??= 'bar';
$ary[id('b')][id('c')] ??= id('d');
$o = new stdClass();
$o->{id('p')} ??= 1;
$o->{id('p')} ??= 2;
$o->{id('q')}[id('r')] ??= 3;
echo json_encode([$ary, $o]), "\n";
