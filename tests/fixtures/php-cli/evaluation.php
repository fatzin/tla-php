<?php

// The order of evaluation, offsets of strings, and what a warning handler sees.

set_error_handler(function ($n, $m) {
    echo "[{$m}]\n";
});
$s = 'abcdef';
$s[0] = '-A-';
var_dump($s);
$s[2] = $s[3] = '45';
var_dump($s);
var_dump($s[1] = 'xy');
$s[10] = 'z';
var_dump($s);
try {
    $s[] = 'x';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $s['a'] = 'x';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$i = 5;
try {
    $i[] = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $i[0][1] = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$f = false;
$f[] = 3;
var_dump($f);
function f($n)
{
    echo "f{$n} ";
    return $n;
}
$a = [];
$o = new stdClass();
list($a[f(1)], $a[f(2)]) = [f(3), f(4)];
print_r($a);
$a[f(5)][f(6)] = f(7);
$o->{f('p')} = f(8);
print_r($o);
$b = [1, 2];
[$b[1], $b[0]] = $b;
print_r($b);
$q = 1;
$r = [$q++, $q, ++$q, $q];
print_r($r);
var_dump("abc"[1], "abc"[-1], "abc"["1"]);
echo "abc"[7];
try {
    echo "abc"["x"];
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump(null[1], (5)[0] ?? 'd');
echo true[0];
$x = ['a' => ['b' => 1]];
unset($x['a']['zz']['y']);
print_r($x);
$n = null;
$n->foo ?? null;
try {
    $n->foo = 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
$v = "5 apples";
var_dump($v + 1);
$n = null;
$n++;
var_dump($n);
$n = null;
$n--;
var_dump($n);
$z = 'Az';
$z++;
var_dump($z);
$w = 1.5;
$w++;
var_dump($w);
var_dump(1 <=> 2, "a" == 0, "1" == "01", null == false, [] == false, "abc" <=> "abd", [1, 2] == [2 => 1], 7 % -3, -7 % 3, 2 ** -1, 7 / 2, 6 / 2, "10" / 5);
try {
    1 % 0;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    [] + 1;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
switch ("1") {
    case 1:
        echo "one\n";
    case 2:
        echo "two\n";
        break;
    default:
        echo "no\n";
}
for ($i = 0, $j = 10; $i < $j; $i += 3, $j--) {
    if ($i == 3) {
        continue;
    }
    echo "{$i} {$j},";
}
echo "\n";
$i = 3;
while ($i--) {
    foreach ([1, 2] as $k) {
        if ($k == 2) {
            continue 2;
        }
        echo $i, $k, ' ';
    }
}
echo "\n";
echo <<<X
a {$x['a']['b']} {$x['a']} {$v} {$o->p}
X . "\n";
