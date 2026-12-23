<?php

// What a failed assert() says: the code as each version of PHP writes it.

ini_set('zend.assertions', '1');
function t(callable $f): void { try { $f(); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; } }
$x = 1; $o = new stdClass; $o->p = 'q'; $a = ['k' => 1, 3 => 4];
t(function () use ($x) { assert(false && "a$x"); });
t(function () use ($x) { assert(false && "a{$x}"); });
t(function () use ($x) { assert(false && "a$x b"); });
t(function () use ($x) { assert(false && "a{$x}b"); });
t(function () use ($x) { assert(false && "$x[0] {$x}[0] ${x}"); });
t(function () use ($a) { assert(false && "$a[k] {$a['k']} $a[3]"); });
t(function () use ($o) { assert(false && "$o->p {$o->p} {$o->p}x {$o->p->z}"); });
t(function () use ($o) { assert(false && `ls $o`); });
t(function () use ($x) { assert(false && <<<T
  a $x "b" {$x}
  T); });
t(function () use ($x) { $n = 'x'; assert(false && "a{$$n} \$x \n"); });
t(function () use ($o) { assert(false && clone $o); });
t(function () use ($o) { assert(false && (float) $o && (int) '1' && (bool) 1 && (string) 1 && (array) 1 && (object) 1); });
t(function () { assert(false && exit); });
t(function () { assert(false && exit()); });
t(function () { assert(false && exit(3)); });
t(function () { assert(false && die('x')); });
t(function () { assert(false && new class { public int $a = 1; function f(int $x = 5): int { return $x; } }); });
t(function () { assert(false && fn(int $x): int => $x); });
t(function () { assert(false && function () use (&$x) { static $z = 1; return; }); });
t(function () use ($o) { assert(false && $o instanceof stdClass && strlen(...) && $o?->p?->f() && match (1) { 1, 2 => 3, default => 4 }); });
t(function () { assert(false && print 'x'); });
t(function () { assert(false && [1, 'a' => 2, ...[1]] && list($a, , $b) = [1, 2, 3] ); });
t(function () { assert(false && isset($a, $b) && empty($c) && @$d && -$e && !$f && ~$g && $h++ && --$i); });
t(function () { assert(false && ($a ?: $b) && ($a ? $b : $c) && ($a ?? $b) && $a ** $b && $a <=> $b && ($a and $b xor $c)); });
