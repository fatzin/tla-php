<?php

// What Reflection, var_dump() and is_callable() say of functions, closures and properties, which differs from version to version.

function t(callable $f): void { try { var_dump($f()); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; } }
class A { public readonly int $r; const X = 1; private static int $s = 1; function m() { return fn() => 1; } static function sm() {} }
foreach (['Closure::bind', 'Closure::fromCallable', 'Closure::getCurrent', 'exit', 'die', 'print', 'echo', 'strlen'] as $n) { echo $n, ' '; var_dump(is_callable($n)); }
var_dump(function_exists('exit'), function_exists('die'), function_exists('clone'), method_exists('Closure', 'getCurrent'));
echo new ReflectionProperty('A', 'r'), new ReflectionProperty('A', 's');
var_dump((new ReflectionProperty('A', 'r'))->getModifiers());
var_dump(strlen(...), (new A)->m(...), (new A)->m(), A::sm(...)); print_r(strlen(...)); var_export([1]);
class D1 { function __debugInfo() { return null; } }
class D2 { function __debugInfo() { return ['a' => 1]; } }
var_dump(new D1, new D2); print_r(new D1);
var_export(new D2); echo "\n"; var_export((object) ['a' => 1]); echo "\n"; var_export([new D2, 1]); echo "\n";
enum E: string { case A = 'a'; } var_export([E::A]); echo "\n";
t(fn() => constant('E::A')); t(fn() => (new ReflectionClass('ReflectionConstant'))->isFinal());
echo new ReflectionMethod('A', 'm'), new ReflectionFunction('strlen'), new ReflectionFunction('t');
t(fn() => (new ReflectionFunction('exit'))->getName());
t(fn() => (new A)->m()->__invoke(1)); t(fn() => (new ReflectionClass('A'))->getModifiers());
