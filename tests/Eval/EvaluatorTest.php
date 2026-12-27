<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Eval;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\Values;

final class EvaluatorTest extends TestCase
{
    private static function evaluate(string $expression): string
    {
        $module = Parser::parseModule("---- MODULE T ----\nEXTENDS Integers, Sequences, FiniteSets, TLC, Bags\n====");
        return Values::format((new Model($module, null))->evaluate($expression));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideExpressions(): iterable
    {
        // Integers: TLC floors \div and %.
        yield 'arithmetic' => ['1 + 2 * 3 - 4', '3'];
        yield 'div floors' => ['(-7) \div 2', '-4'];
        yield 'mod is never negative' => ['(-7) % 3', '2'];
        yield 'power' => ['2 ^ 10', '1024'];
        yield 'unary minus' => ['-(3 - 5)', '2'];
        yield 'range' => ['2..4', '2..4'];
        yield 'empty range' => ['3..1', '{}'];
        // Booleans and sets
        yield 'boolean ops' => ['TRUE /\ (FALSE \/ ~FALSE) => TRUE', 'TRUE'];
        yield 'set normalization' => ['{3, 1, 2, 1}', '{1, 2, 3}'];
        yield 'union' => ['{1, 2} \cup {2, 3}', '{1, 2, 3}'];
        yield 'intersection' => ['{1, 2} \cap {2, 3}', '{2}'];
        yield 'difference' => ['{1, 2} \ {2, 3}', '{1}'];
        yield 'subset' => ['{1} \subseteq {1, 2}', 'TRUE'];
        yield 'power set' => ['SUBSET {1, 2}', '{{}, {1}, {2}, {1, 2}}'];
        yield 'big union' => ['UNION {{1}, {2, 3}}', '{1, 2, 3}'];
        yield 'filter' => ['{x \in 1..10 : x % 3 = 0}', '{3, 6, 9}'];
        yield 'map' => ['{x * x : x \in -2..2}', '{0, 1, 4}'];
        yield 'membership in infinite set' => ['5 \in Nat \ {0}', 'TRUE'];
        yield 'negative not natural' => ['-1 \in Nat', 'FALSE'];
        yield 'boolean set' => ['BOOLEAN', '{FALSE, TRUE}'];
        yield 'cardinality' => ['Cardinality(SUBSET (1..10))', '1024'];
        yield 'product' => ['{1, 2} \X {"a"}', '{<<1, "a">>, <<2, "a">>}'];
        yield 'function set' => ['[{1, 2} -> {0, 1}]', '{<<0, 0>>, <<0, 1>>, <<1, 0>>, <<1, 1>>}'];
        yield 'record set' => ['[a : {1}, b : {TRUE, FALSE}]', '{[a |-> 1, b |-> FALSE], [a |-> 1, b |-> TRUE]}'];
        yield 'sets of sets order by size' => ['{{1, 2}, {3}, {}}', '{{}, {3}, {1, 2}}'];
        // Quantifiers
        yield 'forall' => ['\A x \in 1..5 : x > 0', 'TRUE'];
        yield 'exists' => ['\E x, y \in 1..3 : x + y = 6', 'TRUE'];
        yield 'tuple bound' => ['\E <<a, b>> \in {1, 2} \X {3} : a + b = 5', 'TRUE'];
        yield 'choose takes the first' => ['CHOOSE x \in 1..10 : x * x > 20', '5'];
        // Functions, tuples, records
        yield 'function over 1..n is a tuple' => ['[i \in 1..3 |-> i * i]', '<<1, 4, 9>>'];
        yield 'function over strings is a record' => ['[s \in {"b", "a"} |-> 0]', '[a |-> 0, b |-> 0]'];
        yield 'other functions' => ['[i \in {0, 5} |-> i]', '(0 :> 0 @@ 5 :> 5)'];
        yield 'tuple equals function' => ['<<1, 2>> = [i \in 1..2 |-> i]', 'TRUE'];
        yield 'empty function is the empty tuple' => ['[i \in {} |-> i]', '<<>>'];
        yield 'two-argument function' => ['LET f == [a, b \in 1..2 |-> a * b] IN f[2, 2]', '4'];
        yield 'domain' => ['DOMAIN [a |-> 1, b |-> 2]', '{"a", "b"}'];
        yield 'except' => ['LET f == <<1, 2, 3>> IN [f EXCEPT ![2] = @ * 10]', '<<1, 20, 3>>'];
        yield 'nested except' => ['LET r == [a |-> [b |-> 1]] IN [r EXCEPT !.a.b = 5, !.a.b = @ + 1]', '[a |-> [b |-> 6]]'];
        yield 'except outside domain' => ['LET f == <<1>> IN [f EXCEPT ![5] = 0]', '<<1>>'];
        yield 'field access' => ['[a |-> 1, b |-> 2].b', '2'];
        yield 'an unused argument is not evaluated' => ['LET If(p, a, b) == IF p THEN a ELSE b IN If(TRUE, 1, 1 + "a")', '1'];
        yield 'recursion through an argument' => [
            'LET Or(p, q) == p \/ q RECURSIVE Even(_) Even(n) == Or(n = 0, n # 1 /\ Even(n - 2)) IN <<Even(6), Even(7)>>',
            '<<TRUE, FALSE>>',
        ];
        yield 'errors never reached' => ['<<IF TRUE THEN 1 ELSE Nope(2), FALSE /\ 99999999999 = 1, CASE TRUE -> 2 [] OTHER -> 1.5>>', '<<1, FALSE, 2>>'];
        yield 'a bound name hides an outer one' => ['LET x == 1 F(y) == x + y IN {F(x) : x \in {10, 20}}', '{11, 21}'];
        yield 'lazy functions capture their names' => ['LET F(k) == [n \in Nat |-> n * k] g == F(2) h == F(3) IN <<g[5], h[5]>>', '<<10, 15>>'];
        yield 'colon arrow' => ['(1 :> "a") @@ (1 :> "b") @@ (3 :> "c")', '(1 :> "a" @@ 3 :> "c")'];
        // Control and definitions
        yield 'if' => ['IF 1 > 2 THEN "a" ELSE "b"', '"b"'];
        yield 'case' => ['CASE 1 > 2 -> "a" [] 2 > 1 -> "b" [] OTHER -> "c"', '"b"'];
        yield 'let' => ['LET sq(n) == n * n k == 3 IN sq(k)', '9'];
        yield 'recursive operator' => ['LET RECURSIVE fib(_) fib(n) == IF n < 2 THEN n ELSE fib(n - 1) + fib(n - 2) IN fib(15)', '610'];
        yield 'recursive function' => ['LET f[n \in Nat] == IF n = 0 THEN 1 ELSE n * f[n - 1] IN f[10]', '3628800'];
        yield 'lambda' => ['SelectSeq(<<1, 2, 3, 4>>, LAMBDA x : x % 2 = 0)', '<<2, 4>>'];
        yield 'operator argument' => ['SortSeq(<<3, 1, 2>>, <)', '<<1, 2, 3>>'];
        // Standard modules
        yield 'sequences' => ['Append(<<1>>, 2) \o Tail(<<0, 3>>)', '<<1, 2, 3>>'];
        // TLC 1.8.0 printed these: its strings are made of UTF-16 units, and half a character prints as `?`.
        yield 'length of a string that is not ASCII' => ['<<Len("é"), Len("日本"), Len("😀")>>', '<<1, 2, 2>>'];
        yield 'part of a string that is not ASCII' => ['SubSeq("é日本", 2, 3)', '"日本"'];
        yield 'half a character' => ['SubSeq("a😀b", 2, 2)', '"?"'];
        yield 'two halves' => ['LET t == "a😀b" IN SubSeq(t, 1, 2) \\o SubSeq(t, 3, 4) = t', 'TRUE'];
        yield 'two halves that do not fit' => ['LET t == "😀" IN SubSeq(t, 2, 2) \\o SubSeq(t, 1, 1) = t', 'FALSE'];
        yield 'subseq' => ['SubSeq(<<1, 2, 3, 4>>, 2, 3)', '<<2, 3>>'];
        yield 'strings are sequences' => ['Len("abc") + Len(<<>>)', '3'];
        yield 'seq membership' => ['<<1, 2>> \in Seq({1, 2})', 'TRUE'];
        yield 'permutations' => ['Cardinality(Permutations({1, 2, 3}))', '6'];
        yield 'to string' => ['ToString(<<1, "a">>)', '"<<1, \"a\">>"'];
        yield 'bags' => ['SetToBag({1, 2}) (+) SetToBag({2})', '<<1, 2>>'];
        yield 'bag cardinality' => ['BagCardinality(SetToBag({"a", "b"}) (+) SetToBag({"a"}))', '3'];
    }

    #[DataProvider('provideExpressions')]
    public function testEvaluatesLikeTlc(string $expression, string $expected): void
    {
        self::assertSame($expected, self::evaluate($expression));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideErrors(): iterable
    {
        yield 'overflow' => ['2147483647 + 1', 'Overflow'];
        yield 'comparing across types' => ['1 = "a"', 'Attempted to check equality of integer 1 with string "a"'];
        yield 'comparing across types inside a record' => ['[a |-> 1, b |-> 1] = [a |-> 1, b |-> "x"]', 'Attempted to check equality of integer 1 with string "x"'];
        yield 'looking for a tuple among others of another type' => ['<<1>> \\in {<<"a">>}', 'Attempted to check equality of integer 1 with string "a"'];
        yield 'mixed set' => ['{1, "a"}', 'Attempted to compare'];
        yield 'membership across types' => ['1 \in {"a"}', 'Attempted to check if 1'];
        yield 'outside the domain' => ['<<1, 2>>[3]', 'which is not in the domain of the function'];
        yield 'missing field' => ['[a |-> 1].b', 'nonexistent field `b`'];
        yield 'head of empty' => ['Head(<<>>)', 'Head to the empty sequence'];
        yield 'division by a negative number' => ['4 \div (0 - 2)', 'The second argument of \div should be a positive number, but instead it is:'];
        yield 'division by zero' => ['1 \div 0', 'The second argument of \div is 0.'];
        yield 'mod of negative' => ['1 % -1', 'The second argument of % should be a positive number'];
        yield 'case without a match' => ['CASE FALSE -> 1', 'CASE with no conditions true'];
        yield 'choose without a match' => ['CHOOSE x \in {1} : FALSE', 'no element of S satisfied P'];
        yield 'unbounded quantifier' => ['\E x : x = 1', 'unbounded quantifier'];
        yield 'infinite enumeration' => ['\A n \in Nat : n >= 0', 'infinite set Nat'];
        yield 'non-boolean condition' => ['IF 1 THEN 2 ELSE 3', 'Expected a boolean'];
        yield 'not a sequence' => ['LET x == 1 IN x \o x', 'The first argument of \o should be a sequence'];
        yield 'unknown name' => ['Foo + 1', 'Unknown operator `Foo`'];
        yield 'prime outside an action' => ["1'", 'primed expression'];
    }

    #[DataProvider('provideErrors')]
    public function testFailsLikeTlc(string $expression, string $message): void
    {
        $this->expectException(TlaEvaluationError::class);
        $this->expectExceptionMessage($message);
        self::evaluate($expression);
    }

    public function testAssertFailsWithItsOwnError(): void
    {
        $this->expectException(TlaAssertionError::class);
        $this->expectExceptionMessage("The first argument of Assert evaluated to FALSE; the second argument was:\n\"boom\"");
        self::evaluate('Assert(1 > 2, "boom")');
    }

    public function testPrintWritesTheValue(): void
    {
        $printed = [];
        $module = Parser::parseModule("---- MODULE T ----\nEXTENDS TLC\n====");
        $model = new Model($module, null, [], function (string $text) use (&$printed): void {
            $printed[] = $text;
        });
        self::assertSame('42', Values::format($model->evaluate('Print(<<"hi", 1>>, 42)')));
        self::assertSame(['<<"hi", 1>>  42'], $printed);
    }
}
