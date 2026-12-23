<?php

// Values of cases, and what goes wrong when one is worked out.

enum Foo { case Bar; case Baz; const X = 1; }
var_dump((new \ReflectionClass(Foo::class))->getConstants());
$c = (new \ReflectionClass(Foo::class))->getReflectionConstants()[0]; var_dump($c->getValue());
$v = []; $v['a'] = $c->getValue(); var_dump($v);
enum I: int { case A = 0; case B = 1 + 1; const Q = self::A; const R = NOPE; }
try { var_dump(I::A); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { var_dump(I::from(0)); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { var_dump(I::Q); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { var_dump(I::cases()); } catch (Error $e) { echo $e->getMessage(), "\n"; }
enum J: string { const P = 'x'; case A = self::P; case B = 'y' . self::P; const D = J::B; }
var_dump(J::A, J::B->value, J::from('yx'), J::tryFrom('q'), J::D);
function d() { return 5; }
enum K: int { case A = E_ALL; case B = 32767 - 2047 - 1; }
try { var_dump(K::A); } catch (Error $e) { echo $e->getMessage(), "\n"; }
$f = I::A(...);
