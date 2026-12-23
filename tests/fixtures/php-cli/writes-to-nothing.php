<?php

// Writes to properties of nothing, empty names of properties, and arrays that are full.

function t($f)
{
    try {
        $f();
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
t(function () {
    $null->a = 42;
});
t(function () {
    $null->a['h'] = 42;
});
t(function () {
    $null->a->b = 42;
});
t(function () {
    $null->a++;
});
t(function () {
    $null->a .= 1;
});
t(function () {
    $x =& $null->a;
});
t(function () {
    $null->a[] = 1;
});
t(function () {
    $null->a['x']['y'] .= 1;
});
t(function () {
    $x =& $null->a['z'];
});
$o = new stdClass();
$o->a =& $o->b;
var_dump($o);
$o->{''} = 1;
var_dump($o);
foreach (["\x00"] as $n) {
    t(function () use ($o, $n) {
        $o->{$n} = 1;
    });
}
t(function () use ($o) {
    $o->{''} .= 'x';
    $o->{''}++;
    var_dump($o->{''});
});
t(function () {
    $a = [PHP_INT_MAX => 1];
    $a[] =& $b;
});
t(function () {
    $a = [PHP_INT_MAX => 1];
    $x =& $a[];
});
t(function () {
    $a = [PHP_INT_MAX => 1];
    $a[][1] = 2;
});
t(function () {
    $a = [PHP_INT_MAX => 1];
    $a[] .= 2;
});
t(function () {
    $a = [PHP_INT_MAX => 1];
    foreach ([1] as $a[]) {
    }
});
class W
{
    public static $a = 1;
    public $i;
    function __construct()
    {
        $this->i = 5;
    }
}
class W2 extends W
{
}
$w = new W2();
var_dump($w->a);
$w->a = 2;
isset($w->a);
function &r()
{
    static $z = 5;
    return $z;
}
$q =& r();
$q++;
echo r(), "\n";
function nr()
{
    return 7;
}
$q =& nr();
