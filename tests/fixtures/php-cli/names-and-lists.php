<?php

// Names that are found out late, and lists with references of what is no array.

class y2
{
    const q = 1;
}
$n = 'zz';
function t($f)
{
    try {
        $f();
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
t(fn() => y::{y});
t(fn() => y::{'a'});
t(fn() => y::a);
t(fn() => y2::{$n});
t(fn() => y2::{y});
t(fn() => y::{f()});
t(fn() => ('\bar')());
t(fn() => ('\a\bar')());
t(fn() => ('bar')());
t(fn() => call_user_func('\bar'));
$g = '\bar';
t(fn() => $g());
t(fn() => ('\\\\bar')());
t(fn() => new ('\Nope')());
t(fn() => constant('\Nope'));
t(fn() => ('\strlen')(1, 2, 3));
t(function () {
    $s = 'abc';
    [&$a] = $s;
});
t(function () {
    $s = 'abc';
    ['k' => &$a] = $s;
});
t(function () {
    $s = 5;
    [&$a] = $s;
    var_dump($a);
});
t(function () {
    $s = null;
    [&$a] = $s;
    var_dump($s);
});
t(function () {
    $s = 'abc';
    [$b, &$a] = $s;
});
t(function () {
    $s = 'abc';
    [[&$a]] = $s;
});
t(function () {
    $s = false;
    [$b, &$a] = $s;
    var_dump($s);
});
t(function () {
    $s = true;
    [$b, [&$a]] = $s;
});
t(function () {
    $s = '';
    [&$a] = $s;
});
