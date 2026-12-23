<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Eval;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaAssumptionError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\Parser;
use TlaPhp\Tests\Support\ChecksSpecifications;

/** The community modules, whose values were compared with TLC's for the original definitions. */
final class BundledModulesTest extends TestCase
{
    use ChecksSpecifications;

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function modules(): iterable
    {
        yield 'FiniteSetsExt' => ['Integers, FiniteSetsExt', [
            'FoldSet(LAMBDA x, y: <<x, y>>, <<>>, {1, 2, 3})' => '<<1, <<2, <<3, <<>>>>>>>>',
            'SumSet({1, 2, 3})' => '6',
            'MapThenSumSet(LAMBDA x: x * x, 1..4)' => '30',
            'kSubset(2, {"a", "b", "c"})' => '{{"a", "b"}, {"a", "c"}, {"b", "c"}}',
            'kSubset(3, {1})' => '{}',
            '<<Max({3, 1}), Min({3, -1})>>' => '<<3, -1>>',
            'Choices({{1, 2}, {3}})' => '{{1, 3}, {2, 3}}',
        ]];
        yield 'Functions' => ['Integers, Functions', [
            'Restrict([a |-> 1, b |-> 2], {"a"})' => '[a |-> 1]',
            'FoldFunction(LAMBDA x, y: <<x, y>>, 0, <<7, 8>>)' => '<<7, <<8, 0>>>>',
            'FoldFunctionOnSet(+, 0, <<7, 8, 9>>, {1, 3})' => '16',
            'Injection(1..2, {"a"})' => '{}',
        ]];
        yield 'SequencesExt' => ['Integers, SequencesExt', [
            'SetToSeq({"c", "a", "b"})' => '<<"a", "b", "c">>',
            'FoldLeft(LAMBDA x, y: <<x, y>>, 0, <<7, 8>>)' => '<<<<0, 7>>, 8>>',
            'FoldRight(LAMBDA x, y: <<x, y>>, <<7, 8>>, 0)' => '<<7, <<8, 0>>>>',
            'ReplaceAllSubSeqs(<<9, 9>>, <<1, 1>>, <<1, 1, 1>>)' => '<<9, 9, 1>>',
            'ReplaceAllSubSeqs(<<9>>, <<>>, <<1, 2>>)' => '<<9, 1, 9, 2>>',
            'Suffixes(<<1, 2>>)' => '{<<>>, <<2>>, <<1, 2>>}',
            'SetToSeqs({1, 2})' => '{<<1, 2>>, <<2, 1>>}',
        ]];
        yield 'Bitwise' => ['Integers, Bitwise', [
            '<<12 & 10, 12 | 10, 12 ^^ 10, shiftR(20, 2)>>' => '<<8, 14, 6, 5>>',
        ]];
        yield 'Graphs' => ['Integers, Graphs', [
            'SimplePath([node |-> 1..2, edge |-> {<<1, 2>>, <<2, 1>>}])' => '{<<1>>, <<2>>, <<1, 2>>, <<2, 1>>}',
            'AreConnectedIn(3, 1, [node |-> 1..3, edge |-> {<<1, 2>>, <<2, 3>>}])' => 'FALSE',
            'IsStronglyConnected([node |-> 1..3, edge |-> {<<1, 2>>, <<2, 3>>, <<3, 1>>}])' => 'TRUE',
        ]];
        yield 'UndirectedGraphs' => ['Integers, UndirectedGraphs', [
            'ConnectedComponents([node |-> 1..4, edge |-> {{1, 2}, {3, 2}}])' => '{{4}, {1, 2, 3}}',
        ]];
        yield 'Json' => ['Integers, Json', [
            'ToJson([a |-> <<1, TRUE>>, b |-> {"x"}])' => '"{\"a\":[1,true],\"b\":[\"x\"]}"',
        ]];
        yield 'Combinatorics' => ['Combinatorics', [
            '<<choose(5, 2), factorial[5]>>' => '<<10, 120>>',
        ]];
        yield 'SVG' => ['Integers, SVG', [
            'SVGElemToString(Text(1, 2, "a<b", <<>>))' => '"<text x=\"1\" y=\"2\">a&lt;b</text>"',
            'NodeOfRingNetwork(10, 10, 5, 0, 4)' => '[x |-> 15, y |-> 10]',
        ]];
        yield 'TLCExt' => ['Integers, TLCExt', [
            'AssertError("no such error", 1 + 1)' => 'TRUE',
            '<<TLCGetOrDefault(1, 5), TLCGetAndSet(1, +, 2, 7), TLCGet(1)>>' => '<<5, 7, 9>>',
        ]];
        yield 'VectorClocks' => ['Integers, VectorClocks', [
            'CausalOrder(<<<<1, 1>>, <<1, 0>>>>, LAMBDA e: e, LAMBDA e: 1, LAMBDA c: DOMAIN c)' => '<<<<1, 0>>, <<1, 1>>>>',
        ]];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('modules')]
    public function testEvaluatesTheCommunityModules(string $extends, array $expected): void
    {
        self::assertSame(array_values($expected), self::valuesOf(array_keys($expected), $extends));
    }

