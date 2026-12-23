<?php
// Second batch of probes: control flow, references, magic methods and number formatting. Each invariant is true in PHP 8.4.
use TlaPhp\Php\Attribute\Invariant;

interface Shape { public function area(): int; }
abstract class Base implements Shape
{
    public static function create(): static { return new static(); }
    public function name(): string { return static::class; }
    public function who(): string { return self::class . '/' . static::class . '/' . get_class($this); }
    public function __get(string $n): string { return "get:$n"; }
    public function __call(string $n, array $a): string { return "call:$n:" . count($a); }
    public static function __callStatic(string $n, array $a): string { return "static:$n"; }
}
final class Square extends Base { public function area(): int { return 4; } }
final class Bag implements \ArrayAccess, \Countable, \IteratorAggregate
{
    private array $d = [];
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void { if ($o === null) { $this->d[] = $v; } else { $this->d[$o] = $v; } }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
    public function count(): int { return count($this->d); }
    public function getIterator(): \Iterator { return new \ArrayIterator($this->d); }
}
final class Counter { public static int $n = 0; public static function next(): int { static $calls = 0; return ++$calls + self::$n; } }

final class Semantics2
{
    private \Closure $keep;
    public function __construct() { $this->keep = fn () => 1; }

    private function finallyOverride(): int { try { return 1; } finally { return 2; } }
    private function finallyOrder(): string { $s = ''; try { try { $s .= 'a'; throw new \RuntimeException('x'); } finally { $s .= 'b'; } } catch (\RuntimeException) { $s .= 'c'; } finally { $s .= 'd'; } return $s; }
    private function nestedReturn(string &$log): string { foreach ([1, 2, 3] as $i) { try { if ($i === 2) { continue; } if ($i === 3) { return "r$i"; } } finally { $log .= $i; } } return 'x'; }
    private function inc(array &$a): void { $a[] = count($a); }

