<?php

// What PHP says about a place that a program writes to, once for each part of it.

class Typed
{
    public ?int $number = null;
    private array $hidden = [];
}

class Magic
{
    public function __get($name)
    {
        echo "get {$name}\n";
        return [1];
    }

    public function __set($name, $value)
    {
        echo "set {$name}\n";
    }
}

class Items implements ArrayAccess
{
    public function offsetExists($key): bool
    {
        return true;
    }

    public function offsetGet($key): mixed
    {
        echo 'read ', var_export($key, true), "\n";
        return 1;
    }

    public function offsetSet($key, $value): void
    {
        echo 'write ', var_export($key, true), ' ', $value, "\n";
    }

    public function offsetUnset($key): void
    {
    }
}

function attempt(callable $do): void
{
    try {
        echo json_encode($do()), "\n";
    } catch (Error $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}

attempt(function () { $a['x']['y'] += 1; return $a; });
attempt(function () { $a = [1]; $a[7]++; $a['k'] .= 'text'; return $a; });
attempt(function () { $i = 0; $a = [1, 2]; $a[$i++] += 5; $a[$i++]++; return [$a, $i]; });
attempt(function () { $a = [PHP_INT_MAX => 1]; $a[] .= 'x'; });
attempt(function () { $a = [PHP_INT_MAX => 1]; $b = 1; $a[] = &$b; });
attempt(function () { $o = new Magic; $o->list += [5]; $o->list[] = 1; });
attempt(function () { $o = new Items; $o[] .= 'x'; $o[1] += 2; $o[1]++; });
attempt(function () { $o = new stdClass; $o[0] += 1; });
attempt(function () { $o = new Typed; $o->hidden[] = 1; });
attempt(function () { $o->part = 1; });
attempt(function () { $n = 5; $n->part->more = 1; });
attempt(function () { $t = 'abc'; $t[0][1] = 'x'; });
attempt(function () { $t = 'abc'; $t[0] .= 'x'; });
attempt(function () { $t = 'abc'; $t[1]++; });
attempt(function () { $t = 'abc'; $b = 1; $t[1] = &$b; });
attempt(function () { foreach ($nothing as &$x) { $x++; } return $nothing; });
attempt(function () { $a = [1, 2, [3, 4]]; [$x, &$y, [, &$z]] = $a; $y = 'y'; $z = 'z'; return $a; });