    public function testEveryBundledModuleParses(): void
    {
        $files = glob(__DIR__ . '/../../modules/*/*.tla') ?: [];
        self::assertGreaterThan(30, count($files));
        foreach ($files as $file) {
            self::assertSame(basename($file, '.tla'), Parser::parseModule((string) file_get_contents($file), $file)->name);
        }
    }

    public function testDoesNotRunPrograms(): void
    {
        $this->expectException(TlaUnsupportedError::class);
        $this->expectExceptionMessage('IOExec runs a program');
        self::valuesOf(['IOExec(<<"true">>)'], 'IOUtils');
    }

    public function testDrawsRandomSubsetsWithoutEnumeratingTheSet(): void
    {
        [$output] = self::valuesOf(['<<Cardinality(RandomSubset(3, [1..20 -> 1..9])), Cardinality(RandomSubset(10, 1..3))>>'], 'Integers, FiniteSets, Randomization');
        self::assertSame('<<3, 3>>', $output);
    }

    public function testReadsAndWritesFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tla');
        try {
            $values = self::valuesOf([
                "JsonSerialize(\"{$path}\", [a |-> <<1, 2>>]) /\\ JsonDeserialize(\"{$path}\").a = <<1, 2>>",
                "ndJsonSerialize(\"{$path}\", <<[n |-> 1], [n |-> 2]>>) /\\ ndJsonDeserialize(\"{$path}\")[2].n = 2",
            ], 'Integers, Sequences, Json');
        } finally {
            unlink($path);
        }
        self::assertSame(['TRUE', 'TRUE'], $values);
    }

    public function testNamesSubexpressions(): void
    {
        $definitions = <<<'TLA'
            A(p) == /\ p > 1
                    /\ \A x \in 1..3, y \in {4} : x + p > y
                    /\ LET q == p * 2 IN q + 1 = 7
            B == IF 1 = 2 THEN <<1, 2>> ELSE {x + 1 : x \in 1..2}
            C == \A i \in 1..2 : lab(i) :: i > 0
            THEOREM Th == 1 + 1 = 2
            TLA;
        self::assertSame(
            ['<<TRUE, 1..3, {4}, FALSE, 4, 4, TRUE>>', '<<FALSE, 1, 1..2, 6>>', '<<FALSE, TRUE, TRUE, 2>>'],
            self::valuesOf([
                '<<A(3)!1, A(3)!2!1, A(3)!2!2, A(1)!2!(2, 4), A(3)!2!(1, 4)!1, A(3)!2!(1, 4)!>>, A(3)!3!1>>',
                '<<B!1, B!2!1, B!3!1, B!3!(5)>>',
                '<<C!lab(0), C!(3), Th!:, Th!1>>',
            ], 'Integers', $definitions),
        );
    }

    public function testExplainsASubexpressionThatDoesNotExist(): void
    {
        $this->expectException(TlaAssumptionError::class);
        $this->expectExceptionMessage('`A!3` names nothing: there is no `!3` in an expression of kind binary');
        self::valuesOf(['A!3'], 'Integers', 'A == 1 + 2');
    }

    public function testInstancesTakeTheirParametersImplicitly(): void
    {
        [, $output] = self::check(<<<'TLA'
            ---- MODULE Outer ----
            EXTENDS Integers, TLC
            I(S) == INSTANCE Inner
            T == <<\A S \in {1, 2} : I(S)!Positive, \A S \in {0, 1} : I(S)!Positive>>
            ASSUME PrintT(T)
            ====
            TLA, modules: ['Inner' => "---- MODULE Inner ----\nEXTENDS Integers\nCONSTANT S\nPositive == S > 0\n===="]);
        self::assertStringContainsString('<<TRUE, FALSE>>', $output);
    }

    public function testNestedModulesAndLocalDefinitions(): void
    {
        [$result, $output] = self::check(<<<'TLA'
            ---- MODULE Outer ----
            EXTENDS Integers, TLC, Other
            Base == 10
            ---- MODULE Inner ----
            CONSTANT N
            Sum == N + Base
            ====
            I == INSTANCE Inner WITH N <- 5
            Hidden == "mine"
            ASSUME PrintT(<<I!Sum, Visible, Hidden>>)
            ====
            TLA, modules: ['Other' => "---- MODULE Other ----\nLOCAL Hidden == \"theirs\"\nVisible == Hidden\n===="]);
        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('<<15, "theirs", "mine">>', $output);
    }
}