    #[Invariant] public function finallyReturnWins(): bool { return $this->finallyOverride() === 2; }
    #[Invariant] public function finallyRunsInOrder(): bool { return $this->finallyOrder() === 'abcd'; }
    #[Invariant] public function finallyAfterContinue(): bool { $log = ''; return $this->nestedReturn($log) === 'r3' && $log === '123'; }
    #[Invariant] public function exceptionChain(): bool { try { try { throw new \InvalidArgumentException('a', 5); } catch (\Exception $e) { throw new \RuntimeException('b', 0, $e); } } catch (\RuntimeException $r) { return $r->getPrevious()->getCode() === 5 && $r->getPrevious() instanceof \LogicException; } return false; }
    #[Invariant] public function refParam(): bool { $a = [1]; $this->inc($a); $this->inc($a); return $a === [1, 1, 2]; }
    #[Invariant] public function foreachByRef(): bool { $a = [1, 2, 3]; foreach ($a as &$v) { $v *= 2; } unset($v); return $a === [2, 4, 6]; }
    #[Invariant] public function foreachRefLeak(): bool { $a = [1, 2, 3]; foreach ($a as &$v) { } foreach ($a as $v) { } return $a === [1, 2, 2]; }
    #[Invariant] public function foreachCopiesArray(): bool { $a = [1, 2, 3]; $seen = []; foreach ($a as $k => $v) { $seen[] = $v; if ($k === 0) { $a[] = 4; } } return $seen === [1, 2, 3] && count($a) === 4; }
    #[Invariant] public function arrayWalkByRef(): bool { $a = ['x' => 1, 'y' => 2]; array_walk($a, function (&$v, $k) { $v = "$k$v"; }); return $a === ['x' => 'x1', 'y' => 'y2']; }
    #[Invariant] public function lateStaticBinding(): bool { $s = Square::create(); return $s->name() === 'Square' && $s->who() === 'Base/Square/Square'; }
    #[Invariant] public function magicMethods(): bool { $s = Square::create(); return $s->nope === 'get:nope' && $s->foo(1, 2) === 'call:foo:2' && Square::bar() === 'static:bar'; }
    #[Invariant] public function arrayAccessObject(): bool { $b = new Bag(); $b[] = 'a'; $b['k'] = 'v'; unset($b[0]); return count($b) === 1 && isset($b['k']) && !isset($b[0]) && $b['zz'] === null && iterator_to_array($b) === ['k' => 'v']; }
    #[Invariant] public function instanceofForms(): bool { $s = new Square(); $c = 'Shape'; return $s instanceof Shape && $s instanceof $c && !($s instanceof \Countable) && is_a($s, 'Base') && is_subclass_of($s, 'Shape'); }
    #[Invariant] public function numericStrings(): bool { return ('abc' == 0) === false && ('1e3' == '1000') && ('0x1A' == 26) === false && (' 1' == 1) && ('1 ' == 1) && is_numeric('1e3') && !is_numeric('1e') && is_numeric(' 1') && is_numeric('1 ') && !is_numeric('0x1A'); }
    #[Invariant] public function switchIsLoose(): bool { switch ('1') { case 1: return true; default: return false; } }
    #[Invariant] public function floatToString(): bool { return (string) 0.1 === '0.1' && (string) (0.1 + 0.2) === '0.3' && (string) 1e100 === '1.0E+100' && (string) 1.0 === '1' && (string) -0.0 === '-0' && (string) 123456789012345678 === '123456789012345678' && (string) 1.5e-7 === '1.5E-7' && strval(100000000000000000000.0) === '1.0E+20'; }
    #[Invariant] public function floatArithmetic(): bool { return 0.1 + 0.2 !== 0.3 && abs((0.1 + 0.2) - 0.3) < PHP_FLOAT_EPSILON && floor(-1.5) === -2.0 && 7 / 2 === 3.5 && 6 / 2 === 3 && is_int(6 / 2) && 10 % 3 === 1 && fmod(10.5, 3) === 1.5; }
    #[Invariant] public function intFloatKeys(): bool { $a = []; $a[1.9] = 'a'; $a[true] = 'b'; $a[null] = 'c'; return $a === [1 => 'b', '' => 'c']; }
    #[Invariant] public function stringOffsets(): bool { $s = 'abc'; return $s[0] === 'a' && $s[-1] === 'c' && $s[1] === 'b'; }
    #[Invariant] public function varExport(): bool { return var_export(1.0, true) === '1.0' && var_export('a\'b', true) === "'a\\'b'" && var_export([1, 'a' => true], true) === "array (\n  0 => 1,\n  'a' => true,\n)"; }
    #[Invariant] public function conversions(): bool { return (bool) '0' === false && (bool) '0.0' === true && (bool) [] === false && (bool) [0] === true && (array) 'a' === ['a'] && (int) true === 1 && (string) false === '' && intval('  42  ') === 42 && intval('4.9e1') === 49 && (int) '0b11' === 0; }
    #[Invariant] public function arrayFunctionsKeepOrder(): bool { return array_reverse(['a' => 1, 2, 3]) === [0 => 3, 1 => 2, 'a' => 1] && array_reverse([1, 2, 3], true) === [2 => 3, 1 => 2, 0 => 1] && array_pad([1], -3, 0) === [0, 0, 1] && array_fill(5, 2, 'x') === [5 => 'x', 6 => 'x'] && range('a', 'e', 2) === ['a', 'c', 'e'] && range(5, 1, 2) === [5, 3, 1]; }
    #[Invariant] public function arrayDiffIntersect(): bool { return array_diff([1, '2', 3], ['1', 2]) === [2 => 3] && array_intersect_key(['a' => 1, 'b' => 2], ['a' => 0]) === ['a' => 1] && array_diff_key(['a' => 1, 'b' => 2], ['a' => 0]) === ['b' => 2] && array_count_values(['a', 'b', 'a', 1, '1']) === ['a' => 2, 'b' => 1, 1 => 2]; }
    #[Invariant] public function sortFlags(): bool { $a = ['10', '9', '2', '1']; sort($a); $b = ['b', 'a', 'B', 'A']; sort($b); $c = ['x10', 'x9']; natsort($c); return $a === ['1', '2', '9', '10'] && $b === ['A', 'B', 'a', 'b'] && array_values($c) === ['x9', 'x10']; }
    #[Invariant] public function arrayColumnAndChunk(): bool { return array_column([['id' => 3, 'n' => 'a'], ['id' => 5, 'n' => 'b']], 'n', 'id') === [3 => 'a', 5 => 'b'] && array_chunk([1, 2, 3], 2) === [[1, 2], [3]] && array_chunk(['a' => 1, 'b' => 2], 1, true) === [['a' => 1], ['b' => 2]]; }
}
