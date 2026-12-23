<?php
// Probes of PHP semantics that Symfony code relies on. Every #[Invariant] below is true in PHP 8.4.
use TlaPhp\Php\Attribute\Invariant;

enum Suit: string { case H = 'h'; case S = 's'; }

final class Holder { public function __construct(public int $n = 0) {} public function __clone() { $this->n++; } }

final class Semantics
{
    private \Closure $keep;   // an object in a property: keeps the class out of the exact translation

    public function __construct() { $this->keep = fn () => 1; }

    #[Invariant] public function arrayUnionKeepsLeft(): bool { return ([1, 2] + [5, 6, 7]) === [1, 2, 7]; }
    #[Invariant] public function arrayMergeRenumbers(): bool { return array_merge([5 => 'a'], [5 => 'b']) === ['a', 'b']; }
    #[Invariant] public function arrayMergeKeepsStringKeys(): bool { return array_merge(['a' => 1], ['a' => 2, 'b' => 3]) === ['a' => 2, 'b' => 3]; }
    #[Invariant] public function numericStringKey(): bool { $a = ['1' => 'x', '01' => 'y', 1.7 => 'z']; return array_keys($a) === [1, '01']; }
    #[Invariant] public function negativeModulo(): bool { return -7 % 3 === -1 && 7 % -3 === 1; }
    #[Invariant] public function intdivTruncates(): bool { return intdiv(-7, 2) === -3; }
    #[Invariant] public function ceilReturnsFloat(): bool { return is_float(ceil(3)) && ceil(-0.5) === -0.0; }
    #[Invariant] public function roundHalfAwayFromZero(): bool { return round(2.5) === 3.0 && round(-2.5) === -3.0 && round(1.955, 2) === 1.96; }
    #[Invariant] public function floatToIntTruncates(): bool { return (int) 3.99 === 3 && (int) -3.99 === -3 && (int) '12abc' === 12; }
    #[Invariant] public function looseComparisons(): bool { return 0 == 'a' ? false : ('1' == '01' && '10' == '1e1' && 100 == '1e2' && null == false && [] == false); }
    #[Invariant] public function spaceship(): bool { return ('a' <=> 'b') === -1 && ([1, 2] <=> [1, 3]) === -1 && (2.5 <=> 2.5) === 0; }
    #[Invariant] public function nullCoalesceOnMissing(): bool { $a = ['x' => null]; return ($a['x'] ?? 'd') === 'd' && ($a['y']['z'] ?? 'd') === 'd'; }
    #[Invariant] public function issetOnNull(): bool { $a = ['x' => null]; return !isset($a['x']) && array_key_exists('x', $a); }
    #[Invariant] public function stringIncrement(): bool { $s = 'Az'; $s++; $z = 'zz'; $z++; return $s === 'Ba' && $z === 'aaa'; }
    #[Invariant] public function substrEdge(): bool { return substr('abc', 3) === '' && substr('abc', -5, 2) === 'ab' && substr('abc', 1, -1) === 'b'; }
    #[Invariant] public function strposFalse(): bool { return strpos('abc', 'd') === false && strpos('abc', '') === 0; }
    #[Invariant] public function explodeLimit(): bool { return explode(',', 'a,b,c', 2) === ['a', 'b,c'] && explode(',', 'a,b,c', -1) === ['a', 'b'] && explode(',', '') === ['']; }
    #[Invariant] public function implodeBools(): bool { return implode(',', [true, false, null, 1.0, 'x']) === '1,,,1,x'; }
    #[Invariant] public function sprintfPadding(): bool { return sprintf('%05.1f|%-4s|%+d|%x|%03d', 3.14159, 'ab', 5, 255, 7) === '003.1|ab  |+5|ff|007'; }
    #[Invariant] public function ucfirstAndTr(): bool { return ucfirst('élan') === 'élan' && strtr('Hi all', ['Hi' => 'Hello', 'Hello' => 'x']) === 'Hello all' && strtr('abc', 'ab', 'xy') === 'xyc'; }
    #[Invariant] public function arraySliceKeys(): bool { return array_slice([5 => 'a', 6 => 'b', 7 => 'c'], 1, 2) === ['b', 'c'] && array_slice([5 => 'a', 6 => 'b', 7 => 'c'], 1, 2, true) === [6 => 'b', 7 => 'c']; }
    #[Invariant] public function arraySpliceRenumbers(): bool { $a = [3 => 'a', 4 => 'b', 'k' => 'c']; array_splice($a, 1, 1); return $a === [0 => 'a', 'k' => 'c']; }
    #[Invariant] public function arrayFilterKeepsKeys(): bool { return array_filter([1, 0, 2, null, 3]) === [0 => 1, 2 => 2, 4 => 3]; }
    #[Invariant] public function arrayUniqueLoose(): bool { return array_unique([1, '1', 2, 2.0, 'a', 'A']) === [0 => 1, 2 => 2, 4 => 'a', 5 => 'A']; }
    #[Invariant] public function arraySearchStrictness(): bool { return array_search('1', [0, 1, 2]) === 1 && array_search('1', [0, 1, 2], true) === false; }
    #[Invariant] public function inArrayLooseSurprise(): bool { return in_array('abc', [0]) === false && in_array(null, [0]) === true && in_array('1e1', ['10']) === true; }
    #[Invariant] public function sortStable(): bool { $a = [['k' => 1, 'v' => 'a'], ['k' => 0, 'v' => 'b'], ['k' => 1, 'v' => 'c']]; usort($a, fn ($x, $y) => $x['k'] <=> $y['k']); return array_column($a, 'v') === ['b', 'a', 'c']; }
    #[Invariant] public function ksortMixed(): bool { $a = ['b' => 1, 'a' => 2, 10 => 3, 9 => 4]; ksort($a); return array_keys($a) === [9, 10, 'a', 'b']; }
    #[Invariant] public function krsortInts(): bool { $a = [-1 => 'a', 1 => 'b', 0 => 'c']; krsort($a); return array_keys($a) === [1, 0, -1]; }
    #[Invariant] public function arrayKeyFirstAfterUnset(): bool { $a = ['x' => 1, 'y' => 2]; unset($a['x']); $a['x'] = 3; return array_key_first($a) === 'y' && array_key_last($a) === 'x'; }
    #[Invariant] public function nextIndexAfterUnset(): bool { $a = [1, 2, 3]; unset($a[2]); $a[] = 'n'; return array_keys($a) === [0, 1, 3]; }
    #[Invariant] public function copyOnAssign(): bool { $a = [1, 2]; $b = $a; $b[] = 3; return count($a) === 2 && count($b) === 3; }
    #[Invariant] public function objectsAreHandles(): bool { $h = new Holder(1); $g = $h; $g->n = 5; $c = clone $h; return $h->n === 5 && $c->n === 6; }
    #[Invariant] public function staticClosureAndFirstClass(): bool { $f = strlen(...); $g = static fn (int ...$n) => array_sum($n); return $f('abcd') === 4 && $g(1, 2, 3) === 6; }
    #[Invariant] public function spreadWithStringKeys(): bool { $f = fn (int $a, int $b) => $a - $b; return $f(...['b' => 1, 'a' => 5]) === 4; }
    #[Invariant] public function matchNoArm(): bool { try { $x = match (3) { 1 => 'a', 2 => 'b' }; } catch (\UnhandledMatchError) { return true; } return false; }
    #[Invariant] public function matchStrict(): bool { return match ('1') { 1 => 'int', '1' => 'string' } === 'string'; }
    #[Invariant] public function enumFromTryFrom(): bool { return Suit::tryFrom('x') === null && Suit::from('h') === Suit::H && Suit::S->value === 's' && count(Suit::cases()) === 2; }
    #[Invariant] public function divisionByZero(): bool { try { return intdiv(1, 0) === 0; } catch (\DivisionByZeroError) { return true; } }
    #[Invariant] public function moduloByZero(): bool { try { return 5 % 0 === 0; } catch (\DivisionByZeroError $e) { return $e->getMessage() === 'Modulo by zero'; } }
    #[Invariant] public function floatDivisionByZero(): bool { try { return fdiv(1, 0) === INF && 1 / 0 === 0; } catch (\DivisionByZeroError $e) { return $e->getMessage() === 'Division by zero'; } }
    #[Invariant] public function powerTypes(): bool { return 2 ** 3 === 8 && is_float(2 ** -1) && 2 ** 0.5 > 1.41 && (-2) ** 2 === 4 && -2 ** 2 === -4; }
    #[Invariant] public function intOverflowToFloat(): bool { return is_float(PHP_INT_MAX + 1) && PHP_INT_MAX + 1 === (float) PHP_INT_MAX + 1; }
    #[Invariant] public function minMaxMixed(): bool { return max('apple', 'banana') === 'banana' && max([1, 2], [1, 3]) === [1, 3] && min(1, '0.5') === '0.5' && max('10', 9) === '10'; }
    #[Invariant] public function arrayFlipAndCombine(): bool { return array_flip(['a', 'b']) === ['a' => 0, 'b' => 1] && array_combine(['x', 'y'], [1, 2]) === ['x' => 1, 'y' => 2]; }
    #[Invariant] public function strRepeatPadding(): bool { return str_pad('5', 3, '0', STR_PAD_LEFT) === '005' && str_pad('ab', 5, 'xy', STR_PAD_BOTH) === 'xabxy' && str_repeat('ab', 2) === 'abab'; }
    #[Invariant] public function trimChars(): bool { return trim('  x ') === 'x' && rtrim('1.500', '0') === '1.5' && ltrim('0012', '0') === '12' && trim('[a]', '[]') === 'a'; }
    #[Invariant] public function jsonRoundTrip(): bool { return json_encode(['a' => 1, 'b' => [1, 2], 'c' => null, 'd' => 1.0, 'e' => "é"]) === '{"a":1,"b":[1,2],"c":null,"d":1,"e":"\u00e9"}'; }
    // (serialize() probe removed: the function is not modelled by tla php)
    #[Invariant] public function pregBasics(): bool { return preg_match('/^(\d+)-(\w+)$/', '12-ab', $m) === 1 && $m === ['12-ab', '12', 'ab'] && preg_replace('/\s+/', ' ', "a \n b") === 'a b' && preg_split('/,/', 'a,b') === ['a', 'b']; }
    #[Invariant] public function mbAndCase(): bool { return strtolower('ÀB') === 'Àb' && mb_strtolower('ÀB') === 'àb' && strlen('é') === 2 && mb_strlen('é') === 1; }
    #[Invariant] public function dateFormat(): bool { return gmdate('D, d M Y H:i:s', 86400 * 365) === 'Fri, 01 Jan 1971 00:00:00'; }
    #[Invariant] public function arrayWalkAndMapKeys(): bool { return array_map(fn ($a, $b) => $a . $b, ['a', 'b'], ['c']) === ['ac', 'b'] && array_map(null, [1, 2], ['x', 'y']) === [[1, 'x'], [2, 'y']] && array_map(fn ($v) => $v * 2, ['k' => 1]) === ['k' => 2]; }
    #[Invariant] public function arrayReduceAndSum(): bool { return array_sum([1, 2.5, '3']) === 6.5 && array_product([]) === 1 && array_reduce([1, 2, 3], fn ($c, $i) => $c + $i) === 6; }
    #[Invariant] public function compactExtractList(): bool { $a = 1; $b = 2; ['x' => $x, 'y' => [, $y]] = ['x' => 7, 'y' => [8, 9]]; return compact('a', 'b') === ['a' => 1, 'b' => 2] && $x === 7 && $y === 9; }
    #[Invariant] public function staticAndSelf(): bool { return (new class { public static function make(): static { return new static(); } })::make() instanceof \Closure === false; }
    #[Invariant] public function generatorKeys(): bool { $g = (function () { yield 'a' => 1; yield 2; yield 'b' => 3; yield 4; })(); return iterator_to_array($g) === ['a' => 1, 0 => 2, 'b' => 3, 1 => 4]; }
    #[Invariant] public function stringableAndComparison(): bool { $o = new class { public function __toString(): string { return 'x'; } }; return (string) $o === 'x' && $o == 'x' && 'x' . $o === 'xx'; }
    #[Invariant] public function nullsafe(): bool { $o = null; return $o?->foo === null && $o?->bar() === null; }
    #[Invariant] public function heredocAndEscapes(): bool { $n = 3; return "a{$n}b\t\x41\u{e9}" === "a3b\tA\xc3\xa9" && 'a\nb' === "a\\nb" && "$n%" === '3%'; }
}
