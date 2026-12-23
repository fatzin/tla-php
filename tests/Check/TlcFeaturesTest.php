<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Check\Simulation;
use TlaPhp\Tests\Support\ChecksSpecifications;

/** ALIAS, POSTCONDITION, simulation, TLCGet and the rest, as TLC 1.8.0 was seen to treat them. */
final class TlcFeaturesTest extends TestCase
{
    use ChecksSpecifications;

    private const COUNTER = <<<'TLA'
        ---- MODULE Counter ----
        EXTENDS Integers, TLC, TLCExt, Sequences
        VARIABLES x, y
        Init == x = 0 /\ y = 0
        Inc == x' = x + 1 /\ y' = y
        Dec == x > 5 /\ x' = 0 /\ y' = 1 - y
        Next == Inc \/ Dec
        Spec == Init /\ [][Next]_<<x, y>>
        Small == x < 3
        Bound == x < 7
        Alias == [twice |-> x * 2, after |-> x', level |-> TLCGet("level"), action |-> TLCGet("action").name]
        Tuple == <<x, y>>
        Broken == [twice |-> x + "a"]
        Summary == PrintT(<<TLCGet("distinct"), TLCGet("level"), TLCGet("stats").generated>>)
        Three == TLCGet("distinct") = 3
        Wrong == 1 + "a"
        Graph == PrintT(Len(ToTrace(CounterExample))) /\ PrintT(CounterExample.state)
        Live == <>(x = 9)
        Stop == TLCSet("exit", TLCGet("distinct") >= 3)
        ====
        TLA;

    public function testAliasTakesThePlaceOfTheVariables(): void
    {
        [$result, $output] = self::check(self::COUNTER, "INIT Init NEXT Next INVARIANT Small ALIAS Alias POSTCONDITION Summary");
        self::assertCounts([12, 4, 4, 4], $result);
        self::assertStringContainsString("State 2: <Inc line 5, col 8 of module Counter>\n/\\ twice = 2\n/\\ after = 2\n/\\ level = 2\n/\\ action = \"Inc\"\n", $output);
        self::assertStringContainsString("/\\ twice = 6\n/\\ after = 3\n/\\ level = 4\n", $output);
        self::assertStringContainsString('<<4, 0, 4>>', $output);
    }

    /** TLC 1.8.0: `Error: Invariant Small is violated by the initial state:` and then only what ALIAS has. */
    public function testAliasIsUsedForAnInitialState(): void
    {
        [$result, $output] = self::check("---- MODULE First ----\nEXTENDS Integers\nVARIABLES x, y\nInit == x = 0 /\\ y = 5\nNext == UNCHANGED <<x, y>>\nSmall == x < 0\nAlias == [only |-> x + 1]\n====", 'INIT Init NEXT Next INVARIANT Small ALIAS Alias');
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString("Invariant Small is violated by the initial state:\nonly = 1\n", $output);
        self::assertStringNotContainsString('y = 5', $output);
    }

    public function testAliasThatIsNoRecordOrFailsKeepsTheVariables(): void
    {
        [, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Small ALIAS Tuple');
        self::assertStringContainsString("/\\ x = 3\n/\\ y = 0\n", $output);
        [, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Small ALIAS Broken');
        self::assertStringContainsString("/\\ x = 3\n/\\ y = 0\n/\\ _ALIASEvalError = \"", $output);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function postconditions(): iterable
    {
        yield 'true' => ['Summary', 0, '<<14, 0, 17>>'];
        yield 'false' => ['Three', 10, 'Error: Postcondition Three at'];
        yield 'error' => ['Wrong', 10, 'Error: Evaluating postcondition Wrong failed.'];
        yield 'variable' => ['Small', 10, 'Error: Evaluating postcondition Small failed.'];
        yield 'no counterexample' => ['Graph', 0, "0\n{}"];
    }

    #[DataProvider('postconditions')]
    public function testPostcondition(string $name, int $exitCode, string $expected): void
    {
        [$result, $output] = self::check(self::COUNTER, "INIT Init NEXT Next CONSTRAINT Bound POSTCONDITION {$name}");
        self::assertCounts([$exitCode, 17, 14, 14], $result);
        self::assertStringContainsString($expected, $output);
    }

    public function testAnErrorKeepsItsExitCodeWhenThePostconditionFailsToo(): void
    {
        [$result, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Small POSTCONDITION Three');
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString('Error: Postcondition Three', $output);
    }

    public function testCounterExampleIsTheReportedTrace(): void
    {
        [, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Small POSTCONDITION Graph');
        self::assertStringContainsString("4\n{<<1, [x |-> 0, y |-> 0]>>, <<2, [x |-> 1, y |-> 0]>>,", $output);
    }

    public function testStopsWhenTheSpecificationAsksTo(): void
    {
        [$result] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Stop');
        self::assertSame(0, $result->exitCode);
        self::assertLessThan(6, $result->distinct);
    }

    public function testSimulatesBehaviors(): void
    {
        [$result, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next', new Simulation(3, 5));
        self::assertSame([0, 16], [$result->exitCode, $result->generated]);
        self::assertStringContainsString('16 states generated in 3 behaviors of at most 6 states.', $output);
        [$result, $output] = self::check(self::COUNTER, 'INIT Init NEXT Next INVARIANT Small ALIAS Alias', new Simulation(3, 5));
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString("State 4: <Inc line 5, col 8 of module Counter>\n/\\ twice = 6\n", $output);
    }

    public function testSimulationRepeatsWithTheSameSeed(): void
    {
        $spec = <<<'TLA'
            ---- MODULE Walk ----
            EXTENDS Integers, TLC
            VARIABLE x
            Init == x \in 1..100
            Next == \/ \E d \in 1..5 : x' = x + d
                    \/ x' = x - 1
            Show == PrintT(x)
            ====
            TLA;
        $run = static fn (int $seed) => self::check($spec, 'INIT Init NEXT Next CONSTRAINT Show', new Simulation(4, 6, isGenerate: true), seed: $seed)[1];
        $strip = static fn (string $output) => preg_replace('/^Finished in.*/m', '', $output);
        self::assertSame($strip($run(7)), $strip($run(7)));
        self::assertNotSame($strip($run(7)), $strip($run(8)));
    }

    public function testSimulationChecksDeadlockAndLiveness(): void
    {
        [$result] = self::check(self::COUNTER, 'INIT Init NEXT Next CONSTRAINT Small', new Simulation(2, 9));
        self::assertSame(11, $result->exitCode);
        [$result, $output] = self::check(self::COUNTER, 'SPECIFICATION Spec PROPERTY Live', new Simulation(2, 5));
        self::assertSame(13, $result->exitCode);
        self::assertStringContainsString('Error: Temporal property Live was violated.', $output);
    }

    public function testLevelIsThatOfTheStateAFormulaIsAbout(): void
    {
        [, $output] = self::check(<<<'TLA'
            ---- MODULE Level ----
            EXTENDS Integers, TLC
            VARIABLE x
            L == TLCGet("level")
            Init == x = 0 /\ PrintT(<<"init", L>>)
            Next == x < 1 /\ x' = x + 1 /\ PrintT(<<"next", L, L'>>)
            Con == PrintT(<<"constraint", L>>)
            Act == PrintT(<<"action", L, L'>>)
            Inv == PrintT(<<"invariant", L>>)
            Prop == [][PrintT(<<"property", L, L'>>)]_x
            Spec == Init /\ [][Next]_x
            ====
            TLA, 'SPECIFICATION Spec CONSTRAINT Con ACTION_CONSTRAINT Act INVARIANT Inv PROPERTY Prop CHECK_DEADLOCK FALSE');
        preg_match_all('/^<<.*>>$/m', $output, $printed);
        self::assertSame([
            '<<"init", 0>>', '<<"constraint", 1>>', '<<"invariant", 1>>',
            '<<"next", 1, 2>>', '<<"constraint", 2>>', '<<"action", 1, 2>>', '<<"invariant", 2>>', '<<"property", 1, 2>>',
        ], $printed[0]);
    }

    public function testComposesActions(): void
    {
        $spec = <<<'TLA'
            ---- MODULE Compose ----
            EXTENDS Integers
            VARIABLES x, y
            Init == x = 0 /\ y = 0
            A == \/ x' = x + 1 /\ y' = y
                 \/ x' = x + 1 /\ y' = y
            B == \E i \in 1..3 : y' = 1 /\ x' = x
            Once == x < 3 /\ (A \cdot B)
            Twice == x < 3 /\ ((A \/ (A \cdot B)) \cdot B)
            ====
            TLA;
        self::assertCounts([0, 25, 4, 4], self::check($spec, 'INIT Init NEXT Once CHECK_DEADLOCK FALSE')[0]);
        self::assertCounts([0, 97, 4, 4], self::check($spec, 'INIT Init NEXT Twice CHECK_DEADLOCK FALSE')[0]);
    }

    public function testSymmetryAlsoCombinesItsPermutations(): void
    {
        $spec = <<<'TLA'
            ---- MODULE Pairs ----
            EXTENDS Integers, TLC
            CONSTANTS a1, a2, a3, b1, b2
            VARIABLE s
            Init == s = {}
            Next == \E a \in {a1, a2, a3}, b \in {b1, b2} : <<a, b>> \notin s /\ s' = s \cup {<<a, b>>}
            Sym == Permutations({a1, a2, a3}) \cup Permutations({b1, b2})
            ====
            TLA;
        $constants = 'CONSTANTS a1 = a1 a2 = a2 a3 = a3 b1 = b1 b2 = b2';
        // The number of bipartite graphs on 3 + 2 nodes up to renaming.
        [$result] = self::check($spec, "INIT Init NEXT Next SYMMETRY Sym CHECK_DEADLOCK FALSE {$constants}");
        self::assertSame([0, 13], [$result->exitCode, $result->distinct]);
    }

    public function testUnchangedReachesThroughAnInstance(): void
    {
        [$result] = self::check(<<<'TLA'
            ---- MODULE Outer ----
            EXTENDS Integers
            VARIABLES x, y, s
            vars == <<x, y>>
            INSTANCE Stutter
            Init == x = 0 /\ y = 0 /\ s = 0
            Next == Wait \/ (s = 1 /\ x' = 1 /\ y' = 1 /\ s' = 0)
            ====
            TLA, 'INIT Init NEXT Next', modules: ['Stutter' => "---- MODULE Stutter ----\nVARIABLES s, vars\nWait == s = 0 /\\ s' = 1 /\\ UNCHANGED vars\n===="]);
        self::assertCounts([0, 5, 4, 4], $result);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function initialPredicates(): iterable
    {
        yield 'a choice before the last variable gives a state twice' => ['x \\in 1..3 /\\ (x < 3 \\/ x > 1) /\\ y = 0', 4, 3];
        yield 'a choice after it does not' => ['x \\in 1..3 /\\ y = 0 /\\ (x < 3 \\/ x > 1)', 3, 3];
        yield 'nor in a quantifier' => ['x \\in 1..3 /\\ y = 0 /\\ (\\A i \\in 1..2 : x < 3 \\/ x > i) /\\ (\\E i \\in 1..2 : x < 9)', 3, 3];
        yield 'no initial state' => ['x = 1 /\\ x = 2 /\\ y = 0', 0, 0];
    }

    #[DataProvider('initialPredicates')]
    public function testCountsInitialStatesAsTlcDoes(string $init, int $generated, int $distinct): void
    {
        [$result, $output] = self::check(<<<TLA
            ---- MODULE Start ----
            EXTENDS Integers
            VARIABLES x, y
            Init == {$init}
            Next == FALSE /\\ x' = x /\\ y' = y
            ====
            TLA, 'INIT Init NEXT Next CHECK_DEADLOCK FALSE');
        self::assertCounts([0, $generated, $distinct, $generated === 0 ? 0 : 1], $result);
        self::assertSame($generated === 0, str_contains($output, 'Warning: No state satisfies the initial predicate'));
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function nextStateActions(): iterable
    {
        yield 'a choice for each element' => ['\\A i \\in {1,2,3} : \\/ (x\' = i /\\ y\' = 0) \\/ (x\' \\in {1,2} /\\ y\' = i - i) \\/ (y\' = 0 /\\ x\' = 3 - i)', 13, 3];
        yield 'elements that rule each other out' => ['\\A i \\in {1,2} : \\E j \\in {1,2,3} : x\' = (i * j) % 2 /\\ y\' = 0', 2, 1];
        yield 'a quantifier in one of the elements' => ['\\A i \\in {1,2,3} : \\/ (i = 1 /\\ x\' \\in {1,2} /\\ y\' = 0) \\/ (i # 1 /\\ \\E j \\in {1,2,3} : x\' <= j)', 7, 3];
        yield 'a choice after the last variable' => ['x\' = 1 /\\ y\' = 0 /\\ (TRUE \\/ 1 = 1)', 3, 2];
        yield 'a quantifier after the last variable' => [<<<'TLA'
                    /\ x' = 1 
                    /\ y' = 0
                    /\ \E j \in 1..3 : j > x' - 5
                    TLA, 3, 2];
        yield 'definitions and [A]_v' => [<<<'TLA'
                    /\ x' = 1 
                    /\ (y' = 0 \/ y' \in {0,1})
                    /\ (T \/ T)
                    /\ [T \/ T]_x
                    TLA, 10, 3];
        yield 'a variable left for later' => [<<<'TLA'
                    /\ \A k \in {1,2} : (x' = 1 \/ x' \in {1,2}) 
                    /\ y' = 0
                    TLA, 16, 3];
        yield 'choices of two variables' => ['/\\ \\A k \\in {1,2,3} : (x\' = 1 \\/ x\' \\in {1,2}) /\\ (y\' = 0 \\/ y\' = k - 1 \\/ y\' = 0)', 28, 3];
        yield 'a choice in a branch' => [<<<'TLA'
                    /\ x' = 1 
                    /\ y' = 0
                    /\ IF x = 0 THEN (T \/ T) ELSE (T \/ T \/ T)
                    TLA, 3, 2];
    }

    /** The numbers are those of TLC 1.8.0. */
    #[DataProvider('nextStateActions')]
    public function testCountsNextStatesAsTlcDoes(string $next, int $generated, int $distinct): void
    {
        $next = str_replace("\n", "\n        ", $next);
        [$result] = self::check(<<<TLA
            ---- MODULE Step ----
            EXTENDS Integers
            VARIABLES x, y
            Init == x = 0 /\\ y = 0
            T == x' > 0 \\/ y' = 0
            Next == {$next}
            ====
            TLA, 'INIT Init NEXT Next CHECK_DEADLOCK FALSE');
        self::assertSame([$generated, $distinct], [$result->generated, $result->distinct]);
    }

    /** @return iterable<string, array{string, string, bool}> what TLC 1.8.0 makes of each */
    public static function exceptIndices(): iterable
    {
        yield 'a string among integers' => ['[i \\in {0, 1} |-> 5]', '["bug"]', false];
        yield 'an integer among strings' => ['[i \\in {"a", "b"} |-> 5]', '[7]', false];
        yield 'a string in a tuple' => ['<<5, 6>>', '["bug"]', false];
        yield 'a model value in a tuple' => ['<<5, 6>>', '[m1]', false];
        yield 'an integer in a record' => ['[a |-> 5, b |-> 6]', '[1]', false];
        yield 'a set among tuples' => ['[i \\in {<<1, 2>>} |-> 5]', '[{1}]', false];
        yield 'a missing integer' => ['[i \\in {0, 1} |-> 5]', '[7]', true];
        yield 'a missing field' => ['[a |-> 5, b |-> 6]', '.c', true];
        yield 'a model value among integers' => ['[i \\in {0, 1} |-> 5]', '[m1]', true];
        yield 'another model value' => ['[i \\in {m2} |-> 5]', '[m1]', true];
    }

    #[DataProvider('exceptIndices')]
    public function testReportsAnExceptThatChangesNothing(string $function, string $index, bool $isAllowed): void
    {
        [$result, $output] = self::check(<<<TLA
            ---- MODULE Change ----
            EXTENDS Integers
            CONSTANTS m1, m2
            VARIABLE x
            Init == x = {$function}
            Next == x' = [x EXCEPT !{$index} = 1]
            ====
            TLA, 'INIT Init NEXT Next CONSTANTS m1 = m1 m2 = m2');
        self::assertSame($isAllowed ? 0 : 75, $result->exitCode);
        self::assertSame($isAllowed ? 1 : 0, substr_count($output, 'this EXCEPT changes nothing'));
    }

    /** As in TLC, an error in a temporal property does not hide what is found in the same state. */
    #[DataProvider('statesWithAPropertyThatFails')]
    public function testReportsTheStateBeforeAnErrorInAProperty(string $next, string $config, int $exitCode): void
    {
        [$result] = self::check(<<<TLA
            ---- MODULE Hidden ----
            EXTENDS Integers
            VARIABLE x
            Init == x = 0
            Next == {$next}
            Low == x < 2
            Live == []<>(<<1, 2>>[x] = 3)
            ====
            TLA, "INIT Init NEXT Next PROPERTY Live {$config}");
        self::assertSame($exitCode, $result->exitCode);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function statesWithAPropertyThatFails(): iterable
    {
        yield 'a deadlock' => ['x = 1 /\\ x\' = 1', '', 11];
        yield 'an invariant of the next state' => ['x\' = 5', 'INVARIANT Low', 12];
        yield 'nothing else' => ['x\' = x', 'INVARIANT Low', 75];
    }
}
