<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Eval;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Parser;

/** What SANY 2.2 (TLC 1.8.0) says of the same modules. */
final class NameCheckerTest extends TestCase
{
    #[DataProvider('provideAccepted')]
    public function testAcceptsWhatSanyAccepts(string $module): void
    {
        $this->expectNotToPerformAssertions();
        self::load($module);
    }

    #[DataProvider('provideRefused')]
    public function testRefusesWhatSanyRefuses(string $module): void
    {
        $this->expectException(TlaSyntaxError::class);
        self::load($module);
    }

    public function testSaysWhereTheOtherDefinitionIs(): void
    {
        $this->expectExceptionMessage('<test>:4:9: `K` is already defined or declared, at <test>:3:10');
        self::load("\nCONSTANT K\nA == \\E K \\in {1} : TRUE");
    }

    public function testTheModulesOfAnInstanceAreChecked(): void
    {
        $this->expectExceptionMessage('INSTANCE Inner gives no value to its variable `x`');
        self::load("---- MODULE Inner ----\nVARIABLE x\n====\nI == INSTANCE Inner");
    }

    private static function load(string $module): void
    {
        new Model(Parser::parseModule("---- MODULE Test ----\n{$module}\n====", '<test>'), null);
    }

    /** @return iterable<string, array{string}> */
    public static function provideAccepted(): iterable
    {
        yield 'AndNot' => [implode("\n", ['EXTENDS Integers', 'c == TRUE /\\ ~TRUE'])];
        yield 'BoundLaterOp' => [implode("\n", ['EXTENDS Integers', 'A == \\E K \\in {1} : K = 1', 'K == 1'])];
        yield 'BoundSelfSet' => [implode("\n", ['EXTENDS Integers', 'A == \\A x : \\E y \\in x : \\A z \\in y : TRUE'])];
        yield 'BoundSetShadow' => [implode("\n", ['EXTENDS Integers', 'A == \\E x \\in {x \\in {1} : TRUE} : x = 1'])];
        yield 'CupDomain' => [implode("\n", ['EXTENDS Integers', 'f == <<1>>', 'c == {1} \\cup DOMAIN f'])];
        yield 'CupQuant' => [implode("\n", ['EXTENDS Integers', 'c == {1} \\cup CHOOSE x \\in {{1}} : TRUE'])];
        yield 'CupSubset' => [implode("\n", ['EXTENDS Integers', 'f == {1}', 'c == {1} \\cup SUBSET f'])];
        yield 'CupUnion' => [implode("\n", ['EXTENDS Integers', 'f == {{1}}', 'c == {1} \\cup UNION f'])];
        yield 'DomPrime' => [implode("\n", ['EXTENDS Integers', 'VARIABLE x', 'c == DOMAIN x\''])];
        yield 'DomainUnion' => [implode("\n", ['EXTENDS Integers', 'f == {{1}}', 'c == DOMAIN UNION f'])];
        yield 'DotsNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 .. -3'])];
        yield 'DupConst' => [implode("\n", ['EXTENDS Integers', 'CONSTANT K', 'CONSTANT K'])];
        yield 'DupVarVar' => [implode("\n", ['EXTENDS Integers', 'VARIABLE K', 'VARIABLE K'])];
        yield 'EqNot' => [implode("\n", ['EXTENDS Integers', 'c == TRUE = ~TRUE'])];
        yield 'EqUnion' => [implode("\n", ['EXTENDS Integers', 'f == {{1}}', 'c == {1} = UNION f'])];
        yield 'FieldOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == [K |-> 1].K'])];
        yield 'FunRec' => [implode("\n", ['EXTENDS Integers', 'f[n \\in Nat] == IF n = 0 THEN 0 ELSE f[n-1]'])];
        yield 'InfixDef' => [implode("\n", ['EXTENDS Integers', 'a ++ b == a', 'c == 1 ++ 2'])];
        yield 'LabelDup' => [implode("\n", ['EXTENDS Integers', 'A == l1 :: 1', 'B == l1 :: 1'])];
        yield 'LetBoundInDef' => [implode("\n", ['EXTENDS Integers', 'A == LET K == \\E K \\in {1} : TRUE IN K'])];
        yield 'LetSiblings' => [implode("\n", ['EXTENDS Integers', 'A == (LET K == 2 IN K) + (LET K == 3 IN K)'])];
        yield 'MinusDomain' => [implode("\n", ['EXTENDS Integers', 'f == <<1>>', 'c == DOMAIN f \\cup {1}'])];
        yield 'MinusNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 - -3'])];
        yield 'ModNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 % -3'])];
        yield 'MulIf' => [implode("\n", ['EXTENDS Integers', 'c == 2 * IF TRUE THEN 1 ELSE 2'])];
        yield 'NegMul' => [implode("\n", ['EXTENDS Integers', 'c == -2 * 3'])];
        yield 'NegNeg' => [implode("\n", ['EXTENDS Integers', 'c == - -3'])];
        yield 'NegPlus' => [implode("\n", ['EXTENDS Integers', 'c == -2 + 3'])];
        yield 'NegPow' => [implode("\n", ['EXTENDS Integers', 'c == -2 ^ 3'])];
        yield 'NestedMod' => [implode("\n", ['EXTENDS Integers', 'K == 1', '---- MODULE Inner ----', 'Z == K', '====', 'INSTANCE Inner'])];
        yield 'NotEq' => [implode("\n", ['EXTENDS Integers', 'c == ~TRUE = TRUE'])];
        yield 'NotNot' => [implode("\n", ['EXTENDS Integers', 'c == ~~TRUE'])];
        yield 'PlusIf' => [implode("\n", ['EXTENDS Integers', 'c == 1 + IF TRUE THEN 1 ELSE 2'])];
        yield 'PlusNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 + -3'])];
        yield 'RecYes' => [implode("\n", ['EXTENDS Integers', 'RECURSIVE H(_)', 'H(n) == IF n = 0 THEN 0 ELSE H(n-1)'])];
        yield 'SelfBound' => [implode("\n", ['EXTENDS Integers', 'K == \\E K \\in {1} : TRUE'])];
        yield 'SubsetSubset' => [implode("\n", ['EXTENDS Integers', 'c == SUBSET SUBSET {1}'])];
        yield 'UnionDomain' => [implode("\n", ['EXTENDS Integers', 'f == <<1>>', 'c == UNION DOMAIN f'])];
        yield 'XDomain' => [implode("\n", ['EXTENDS Integers', 'f == <<1>>', 'c == {1} \\X DOMAIN f'])];
    }

    /** @return iterable<string, array{string}> */
    public static function provideRefused(): iterable
    {
        yield 'ArityExtra' => [implode("\n", ['EXTENDS Integers', 'F == 1', 'A == F(1)'])];
        yield 'ArityMissing' => [implode("\n", ['EXTENDS Integers', 'F(x) == x', 'A == F'])];
        yield 'ArityWrong' => [implode("\n", ['EXTENDS Integers', 'F(x) == x', 'A == F(1, 2)'])];
        yield 'AssumeDup' => [implode("\n", ['EXTENDS Integers', 'ASSUME A == TRUE', 'A == 1'])];
        yield 'BoundConst' => [implode("\n", ['EXTENDS Integers', 'CONSTANT K', 'A == \\E K \\in {1} : K = 1'])];
        yield 'BoundDepends' => [implode("\n", ['EXTENDS Integers', 'A == \\E x \\in {1}, y \\in {x} : x = y'])];
        yield 'BoundNested' => [implode("\n", ['EXTENDS Integers', 'A == \\E x \\in {1} : \\E x \\in {2} : x = 1'])];
        yield 'BoundOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == \\E K \\in {1} : K = 1'])];
        yield 'BoundParam' => [implode("\n", ['EXTENDS Integers', 'A(x) == \\E x \\in {1} : x = 1'])];
        yield 'BoundStdOp' => [implode("\n", ['EXTENDS Sequences', 'A == \\E Len \\in {1} : TRUE'])];
        yield 'BoundTuple' => [implode("\n", ['EXTENDS Integers', 'A == \\E <<x, x>> \\in {<<1, 2>>} : x = 1'])];
        yield 'BoundTwice' => [implode("\n", ['EXTENDS Integers', 'A == \\E x, x \\in {1} : x = 1'])];
        yield 'BoundTwice2' => [implode("\n", ['EXTENDS Integers', 'A == \\E x \\in {1}, x \\in {2} : x = 1'])];
        yield 'BoundVarV' => [implode("\n", ['EXTENDS Integers', 'VARIABLE K', 'A == \\E K \\in {1} : K = 1'])];
        yield 'ChooseOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == CHOOSE K \\in {1} : TRUE'])];
        yield 'DupOp' => [implode("\n", ['EXTENDS Integers', 'A == 1', 'A == 2'])];
        yield 'DupOpSame' => [implode("\n", ['EXTENDS Integers', 'A == 1', 'A == 1'])];
        yield 'DupVar' => [implode("\n", ['EXTENDS Integers', 'VARIABLE x', 'x == 1'])];
        yield 'EEVar' => [implode("\n", ['EXTENDS Integers', 'VARIABLE x', 'A == \\EE x : x = 1'])];
        yield 'FunCtorOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == [K \\in {1} |-> K]'])];
        yield 'FunDefBoundOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'f[K \\in {1}] == K'])];
        yield 'InfixDup' => [implode("\n", ['EXTENDS Integers', 'a + b == 1'])];
        yield 'InfixUnknown' => [implode("\n", ['EXTENDS Integers', 'c == 1 ++ 2'])];
        yield 'LambdaOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'G(P(_)) == P(1)', 'A == G(LAMBDA K : K)'])];
        yield 'LetBefore' => [implode("\n", ['EXTENDS Integers', 'A == LET B == C C == 1 IN B'])];
        yield 'LetNested' => [implode("\n", ['EXTENDS Integers', 'A == LET K == 2 IN LET K == 3 IN K'])];
        yield 'LetOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == LET K == 2 IN K'])];
        yield 'LetParam' => [implode("\n", ['EXTENDS Integers', 'A(K) == LET K == 2 IN K'])];
        yield 'LetRec' => [implode("\n", ['EXTENDS Integers', 'A == LET H(n) == IF n = 0 THEN 0 ELSE H(n-1) IN H(2)'])];
        yield 'LetTwice' => [implode("\n", ['EXTENDS Integers', 'A == LET K == 2 K == 3 IN K'])];
        yield 'MinusNat' => [implode("\n", ['EXTENDS Naturals', 'A == -1'])];
        yield 'MulNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 * -3'])];
        yield 'NestedLater' => [implode("\n", ['EXTENDS Integers', '---- MODULE Inner3 ----', 'Z == K', '====', 'K == 1'])];
        yield 'NestedShadow' => [implode("\n", ['EXTENDS Integers', 'K == 1', '---- MODULE Inner2 ----', 'K == 2', '====', 'I == INSTANCE Inner2'])];
        yield 'ParamConst' => [implode("\n", ['EXTENDS Integers', 'CONSTANT K', 'F(K) == K'])];
        yield 'ParamOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'F(K) == K'])];
        yield 'ParamOpArity' => [implode("\n", ['EXTENDS Integers', 'F(G(_)) == G(1)', 'A == F(1)'])];
        yield 'ParamSelf' => [implode("\n", ['EXTENDS Integers', 'F(F) == F'])];
        yield 'ParamTwice' => [implode("\n", ['EXTENDS Integers', 'F(a, a) == a'])];
        yield 'PowNeg' => [implode("\n", ['EXTENDS Integers', 'c == 2 ^ -3'])];
        yield 'RecArity' => [implode("\n", ['EXTENDS Integers', 'RECURSIVE H(_)', 'H(n, k) == 1'])];
        yield 'RecNo' => [implode("\n", ['EXTENDS Integers', 'H(n) == IF n = 0 THEN 0 ELSE H(n-1)'])];
        yield 'RecNoDef' => [implode("\n", ['EXTENDS Integers', 'RECURSIVE H(_)', 'A == 1'])];
        yield 'RecNoDefUse' => [implode("\n", ['EXTENDS Integers', 'RECURSIVE H(_)', 'A == H(1)'])];
        yield 'RecTwice' => [implode("\n", ['EXTENDS Integers', 'RECURSIVE H(_)', 'RECURSIVE H(_)', 'H(n) == 1'])];
        yield 'SetFilterOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == {K \\in {1} : TRUE}'])];
        yield 'SetMapOp' => [implode("\n", ['EXTENDS Integers', 'K == 1', 'A == {K : K \\in {1}}'])];
        yield 'ThmDup' => [implode("\n", ['EXTENDS Integers', 'THEOREM A == TRUE', 'A == 1'])];
        yield 'UnknownUse' => [implode("\n", ['EXTENDS Integers', 'A == B'])];
        yield 'UseBefore' => [implode("\n", ['EXTENDS Integers', 'A == B', 'B == 1'])];
        yield 'UsePlusNoExt' => ['A == 1 + 1'];
    }
}
