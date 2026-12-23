<?php

// Where PHP is when a constant expression fails: the file, the line and the frames of the trace.

function t($f) { try { $f(); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), "\n", $e->getTraceAsString(), "\n"; } }
class S { function __construct(public $x = 0) { if ($x) throw new Exception('ctor');
  } 
  function __toString() {
   throw new Exception('str'); } }
const S = new S;
class A {
  const X = NOPE;
  const Y = 1 +
     NOPE;
  const Z = self::X;
  const W = B::NONE;
  const V = [1, self::Z];
  public $p = NOPE;
  static $q = NOPE . 'x';
}
class C { const A = 'x' .
   S; }
class D { public $p = 1 + NOPE; public $q = 1; }
class E1 { public $q = C::A; }
function d($a = NOPE) { }
function d2($a = NOPE . 'x') { }
function d3($a = new S(1)) { }
function d4() { static $x = new S(1); }
enum N: string { const Bar = NOPE; case A = 'a'; }
enum M: string { case A = 'a' . NOPE; }
t(fn () => A::X);
t(fn () => A::Y);
t(fn () => A::Z);
t(fn () => A::W);
t(fn () => A::V);
t(fn () => new A);
t(fn () => A::$q);
t(fn () => C::A);
t(fn () => new D);
t(fn () => new E1);
t(fn () => d());
t(fn () => d2());
t(fn () => d3());
t(fn () => d4());
t(fn () => N::Bar);
t(fn () => N::A);
t(fn () => M::A);
t(fn () => M::A->value);
class Foo { const A = Foo::B;
 const B = Foo::A; }
t(fn () => Foo::A);
t(fn () => constant('Foo::A'));
class P { const FOO = I::FOO; public $o = [self::FOO => 1]; }
t(fn () => new P);
t(fn () => P::FOO);
t(fn () => new P); class R { const A = 1; } 
