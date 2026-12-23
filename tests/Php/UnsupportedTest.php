<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\TranslationFailure;
use TlaPhp\Php\Translator;

/**
 * Code with no exact translation is refused, with the file and the line.
 * A line marked `//!` is the one the error must name.
 */
final class UnsupportedTest extends TestCase
{
    /** The members a body can use. */
    private const string MEMBERS = <<<'PHP'
        const LIMIT = 3;
        private int $a = 0; private ?int $n = null; private bool $f = false; private ?bool $maybe = null; private string $s = 'x'; private ?string $t = null;
        /** @var list<int> */ private array $l = [1]; /** @var array<string, int> */ private array $m = ['x' => 1]; /** @var array<int, int> */ private array $ids = [];
        /** @var list<list<int>> */ private array $deep = []; /** @var array<string, list<int>> */ private array $lists = []; /** @var list<array<string, int>> */ private array $maps = [];
        /** @var list<string> */ private array $words = []; /** @var list<?int> */ private array $holes = []; private Color $c = Color::Red;
        private function change(): int { $this->a++; return 1; }
        private function fail(): int { throw new \LogicException('no'); }
        private function many(int $x, int $y = 2): int { return $x + $y; }
        private static function helper(int $x): int { return $x; }
        PHP;

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> the body of a method with `int $i` and `bool $b`, part of the message, and the type it returns */
    public static function bodies(): iterable
    {
        yield 'switch' => ['switch ($i) { case 1: $this->a = 1; }', 'switch compares with ==; use match'];
        yield 'try' => ['try { $this->a = 1; } catch (\Exception $e) { }', 'it cannot be caught inside the class'];
        yield 'global statement' => ['global $x;', 'Not supported: `global $x;`'];
        yield 'echo' => ['echo $i;', 'Not supported: `echo $i;`'];
        yield 'do while over goto' => ['goto end; end: $this->a = 1;', 'Not supported: `goto end;`'];
        yield 'break 2' => ["foreach (\$this->l as \$x) { \nforeach (\$this->l as \$y) { break 2; } } //!", 'Not supported: `break 2;`'];

        yield 'foreach by reference' => ['foreach ($this->l as &$x) { $x = 1; }', 'without references or destructuring'];
        yield 'foreach with destructuring' => ['foreach ($this->deep as [$x, $y]) { $this->a = $x; }', 'without references or destructuring'];
        yield 'for with several conditions' => ['for ($x = 0; $x < 1, $x < 2; $x++) { $this->a = $x; }', 'Use one condition'];
        yield 'variable not always defined in a loop' => ["if (\$b) { \$x = 1; }\nforeach (\$this->l as \$y) { if (\$y === 1) { \$z = \$x; } } //!", '$x may be undefined here, or hold different types'];
        yield 'unset in a loop' => ['$x = 1; while ($this->a < 3) { $this->a++; unset($x); }', '$x is not always defined when this loop repeats'];
        yield 'type changed by a loop' => ['$x = 1; while ($this->a < 3) { $this->a++; $x = true; }', '$x is int in one iteration of this loop and bool in another'];

        yield 'map loop: order' => ['foreach ($this->m as $k => $v) { $this->a = $v; }', 'This loop over a map uses $this->a in a way that depends on the order'];
        yield 'map loop: local' => ['$x = 0; foreach ($this->m as $k => $v) { $x = $x * 2 + $v; } $this->a = $x;', 'This loop over a map uses $x in a way that depends on the order'];
        yield 'map loop: calls' => ['foreach ($this->m as $k => $v) { $this->a += $this->many($v); }', 'calls methods that may see them half changed'];
        yield 'map loop: break' => ['foreach ($this->m as $k => $v) { $this->a += $v; if ($v === 1) { break; } }', 'stops with `break` after changing $this->a'];
        yield 'map loop: returned value' => ['foreach ($this->m as $k => $v) { return $v; } return 0;', 'returns a value that depends on the key it stops at', 'int'];
        yield 'map loop: several exits' => ['foreach ($this->m as $k => $v) { if ($v === 1) { return 1; } if ($v === 2) { return 2; } } return 0;', 'is left in different ways', 'int'];
        yield 'map loop: return after changes' => ['foreach ($this->m as $k => $v) { $this->a++; if ($v === 1) { return; } }', 'may stop after changing $this->a for some keys only'];
        yield 'map loop: may throw' => ['foreach ($this->m as $k => $v) { $this->a += intdiv(3, $v); }', 'This loop over a map may throw DivisionByZeroError'];

        yield 'condition that is not bool' => ['if ($i) { $this->a = 1; }', 'int<0, 3> is used where the translation needs bool: write the comparison'];
        yield 'and of integers' => ['$this->f = $i && $b;', '`$i` is int<0, 3>, not bool: write the comparison'];
        yield 'assignment in an expression' => ['if (($this->a = $i) === 1) { return; }', 'Assign in a statement of its own'];
        yield 'increment in an expression' => ['$this->a = $i++;', 'Assign in a statement of its own'];
        yield 'float' => ['$this->a = 1.5;', 'TLA+ has no floating-point numbers'];
        yield 'concatenation' => ['$this->s = $this->s . "a";', 'Strings can be compared and stored, not built'];
        yield 'interpolation' => ['$this->s = "a{$this->s}";', 'Strings can be compared and stored, not built'];
        yield 'empty' => ['$this->f = empty($this->l);', 'Compare with [] or null'];
        yield 'new object' => ['$x = new \stdClass();', 'The model has one object'];
        yield 'clone' => ['$x = clone $this;', 'The model has one object'];
        yield 'cast' => ['$this->a = (int) $b;', 'Not supported: `(int) $b`'];
        yield 'closure' => ['$x = function () { return 1; };', 'Not supported'];
        yield 'short ternary' => ['$this->a = $i ?: 1;', 'Not supported: `$i ?: 1`'];
        yield 'bitwise and' => ['$this->a = $i & 1;', 'Not supported: `$i & 1`'];
        yield 'nullsafe' => ['$this->a = $this?->a;', 'Not supported'];
        yield 'error suppression' => ['$this->a = @$this->l[0];', 'Not supported'];
        yield 'superglobal' => ['$this->a = $GLOBALS["x"];', 'may be undefined here'];
        yield 'instanceof' => ['$this->f = $this instanceof \Countable;', 'Not supported'];

        yield 'big integer' => ['$this->a = 3000000000;', 'The integer 3000000000 does not fit in 32 bits'];
        yield 'PHP_INT_MAX' => ['$this->a = PHP_INT_MAX;', 'It does not fit in 32 bits'];
        yield 'global constant' => ['$this->a = E_ALL;', 'Not supported: `\E_ALL`'];
        yield 'constant of a missing class' => ['$this->a = Missing::X;', 'The class was not found'];
        yield 'missing constant' => ['$this->a = self::NOPE;', 'T does not declare it'];
        yield 'dynamic constant' => ['$this->a = $this::LIMIT;', 'Not supported: `$this::LIMIT`'];
        yield 'control characters' => ["\$this->s = \"a\\x01\";", 'Strings with control characters'];
        yield 'not UTF-8' => ["\$this->s = \"\\xff\";", 'Strings with control characters or that are not UTF-8'];

        yield 'variable variable' => ['$x = "i"; $this->a = $$x;', 'Not supported: `${$x}`'];
        yield 'undefined variable' => ['$this->a = $nope;', '$nope may be undefined here, or hold different types'];
        yield 'variable of two types' => ["if (\$b) { \$x = 1; } else { \$x = true; }\n\$y = \$x; //!", '$x may be undefined here, or hold different types'];
        yield 'dynamic property' => ['$x = "a"; $this->a = $this->$x;', 'Not supported'];
        yield 'property of a value' => ['$this->a = $i->x;', '`$i` is int'];
        yield 'missing property' => ['$this->a = $this->nope;', 'T does not declare the property $nope'];
        yield 'missing property of an enum' => ['$this->a = $this->c->nope;', 'Not supported: `$this->c->nope`'];
        yield 'null of the wrong kind of value' => ['$this->a = $this->s + 1;', 'string is used where the translation needs int'];
        yield 'wrong type stored' => ['$this->a = $b;', 'The property $a is int, but gets bool'];

        yield 'division' => ['$this->a = $i / 2;', 'Division may give a float; use intdiv()'];
        yield 'division assignment' => ['$this->a /= 2;', 'Division may give a float; use intdiv()'];
        yield 'concatenation assignment' => ['$this->s .= "x";', 'Strings can be compared and stored, not built'];
        yield 'bitwise assignment' => ['$this->a |= 2;', 'Not supported: `$this->a |= 2`'];
        yield 'power' => ['$this->a = 2 ** $i;', 'The exponent must be a literal'];
        yield 'negative power' => ['$this->a = 2 ** -1;', 'The exponent must be a literal'];

        yield 'loose null' => ['$this->f = $this->n == null;', '== finds null equal to 0, false, "" and []; use ==='];
        yield 'loose nullable' => ['$this->f = $this->n == 0;', '== finds null equal to 0, false, "" and []; use ==='];
        yield 'loose mix' => ['$this->f = $i == "a";', 'It compares int<0, 3> with string'];
        yield 'strict mix' => ['$this->f = $i === "a";', 'It compares int<0, 3> with string'];
        yield 'less than on strings' => ['$this->f = $this->s < "b";', 'string is used where the translation needs int'];
        yield 'identical maps' => ['$this->f = $this->m === ["x" => 1];', '=== on maps compares the order of their keys'];

        yield 'match with effects' => ['$this->a = match ($i) { $this->change() => 1, default => 3 };', 'A condition of match must not throw or change anything'];
        yield 'match with different types' => ['$x = match ($i) { 1 => 1, default => "a" };', 'This value is int on one path and string on another'];
        yield 'ternary with different types' => ['$x = $b ? 1 : "a";', 'This value is int on one path and string on another'];
        yield 'throw a variable' => ['throw $i;', 'Throw a new exception'];
        yield 'exception with effects' => ['throw new \LogicException((string) $this->change());', 'The arguments of an exception must not call or change anything'];

        yield 'isset of a call' => ['$this->f = isset($this->l[$this->change()]);', 'A key must not throw or change anything here'];
        yield 'isset of a character' => ['$this->f = isset($this->s[0]);', 'It reads an element of string'];
        yield 'coalesce of []' => ['$this->a = $this->l[] ?? 1;', 'Not supported'];
        yield 'element of a string' => ['$this->s = $this->s[0];', 'string is used where the translation needs'];
        yield 'key of the wrong type' => ['$this->a = $this->l["x"];', 'The key is string, and the array is list<int>'];
        yield 'nullable key' => ['$this->a = $this->l[$this->n];', 'The key is int|null'];
        yield 'reading []' => ['$this->a = $this->l[];', 'Not supported'];

        yield 'array by reference' => ['$this->l = [&$i];', 'Not supported'];
        yield 'array with and without keys' => ['$this->ids = [1 => 1, 2];', 'Give every element a key, or none'];
        yield 'array of mixed types' => ['$x = [1, "a"];', 'This array mixes int and string'];
        yield 'array with bool keys' => ['$x = [true => 1];', 'Keys must be integers or strings'];
        yield 'unpacked map' => ['$this->l = [...$this->m];', 'Only lists can be unpacked, not array<string, int>'];

        yield 'method of a parameter' => ['$i->run();', 'Only methods of $this and of enums can be called'];
        yield 'missing method' => ['$this->nope();', 'T does not declare this method'];
        yield 'static call of a missing class' => ['Missing::run();', 'The class was not found'];
        yield 'missing static method' => ['self::nope();', 'T does not declare this method'];
        yield 'static call of an instance method of an enum' => ['$x = Color::label();', 'The method is not static'];
        yield 'dynamic method' => ['$x = "change"; $this->$x();', 'Only methods of $this and of enums can be called'];
        yield 'unpacked arguments' => ['$this->a = $this->many(...$this->l);', 'Not supported'];
        yield 'first-class callable' => ['$x = $this->change(...);', 'Not supported'];
        yield 'unknown named argument' => ['$this->a = $this->many(z: 1);', 'T::many() does not declare this argument'];
        yield 'argument given twice' => ['$this->a = $this->many(1, x: 2);', '$x gets two values'];
        yield 'too many arguments' => ['$this->a = $this->many(1, 2, 3);', 'T::many() does not declare this argument'];
        yield 'missing argument' => ['$this->a = $this->many();', 'T::many() needs a value for $x'];
        yield 'argument of the wrong type' => ['$this->a = $this->many($b);', 'is int, but gets bool'];

        yield 'unknown function' => ['$this->a = strlen($this->s);', 'The function strlen() is not one the translation knows'];
        yield 'random' => ['$this->a = random_int(0, 3);', 'The function random_int() is not one the translation knows'];
        yield 'clock' => ['$this->a = time();', 'The function time() is not one the translation knows'];
        yield 'dynamic function' => ['$x = "abs"; $this->a = $x($i);', 'Not supported'];
        yield 'named argument of a function' => ['$this->a = abs(num: $i);', 'Pass the arguments of built-in functions by position'];
        yield 'array_pop of a variable inside an expression' => ['$x = [1]; $this->a = 1 + array_pop($x);', 'Assign its result in a statement of its own'];
        yield 'wrong number of arguments' => ['$this->a = count($this->l, 1);', 'With this number of arguments, count() is not supported'];
        yield 'array_values of a map' => ['$this->l = array_values($this->m);', 'depends on the order of the keys'];
        yield 'array_sum of strings' => ['$this->a = array_sum($this->words);', 'It sums values that are not integers'];
        yield 'array_merge of mixed lists' => ['$x = array_merge($this->l, $this->words);', 'It mixes list<int> and list<string>'];
        yield 'in_array with a variable third argument' => ['$this->f = in_array($i, $this->l, $b);', 'Its third argument must be a literal'];
        yield 'array_fill from 1' => ['$x = array_fill(1, 3, 0);', 'Only array_fill(0, <a literal count>, ...) is supported'];
        yield 'array_map with a function name' => ['$this->l = array_map("abs", $this->l);', 'Pass one array and an arrow function with one parameter'];
        yield 'callback that throws' => ['$this->l = array_map(fn (int $x) => intdiv(1, $x), $this->l);', 'A callback must not throw'];
        yield 'filter that may give null' => ['$this->l = array_values(array_filter($this->l, fn (int $x) => $this->maybe));', 'It may return null'];
        yield 'values of a filtered map' => ['$this->l = array_values(array_filter($this->m, fn (int $x) => $x > 1));', 'the order of its keys'];
        yield 'callback with another type' => ['$this->l = array_map(fn (string $x) => 1, $this->l);', 'Its parameter gets int'];

        yield 'assign to an unsupported target' => ['Color::$x = 1;', 'Only variables, properties of $this and their elements can be assigned'];
        yield 'destructuring' => ['[$x, $y] = $this->l;', 'Not supported'];
        yield 'reference' => ['$x = &$this->a;', 'Not supported'];
        yield 'change of an undefined variable' => ['$x += 1;', '$x may not have a value here'];
        yield '$this stored' => ['$x = $this;', '$this cannot be stored'];
        yield 'element of an undefined variable' => ['$x[] = 1;', '$x may be undefined here; assign [] to it first'];
        yield 'missing property assigned' => ['$this->nope = 1;', 'T does not declare the property $nope'];
        yield 'bool key' => ['$this->ids[$b] = 1;', 'The key is bool, and the array is array<int, int>'];
        yield 'bool key in a new array' => ['$x = []; $x[$b] = 1;', 'Keys must be integers or strings'];
        yield 'wrong element' => ['$this->l[0] = "a";', 'An element of list<int> gets string'];
        yield 'element of an integer' => ['$this->l[0][1] = 2;', 'An element of list<int> is not an array'];
        yield '[] on a map' => ['$this->ids[] = 1;', 'The key that [] gives in a map depends on keys used before'];
        yield 'compound []' => ['$this->l[] += 1;', 'Not supported'];
        yield 'unset of a property' => ['unset($this->a);', 'Only elements of arrays and variables can be unset'];
        yield 'unset in a list' => ['unset($this->l[0]);', 'It leaves a gap in list<int>'];
        yield 'unset of []' => ['unset($this->m[]);', 'Not supported: `$this->m[]`'];
        yield 'array_push of the wrong type' => ['array_push($this->l, "a");', 'It adds string to list<int>'];
        yield 'array_push unpacked' => ['array_push($this->l, ...$this->l);', 'Not supported'];
        yield 'array_push of nothing' => ['array_push();', 'Not supported'];
        yield 'array_pop with two arguments' => ['array_pop($this->l, 1);', 'Not supported'];
        yield 'array_pop of a map' => ['array_pop($this->m);', 'Which element of a map it takes depends on the order of the keys'];
    }

