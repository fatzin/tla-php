<?php

// Offsets and properties of all kinds of values, and variables that are missing.

// strings
$s = 'abc';
var_dump($s[-1], $s[5] ?? 'none', isset($s[1][0]), isset($s['x']), isset($s['1']), isset($s['1.0']), empty($s[0]));
var_dump($s[7]);
var_dump($s["1"]);
foreach (["x", "1x", 1.7, true, null, [], new stdClass()] as $k) {
    try {
        var_dump($s[$k]);
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach (["x", "1x", 1.7, true, null, [], new stdClass()] as $k) {
    try {
        $t = $s;
        $t[$k] = 'Z';
        var_dump($t);
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach (["x", 1.7, true, null, [], new stdClass(), "08", "8", -5] as $k) {
    try {
        $a = [0 => 'zero', 1 => 'one', '' => 'empty'];
        var_dump($a[$k] ?? 'dflt');
        var_dump(isset($a[$k]));
        var_dump($a[$k]);
        $a[$k] = 1;
        echo json_encode($a), "\n";
        unset($a[$k]);
        echo json_encode($a), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([null, true, false, 5, 1.5, 'str'] as $v) {
    try {
        var_dump($v[0]);
        var_dump($v['a']['b']);
        var_dump(isset($v['a']['b']));
        $w = $v;
        $w[] = 1;
        var_dump($w);
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([null, true, false, 5, 'str'] as $v) {
    try {
        $w = $v;
        $w['a']['b'] = 1;
        var_dump($w);
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        $w = $v;
        unset($w['a']['b']);
        var_dump($w);
        unset($w['a']);
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([null, true, 5, 'str', []] as $v) {
    try {
        var_dump($v->p);
        var_dump($v?->p);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->p = 1;
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->p++;
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->p .= 1;
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->p[] = 1;
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        unset($v->p);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->m();
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
$s = 'abc';
$s[5] = 'xyz';
var_dump($s);
$s[-1] = '!';
var_dump($s);
try {
    $s[-20] = 'a';
} catch (Error $e) {
    echo $e->getMessage();
}
var_dump($s);
try {
    $s[0] = '';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $s[0] .= 'a';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $s[0]++;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $s[0][0] = 'a';
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    unset($s[0]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
echo $undef, $undef['a'], $undef->b, "\n";
$undef2 .= 'x';
$undef3++;
$undef4 += 1;
$undef5['a'] .= 'x';
$undef6['a']['b']++;
$undef7 ??= 3;
var_dump($undef2, $undef3, $undef4, $undef5, $undef6, $undef7);
$arr = [1];
$arr[5] += 1;
$arr['x'] .= 'y';
$arr['n']++;
$arr['m']--;
var_dump($arr);
$o = new stdClass();
$o->a .= 'x';
$o->b++;
$o->c['d'][] = 1;
$o->e->f ?? 0;
var_dump($o);
[$a, [$b, $c], $d] = [1, [2]];
['x' => $a, 'y' => ['z' => $b]] = ['x' => 5];
var_dump($a, $b, $c, $d);
[$a, $b] = [$b, $a];
[$arr[0], $arr[1]] = [7, 8];
list('a' => $o->x, 'b' => $o->y) = ['a' => 1, 'b' => 2];
list(, , $third) = [1, 2, 3];
var_dump($third, $o->x);
[$a] = null;
var_dump($a);
[$a] = 'str';
extract(['ok' => 2, '1bad' => 3, 'GLOBALS' => 4]);
var_dump($ok);
var_dump(compact('ok', ['a', ['b']], 'nope'));
class T
{
    function m()
    {
        var_dump(array_keys(compact('this')));
        $n = 'this';
        var_dump(${$n} === $this);
        try {
            ${$n} = 1;
        } catch (Error $e) {
            echo $e->getMessage(), "\n";
        }
        var_dump(extract(['this' => 1], EXTR_SKIP));
    }
}
(new T())->m();
echo "{$arr[0]} {$arr['x']} {$ok} {$o->x} {$o->c['d'][0]}\n";
echo 10 % 3.5, 7 <=> "7a", "5 apples" + 3, "\n";
try {
    echo "x" * 2;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
echo 1 / 3, intdiv(7, 2), "\n";
try {
    echo 1 % 0;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
echo 1.5 | 2, "\n";
echo "a" . [] . "\n";
$f = 1.0E+20;
var_dump((int) "1e3", $f | 0 ?: 0, 0.1 + 0.7, "10" == "1e1", null ?? 'd', PHP_INT_MAX + 1);
