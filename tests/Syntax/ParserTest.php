<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Syntax;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\AstPrinter;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Parser;

final class ParserTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function provideExpressions(): iterable
    {
        // Precedence
        yield 'times before plus' => ['a + b * c', '(+ a (* b c))'];
        yield 'minus binds tighter than plus' => ['a + b - c', '(+ a (- b c))'];
        yield 'left associative' => ['a - b - c', '(- (- a b) c)'];
        yield 'membership and conjunction' => ['x \in S /\ y = 1', '(/\ (\in x S) (= y 1))'];
        yield 'negation over equality' => ['~ a = b', '(~ (= a b))'];
        yield 'negation under conjunction' => ['~ a /\ b', '(/\ (~ a) b)'];
        yield 'unary minus under power' => ['-a ^ 2', '(-. (^ a 2))'];
        yield 'implication lowest' => ['a /\ b => c \/ d', '(=> (/\ a b) (\/ c d))'];
        yield 'prime' => ["x' = x + 1", "(= (' x) (+ x 1))"];
        yield 'application and fields' => ['f[x][y, z].w', '(. (apply (apply f x) y z) w)'];
        yield 'range' => ['1..N', '(.. 1 N)'];
        yield 'leads to' => ['P ~> Q', '(~> P Q)'];
        yield 'temporal prefixes' => ['<>[]P', '(<> ([] P))'];
        yield 'domain' => ['DOMAIN f \cup S', '(\cup (DOMAIN f) S)'];
        // Quantifiers and sets
        yield 'bounded quantifier' => ['\A x \in S, y \in T : x < y', '(\A [x \in S, y \in T] (< x y))'];
        yield 'unbounded quantifier' => ['\E x, y : P(x)', '(\E [x y] (P x))'];
        yield 'tuple bound' => ['\E <<x, y>> \in S \X T : x = y', '(\E [<<x y>> \in (\X S T)] (= x y))'];
        yield 'quantifier body extends right' => ['a /\ \A x : P /\ Q', '(/\ a (\A [x] (/\ P Q)))'];
        yield 'choose' => ['CHOOSE x \in S : TRUE', '(CHOOSE [x \in S] TRUE)'];
        yield 'set filter' => ['{x \in S : x > 1}', '(filter [x \in S] (> x 1))'];
        yield 'set map' => ['{x * 2 : x \in 1..3}', '(map (* x 2) [x \in (.. 1 3)])'];
        yield 'set enumeration' => ['{1, "a", {}}', '(set 1 "a" (set))'];
        yield 'set of a membership test' => ['{x \in S}', '(set (\in x S))'];
        yield 'subset and union' => ['SUBSET (S \cup UNION T)', '(SUBSET (\cup S (UNION T)))'];
        // Functions, records, tuples
        yield 'function constructor' => ['[x \in S, y \in T |-> x + y]', '(fn [x \in S, y \in T] (+ x y))'];
        yield 'record' => ['[a |-> 1, b |-> "s"]', '(record (a 1) (b "s"))'];
        yield 'record set' => ['[a : S, b : T]', '(recordset (a S) (b T))'];
        yield 'function set' => ['[S -> T]', '(-> S T)'];
        yield 'except' => ['[f EXCEPT ![1] = @ + 1, !.a[2] = 3]', '(EXCEPT f (![1] (+ @ 1)) (!.a[2] 3))'];
        yield 'tuple' => ['<<1, <<>>>>', '(tuple 1 (tuple))'];
        yield 'cartesian product' => ['A \X B \X C', '(\X A B C)'];
        yield 'nested product keeps parentheses' => ['(A \X B) \X C', '(\X (\X A B) C)'];
        // Control
        yield 'if' => ['IF a THEN b ELSE c + 1', '(IF a b (+ c 1))'];
        yield 'case' => ['CASE x = 1 -> 2 [] x = 2 -> 3 [] OTHER -> 4', '(CASE ((= x 1) 2) ((= x 2) 3) (OTHER 4))'];
        yield 'let' => ['LET f(x) == x + 1 g == 2 IN f(g)', '(LET [(def f [x] (+ x 1)) (def g 2)] (f g))'];
        yield 'lambda' => ['Op(LAMBDA x, y : x + y, 0)', '(Op (LAMBDA [x y] (+ x y)) 0)'];
        yield 'label' => ['lbl :: x > 1', '(:: lbl (> x 1))'];
        yield 'label with parameters' => ['\A i \in S : P0(i) :: i > 1', '(\A [i \in S] (:: P0[i] (> i 1)))'];
        // Names
        yield 'instance names' => ['M!Op(1) + M(2)!N!x', '(+ (M!Op 1) (M 2)!N!x)'];
        yield 'instance operator symbol' => ['R!+(a, b)', '(R!+ a b)'];
        yield 'positional selector' => ['Init!1', 'Init!1'];
        yield 'operator as argument' => ['FoldSet(+, 0, S)', '(FoldSet + 0 S)'];
        yield 'built-in sets' => ['x \in BOOLEAN \cup STRING', '(\in x (\cup BOOLEAN STRING))'];
        yield 'based numbers' => ['\h1F + \b101', '(+ 31 5)'];
        // Actions and fairness
        yield 'box action and fairness' => ['Init /\ [][Next]_vars /\ WF_vars(Next)', '(/\ (/\ Init ([] ([]_ Next vars))) (WF vars Next))'];
        yield 'angle action' => ['ENABLED <<A>>_<<x, y>>', '(ENABLED (<<>>_ A (tuple x y)))'];
        yield 'qualified subscript' => ['[][M!Next]_M!vars', '([] ([]_ M!Next M!vars))'];
        yield 'unchanged' => ['UNCHANGED <<x, y>>', '(UNCHANGED (tuple x y))'];
    }

    #[DataProvider('provideExpressions')]
    public function testParsesExpressions(string $source, string $expected): void
    {
        self::assertSame($expected, AstPrinter::print(Parser::parseExpression($source)));
    }

    /** @return iterable<string, array{string}> */
    public static function provideAmbiguousExpressions(): iterable
    {
        yield 'conjunction and disjunction' => ['a /\ b \/ c'];
        yield 'chained equality' => ['a = b = c'];
        yield 'membership and equality' => ['x \in S = T'];
    }

    #[DataProvider('provideAmbiguousExpressions')]
    public function testRejectsOverlappingPrecedence(string $source): void
    {
        $this->expectException(TlaSyntaxError::class);
        $this->expectExceptionMessage('need parentheses');
        Parser::parseExpression($source);
    }

    public function testParsesBulletedListsByColumn(): void
    {
        $module = <<<'TLA'
            ---- MODULE M ----
            A == /\ x = 1
                 /\ \/ y = 2
                    \/ y = 3
                 /\ z
            B == 1
            ====
            TLA;
        self::assertSame(
            "(module M\n  (def A (/\\ (= x 1) (\\/ (= y 2) (= y 3)) z))\n  (def B 1))",
            AstPrinter::print(Parser::parseModule($module)),
        );
    }

    public function testEndsBulletAtALeftToken(): void
    {
        $module = <<<'TLA'
            ---- MODULE M ----
            A == \/ /\ a
                    /\ b
                 \/ c
            ====
            TLA;
        self::assertSame("(module M\n  (def A (\\/ (/\\ a b) c)))", AstPrinter::print(Parser::parseModule($module)));
    }

    public function testParsesEveryKindOfUnit(): void
    {
        $module = <<<'TLA'
            ---- MODULE M ----
            EXTENDS Naturals, Sequences
            CONSTANTS N, F(_, _), _ ++ _
            VARIABLE x
            ASSUME NPos == N > 0
            RECURSIVE Sum(_)
            Sum(S) == IF S = {} THEN 0 ELSE LET e == CHOOSE e \in S : TRUE IN e + Sum(S \ {e})
            a ** b == a * b
            -. a == 0 - a
            a ^+ == a
            f[i \in 1..N] == IF i = 1 THEN 1 ELSE i * f[i - 1]
            LOCAL Helper(G(_), y) == G(y)
            INSTANCE Other WITH p <- 1, q <- x
            I(c) == INSTANCE Other WITH p <- c
            THEOREM Safe == x \in Nat
            ----
            Last == TRUE
            ====
            TLA;
        $expected = <<<'TEXT'
            (module M (extends Naturals Sequences)
              (constants N F/2 ++/2)
              (variables x)
              (assume NPos (> N 0))
              (recursive Sum/1)
              (def Sum [S] (IF (= S (set)) 0 (LET [(def e (CHOOSE [e \in S] TRUE))] (+ e (Sum (\ S (set e)))))))
              (def ** [a b] (* a b))
              (def -. [a] (- 0 a))
              (def ^+ [a] a)
              (fundef f [i \in (.. 1 N)] (IF (= i 1) 1 (* i (apply f (- i 1)))))
              (local def Helper [G/1 y] (G y))
              (instance Other (p <- 1) (q <- x))
              (instance I[c] Other (p <- c))
              (theorem Safe (\in x Nat))
              (def Last TRUE))
            TEXT;
        self::assertSame($expected, AstPrinter::print(Parser::parseModule($module)));
    }

    public function testParsesTheCounterFixture(): void
    {
        $module = Parser::parseModule((string) file_get_contents(__DIR__ . '/../fixtures/Counter.tla'));
        self::assertSame('Counter', $module->name);
        self::assertSame(['Naturals'], $module->extends);
        self::assertCount(10, $module->units);
    }

    public function testReportsWhereAnErrorIs(): void
    {
        $this->expectException(TlaSyntaxError::class);
        $this->expectExceptionMessage('Bad.tla:3:1: Expected an expression, found end of module');
        Parser::parseModule("---- MODULE Bad ----\nx == 1 +\n====", 'Bad.tla');
    }

    public function testRequiresTheEndLine(): void
    {
        $this->expectException(TlaSyntaxError::class);
        $this->expectExceptionMessage('Missing `====`');
        Parser::parseModule("---- MODULE M ----\nx == 1\n");
    }

    public function testSkipsProofsAsTlcDoes(): void
    {
        $module = Parser::parseModule(<<<'TLA'
            ---- MODULE M ----
            THEOREM T == TRUE
            <1>1. TRUE
              OBVIOUS
            <1> QED
              BY <1>1 DEF T
            LEMMA ASSUME NEW x PROVE x = x
            USE DEF T
            x == 1
            PROOF OBVIOUS
            ASSUME x = 1
            ====
            TLA);
        self::assertCount(3, $module->units);
        self::assertInstanceOf(Theorem::class, $module->units[0]);
        self::assertInstanceOf(OperatorDef::class, $module->units[1]);
        self::assertInstanceOf(Assume::class, $module->units[2]);
    }
}