    #[DataProvider('bodies')]
    public function testRefusesABody(string $body, string $message, string $return = 'void'): void
    {
        $doc = '/** @param int<0, 3> $i */';
        $code = "<?php\nenum Color { case Red; case Green; public function label(): int { return 1; } }\nfinal class T {\n" . self::MEMBERS
            . "\n{$doc} public function run(int \$i, bool \$b): {$return} {\n{$body}\n}\n}\n";
        $this->assertRefused($code, $message, $body);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: int}> a file, part of the message, and the line when it is not marked */
    public static function files(): iterable
    {
        yield 'no class' => ['', 'This file declares no class', 1];
        yield 'several classes' => ["class A { private int \$a = 0; }\nclass B { private int \$b = 0; }", 'This file declares several classes; choose one with --class: A, B', 1];
        yield 'syntax error' => ["class A {\n private int = 0; //!\n}", 'Syntax error'];
        yield 'inheritance' => ['class A extends B { private int $a = 0; } //!', 'A extends B: inheritance is not supported'];
        yield 'abstract class' => ['abstract class A { private int $a = 0; } //!', 'A is abstract, so it has no objects to check'];
        yield 'trait' => ["class A { private int \$a = 0;\nuse B; //!\n}", 'Traits are not supported'];
        yield 'no properties' => ['class A { public function run(): void {} } //!', 'A has no properties, so it has no state to check'];
        yield 'static property' => ["class A { private int \$a = 0;\n private static int \$b = 0; //!\n}", 'The static property $b is not supported'];
        yield 'property hooks' => ["class A {\n public int \$a { get => 1; } //!\n}", 'Property hooks are not supported ($a)'];
        yield 'promoted property hooks' => ["class A { public function __construct(\n public int \$a { get => 1; } //!\n) {} }", 'Property hooks are not supported ($a)'];
        yield 'magic method' => ["class A { private int \$a = 0;\n public function __get(string \$name): int { return 1; } //!\n}", 'A::__get() is not supported'];
        yield 'reference parameter' => ["class A { private int \$a = 0;\n public function run(int &\$x): void { \$this->a = 1; } //!\n}", 'Reference parameters are not supported ($x)'];
        yield 'variadic parameter' => ["class A { private int \$a = 0;\n public function run(int ...\$x): void { \$this->a = 1; } //!\n}", 'Variadic parameters are not supported ($x)'];
        yield 'untyped property' => ["class A {\n private \$a = 0; //!\n}", 'Declare the native type of property $a'];
        yield 'untyped parameter' => ["class A { private int \$a = 0;\n public function run(\$x): void { \$this->a = 1; } //!\n}", 'Declare the native type of parameter $x'];
        yield 'array property without PHPDoc' => ["class A {\n private array \$a = []; //!\n}", 'The translation needs to know what the array in property $a holds: add `@var` with list<T> or array<K, V> to its PHPDoc'];
        yield 'array parameter without PHPDoc' => ["class A { private int \$a = 0;\n public function run(array \$x): void { \$this->a = 1; } //!\n}", 'the array in parameter $x holds: add `@param`'];
        yield 'array result without PHPDoc' => ["class A { private int \$a = 0; public function run(): void { \$this->a = \$this->all()[0]; }\n private function all(): array { return [1]; } //!\n}", 'the array in the result of all() holds: add `@return`'];
        yield 'coalesce of an element of a call with effects' => ["class A { private int \$a = 0; /** @return list<int> */ private function all(): array { \$this->a++; return [1]; }\n public function run(): void { \$this->a = \$this->all()[1] ?? 0; } //!\n}", 'Not supported: `$this->all()`'];
        yield '$this in a static method' => ["class A { private int \$a = 0; public function run(): void { \$this->a = self::get(); } private static function get(): int {\n return \$this->a; //!\n} }", 'There is no $this here'];
        yield 'recursive constant' => ["class A { private int \$a = 0; \n const LOOP = self::LOOP; //!\n public function run(): void { \$this->a = self::LOOP; } }", 'A::LOOP is recursive, which is not supported'];
        yield 'float constant' => ["class A { private int \$a = 0; \n const HALF = 0.5; //!\n public function run(): void { \$this->a = self::HALF; } }", 'TLA+ has no floating-point numbers'];
        yield 'recursive method' => ["class A { private int \$a = 0; public function run(): void { \$this->a = \$this->sum(3); }\n private function sum(int \$n): int { return \$n === 0 ? 0 : \$n + \$this->sum(\$n - 1); } //!\n}", 'A::sum() is recursive, which is not supported'];
        yield 'too many paths' => ['class A { private int $a = 0; public function run(): void { $this->f16(); } private function f0(): void { $this->a = 1; } '
            . implode(' ', array_map(static fn (int $n) => "private function f{$n}(): void { \$this->f" . ($n - 1) . '(); $this->f' . ($n - 1) . '(); }', range(1, 16))) . ' } //!', 'This method has too many paths to translate'];
        yield 'numeric string as a key' => ["class A {\n /** @var array<string, int> */ private array \$a = ['x' => 1]; //!\n public function run(): void { \$this->a['7'] = 1; }\n}", 'and the string "7" at'];
        yield 'loose comparison of numeric strings' => ["class A { private string \$a = '10'; private bool \$b = false; public function run(): void {\n \$this->b = \$this->a == '1e1'; //!\n} }", 'is numeric'];
        yield 'float property' => ["class A {\n private float \$a = 0.0; //!\n}", 'The type float of property $a is not supported'];
        yield 'mixed property' => ["class A {\n private mixed \$a = 0; //!\n}", 'The type mixed of property $a is not supported'];
        yield 'callable parameter' => ["class A { private int \$a = 0;\n public function run(callable \$x): void { \$this->a = 1; } //!\n}", 'The type callable of parameter $x is not supported'];
        yield 'union' => ["class A {\n private int|string \$a = 0; //!\n}", 'The type int|string of property $a is not supported'];
        yield 'object property' => ["class B {} class A { #[TlaPhp\\Php\\Attribute\\Invariant] public function ok(): bool { return true; }\n private ?B \$a = null; //!\n}", 'The type B of property $a is not translated: of all classes, only enums are'];
        yield 'unknown class' => ["class A {\n private Missing \$a; //!\n}", 'of all classes, only enums are, and this one was not found'];

        yield 'integer parameter without a domain' => ["class A { private int \$a = 0;\n public function run(int \$x): void { \$this->a = \$x; } //!\n}", '$x is int, which has no finite set of values to try. Use #[Range(min, max)], #[Values(...)] or `@param int<min, max> $x`'];
        yield 'string parameter without a domain' => ["class A { private string \$a = '';\n public function run(string \$x): void { \$this->a = \$x; } //!\n}", '$x is string, which has no finite set of values to try. Use #[Values(...)]'];
        yield 'half open range' => ["class A { private int \$a = 0;\n /** @param positive-int \$x */ public function run(int \$x): void { \$this->a = \$x; } //!\n}", 'has no finite set of values to try'];
        yield 'range without a maximum' => ["class A { private int \$a = 0;\n public function run(#[TlaPhp\\Php\\Attribute\\Range(1)] int \$x): void { \$this->a = \$x; } //!\n}", '#[Range] needs a minimum and a maximum'];
        yield 'range of strings' => ["class A { private string \$a = '';\n public function run(#[TlaPhp\\Php\\Attribute\\Range(1, 2)] string \$x): void { \$this->a = \$x; } //!\n}", '#[Range] is for integers, and $x is string'];
        yield 'no values' => ["class A { private int \$a = 0;\n public function run(#[TlaPhp\\Php\\Attribute\\Values] int \$x): void { \$this->a = \$x; } //!\n}", '#[Values] needs at least one value'];
        yield 'values of another type' => ["class A { private int \$a = 0;\n public function run(#[TlaPhp\\Php\\Attribute\\Values('a')] int \$x): void { \$this->a = \$x; } //!\n}", '$x is int, but gets \'a\' (string)'];
        yield 'big bound' => ["class A { private int \$a = 0;\n /** @param int<0, 9999999999> \$x */ public function run(int \$x): void { \$this->a = \$x; } //!\n}", 'The integer 9999999999 does not fit in 32 bits'];
        yield 'default that is not constant' => ["class A {\n private int \$a = 1 + PHP_VERSION_ID; //!\n}", 'Not supported: `\PHP_VERSION_ID`'];
        yield 'default that divides by zero' => ["class A {\n private int \$a = 1 % 0; //!\n}", 'This constant expression is not supported'];
        yield 'default of another type' => ["class A {\n private int \$a = 'x'; //!\n}", "The property \$a is int, but gets 'x' (string)"];

        yield 'private constructor' => ["class A { private int \$a = 0;\n private function __construct() {} //!\n}", 'The constructor is not public'];
        yield 'uninitialized property' => ["class A { private int \$a;\n public function __construct(bool \$b) { if (\$b) { \$this->a = 1; }\n } //!\n}", 'The property $a is not initialized on every path of the constructor'];
        yield 'uninitialized without a constructor' => ['class A { private int $a; } //!', 'The property $a is not initialized'];
        yield 'uninitialized property changed' => ["class A { private int \$a; public function __construct() {\n \$this->a += 1; //!\n } }", '$this->a may not have a value here'];
        yield 'uninitialized property read' => ["class A { private int \$a; public function __construct() {\n \$this->a = \$this->a; //!\n } }", 'may not be initialized'];
        yield 'uninitialized array' => ["class A { /** @var list<int> */ private array \$a; public function __construct() {\n \$this->a[] = 1; //!\n } }", 'The property $a may not be initialized here'];
        yield 'readonly assigned on some paths' => ["class A { private readonly int \$a; public function __construct(bool \$b) {\n if (\$b) { \$this->a = 1; } //!\n \$this->a = 2; } }", 'The readonly property $a is assigned on some paths only'];
        yield 'readonly assigned in a loop' => ["class A { private readonly int \$a; private int \$n; public function __construct() { \$this->n = 0;\n for (\$i = 0; \$i < 2; \$i++) { \$this->a = 1; } //!\n } }", 'The readonly property $a is assigned in a loop'];

        yield 'invariant with a parameter' => ["use TlaPhp\\Php\\Attribute\\Invariant; class A { private int \$a = 0;\n #[Invariant] public function ok(bool \$x): bool { return \$x; } //!\n}", 'An invariant must be a method without parameters that returns bool'];
        yield 'constraint that is not bool' => ["use TlaPhp\\Php\\Attribute\\Constraint; class A { private int \$a = 0;\n #[Constraint] public function ok(): int { return 1; } //!\n}", 'A constraint must be a method without parameters that returns bool'];
        yield 'eventually that may be null' => ["use TlaPhp\\Php\\Attribute\\Eventually; class A { private int \$a = 0;\n #[Eventually] public function ok(): ?bool { return null; } //!\n}", 'A temporal property must be a method without parameters that returns bool'];
        yield 'invariant that changes the object' => ["use TlaPhp\\Php\\Attribute\\Invariant; class A { private int \$a = 0; #[Invariant] public function ok(): bool { \$this->a = 1;\n return true; } //!\n}", 'An invariant must not change properties'];
        yield 'eventually after nothing' => ["use TlaPhp\\Php\\Attribute\\Eventually; class A { private int \$a = 0;\n #[Eventually(after: 'nope')] public function ok(): bool { return true; } //!\n}", '#[Eventually] needs the name of a method of this class in `after`'];
        yield 'fairness of a method that changes nothing' => ["use TlaPhp\\Php\\Attribute\\Fair; class A { private int \$a = 0;\n #[Fair] public function get(): int { return \$this->a; } //!\n}", 'A::get() changes nothing, so #[Fair] has no meaning on it'];
        yield 'method of an interface constant holder without a body' => ["enum B { case X; abstract public static function make(): int;\n } class A { private int \$a = 0; public function run(): void { \$this->a = B::make(); } }", 'B::make() has no body', 2];
    }

    #[DataProvider('files')]
    public function testRefusesAFile(string $code, string $message, ?int $line = null): void
    {
        $this->assertRefused("<?php\n{$code}\n", $message, null, $line);
    }

    private function assertRefused(string $code, string $message, ?string $body, ?int $line = null): void
    {
        $lines = explode("\n", $code);
        foreach ($lines as $index => $text) {
            if ($line === null && str_ends_with(rtrim($text), '//!')) {
                $line = $index + 1;
            }
        }
        if ($line === null && $body !== null) {
            $line = (int) array_search(explode("\n", $body)[0], $lines, true) + 1;
        }
        $file = tempnam(sys_get_temp_dir(), 'tla-php-');
        self::assertIsString($file);
        try {
            file_put_contents($file, $code);
            Translator::translate($file);
            self::fail('It was translated');
        } catch (TranslationFailure $failure) {
            self::assertStringContainsString($message, $failure->errors[0]->reason);
            self::assertSame([$file, $line], [$failure->errors[0]->phpFile, $failure->errors[0]->phpLine], $failure->getMessage());
            self::assertCount(1, $failure->errors, $failure->getMessage());
        } finally {
            unlink($file);
        }
    }
}
