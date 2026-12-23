<?php

function attempt(Closure $do): void
{
    try {
        var_dump($do());
    } catch (Throwable $e) {
        echo $e::class, ': ', $e->getMessage(), "\n";
    }
}

function name(): string
{
    echo 'name ';
    return 'x';
}

// The name of a member comes before the class.
attempt(fn () => Missing::{name()});
attempt(fn () => Missing::${name()});
attempt(fn () => Missing::{name()}());
$class = '\Missing';
attempt(fn () => new $class());

// What is returned gets its type before `finally` runs.
function converts(): int
{
    $number = '15';
    try {
        return $number;
    } finally {
        var_dump($number);
    }
}
function catches(): int
{
    try {
        return 'x';
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
        return 3;
    } finally {
        echo "finally\n";
    }
}
function replaces(): string
{
    try {
        return 5;
    } finally {
        return 6;
    }
}
function &refers(): int
{
    $x = 0;
    try {
        return $x;
    } finally {
        $x = 'text';
    }
}
function nests(): int
{
    foreach ([1] as $a) {
        try {
            try {
                return [];
            } finally {
                echo "inner\n";
            }
        } catch (TypeError $e) {
            echo $e->getLine(), "\n";
        }
    }
    return 9;
}
foreach (['converts', 'catches', 'replaces', 'refers', 'nests'] as $name) {
    attempt($name(...));
}

// A plain variable is read when the place is written.
$i = 0;
$list = [1, 2, 3];
$list[$i] = $i = 2;
$list[$i++] = $i;
var_dump($list);
$k = 'a';
$b = 5;
$$k = $k = 'b';
var_dump(isset($a), $b, $k);
$object = new stdClass();
$p = 'u';
$object->$p = $p = 'v';
var_dump($object);
set_error_handler(function (int $level, string $message) {
    throw new Exception($message);
});
attempt(function () { $a[$c] = $b; });
attempt(function () { $a[$c][$d] = $b; });
attempt(function () { $a[] = $b; });
attempt(function () { $a[missing()] = $b; });
restore_error_handler();

interface Calls
{
    public static function __callStatic($name, $args);
}
abstract class Known
{
    abstract static function __callStatic($name, $args);
    abstract static function known();
}
attempt(fn () => Calls::one());
attempt(fn () => Known::two());
attempt(fn () => Known::known());
attempt(fn () => Calls::__callStatic('x', []));
attempt(fn () => call_user_func('Known::four'));
attempt(fn () => call_user_func(['Calls', 'five']));

spl_autoload_register(function ($name) { echo "load '{$name}'\n"; });
foreach (['::a', '\::a', '\\\\::a', '\Other::a', 'a b::c', 'é::c'] as $name) {
    var_dump(is_callable($name));
}
var_dump(class_exists('\\'), class_exists(''), class_exists('\\\\x'), class_exists('a-b'));
