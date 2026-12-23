<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\TestCase;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;

final class ModelCheckerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures';

    /** @return array{CheckResult, string} */
    private static function check(string $source, ?string $config = null, ?bool $checkDeadlock = null): array
    {
        $directory = sys_get_temp_dir() . '/tla-php-check-' . bin2hex(random_bytes(4));
        mkdir($directory);
        preg_match('/MODULE\s+(\w+)/', $source, $match);
        $spec = "{$directory}/{$match[1]}.tla";
        file_put_contents($spec, $source);
        if ($config !== null) {
            file_put_contents("{$directory}/{$match[1]}.cfg", $config);
        }
        try {
            return self::checkFile($spec, null, $checkDeadlock);
        } finally {
            array_map('unlink', glob("{$directory}/*") ?: []);
            rmdir($directory);
        }
    }

    /** @return array{CheckResult, string} */
    private static function checkFile(string $spec, ?string $config = null, ?bool $checkDeadlock = null): array
    {
        $lines = [];
        $output = function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $result = (new ModelChecker(Model::load($spec, $config, $output), $output, $checkDeadlock))->run();
        return [$result, implode("\n", $lines)];
    }

    /** @param array{int, int, int, int} $expected exit code, generated, distinct, depth */
    private static function assertCounts(array $expected, CheckResult $result): void
    {
        self::assertSame($expected, [$result->exitCode, $result->generated, $result->distinct, $result->depth]);
    }

    public function testExploresTheCounterAsTlcDoes(): void
    {
        [$result, $output] = self::checkFile(self::FIXTURES . '/Counter.tla');
        self::assertCounts([0, 6, 5, 5], $result);
        self::assertStringContainsString('Model checking completed. No error has been found.', $output);
        self::assertStringContainsString('6 states generated, 5 distinct states found, 0 states left on queue.', $output);
    }

    public function testReportsAnInvariantViolationWithItsTrace(): void
    {
        [$result, $output] = self::checkFile(self::FIXTURES . '/check/DieHard.tla');
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString('Error: Invariant NotSolved is violated.', $output);
        self::assertStringContainsString('State 1: <Initial predicate>', $output);
        self::assertStringContainsString("State 7: <BigToSmall line", $output);
        self::assertStringContainsString('/\ big = 4', $output);
    }

    public function testFindsADeadlockUnlessTurnedOff(): void
    {
        [$result, $output] = self::checkFile(self::FIXTURES . '/check/Features.tla');
        self::assertSame(11, $result->exitCode);
        self::assertStringContainsString('Error: Deadlock reached.', $output);
        [$result] = self::checkFile(self::FIXTURES . '/check/Features.tla', null, false);
        // Instances, LET, ENABLED in an invariant, and an action property.
        self::assertCounts([0, 21, 12, 7], $result);
    }

    public function testStopsAtTheFirstViolationAmongMoreSuccessorsThanItCouldFind(): void
    {
        // The second action has 2^40 successors, more than can be made into actions or visited.
        [$result, $output] = self::check("---- MODULE Many ----\nEXTENDS Naturals\nVARIABLES x, y\nInit == x = 0 /\\ y = {}\n"
            . "Next == \\/ x' = 5 /\\ y' = y\n        \\/ \\E S \\in SUBSET (1..40) : x' = 1 /\\ y' = S\nInv == x # 5\n====\n", "INIT Init\nNEXT Next\nINVARIANT Inv\n");
        self::assertCounts([12, 2, 2, 2], $result);
        self::assertStringContainsString('Error: Invariant Inv is violated.', $output);
    }

    public function testPassesAnOperatorOnInARecursiveCall(): void
    {
        // As SANY does: except as the last parameter.
        $module = "---- MODULE Fold ----\nEXTENDS Naturals\nRECURSIVE Fold(_, _, _)\nFold(Op(_, _), v, S) == IF S = {} THEN v ELSE LET w == CHOOSE w \\in S : TRUE IN Fold(Op, Op(v, w), S \\ {w})\n"
            . "Add(a, b) == a + b\nVARIABLE x\nInit == x = Fold(Add, 0, {1, 2, 3})\nNext == UNCHANGED x\nInv == x = 6\n====\n";
        [$result] = self::check($module, "INIT Init\nNEXT Next\nINVARIANT Inv\n", false);
        self::assertCounts([0, 2, 1, 1], $result);
    }

    public function testReportsAnIncompleteSuccessorState(): void
    {
        [$result, $output] = self::checkFile(self::FIXTURES . '/check/Incomplete.tla');
        self::assertSame(75, $result->exitCode);
        self::assertStringContainsString('The following variable is not defined: y.', $output);
    }

    public function testChecksOnlyAssumptionsWithoutABehaviorSpec(): void
    {
        [$result] = self::checkFile(self::FIXTURES . '/check/Constant.tla');
        self::assertCounts([0, 0, 0, 0], $result);
    }

    public function testReportsAViolatedActionProperty(): void
    {
        [$result, $output] = self::check(<<<'TLA'
            ---- MODULE Down ----
            EXTENDS Naturals
            VARIABLE x
            Init == x = 3
            Next == x > 0 /\ x' = x - 1
            Grows == [][x' >= x]_x
            ====
            TLA, "INIT Init\nNEXT Next\nPROPERTY Grows\n");
        self::assertSame(13, $result->exitCode);
        self::assertStringContainsString('Error: Action property Grows is violated.', $output);
    }

    public function testFailsAnAssertion(): void
    {
        [$result, $output] = self::check(<<<'TLA'
            ---- MODULE Asserting ----
            EXTENDS Naturals, TLC
            VARIABLE x
            Init == x = 0
            Next == x' = x + 1 /\ Assert(x < 2, "too big")
            ====
            TLA, "INIT Init\nNEXT Next\n");
        self::assertSame(14, $result->exitCode);
        self::assertStringContainsString('"too big"', $output);
    }

    public function testConstraintsViewAndSymmetryReduceTheStates(): void
    {
        $spec = <<<'TLA'
            ---- MODULE Reduced ----
            EXTENDS Naturals, TLC
            CONSTANT P
            VARIABLES owner, n
            Init == owner \in P /\ n = 0
            Next == \E p \in P : owner' = p /\ n' = n + 1
            Small == n < 3
            OnlyN == n
            Symm == Permutations(P)
            ====
            TLA;
        $config = "CONSTANT P = {p1, p2, p3}\nINIT Init\nNEXT Next\nCONSTRAINT Small\n";
        [$plain] = self::check($spec, $config);
        // States outside the constraint are generated but not counted.
        self::assertCounts([0, 30, 9, 3], $plain);
        [$viewed] = self::check($spec, $config . "VIEW OnlyN\n");
        self::assertSame(3, $viewed->distinct);
        [$symmetric] = self::check($spec, $config . "SYMMETRY Symm\n");
        self::assertSame(3, $symmetric->distinct);
    }

    public function testEnumeratesSubsetsAndLazyUnions(): void
    {
        [$result] = self::check(<<<'TLA'
            ---- MODULE Sets ----
            EXTENDS Naturals
            VARIABLES s, f
            Init == s = {} /\ f \in UNION {[{1} -> 0..1]}
            Next == s' \subseteq {1, 2} /\ f' \in UNION {[{1} -> 0..1], [{2} -> 0..1]}
            TypeOK == f \in UNION {[{1} -> Nat] \cup [{2} -> Nat]}
            ====
            TLA, "INIT Init\nNEXT Next\nINVARIANT TypeOK\n");
        self::assertSame(0, $result->exitCode);
        self::assertSame(16, $result->distinct);
    }

    /** The counts are those of the same next-state relation written without definitions. */
    public function testFindsTheAssignedVariableThroughDefinitions(): void
    {
        [$result] = self::checkFile(self::FIXTURES . '/check/Assignments.tla');
        self::assertCounts([0, 103, 27, 8], $result);
    }

    public function testPrimesTheArgumentOfAnEvaluatedOperator(): void
    {
        [$result, $output] = self::check(<<<'TLA'
            ---- MODULE Primed ----
            EXTENDS Naturals
            VARIABLE x
            Init == x = 0
            Next == x' = (x + 1) % 3
            Grows(v) == v' > v
            Spec == Init /\ [][Next]_x
            AlwaysGrows == [][Grows(x)]_x
            ====
            TLA, "SPECIFICATION Spec\nPROPERTY AlwaysGrows");
        self::assertSame(13, $result->exitCode);
        self::assertStringContainsString('x = 2', $output);
    }

    /** The action chooses at random, and Limit is first evaluated while exploring, maybe in a worker. */
    public function testASeedRepeatsRandomChoicesWithAnyNumberOfWorkers(): void
    {
        $path = self::FIXTURES . '/check/Random.tla';
        $run = function (int $seed, int $workers) use ($path): string {
            $lines = [];
            $output = function (string $line) use (&$lines): void {
                $lines[] = $line;
            };
            $model = Model::load($path, null, $output);
            $model->evaluator->randomness = new Randomness($seed);
            $result = (new ModelChecker($model, $output, null, $workers))->run();
            self::assertSame(12, $result->exitCode);
            // Every state of the trace is found again.
            self::assertStringContainsString("State {$result->depth}: <", implode("\n", $lines));
            return (string) preg_replace('/Finished in .*/', '', implode("\n", $lines));
        };
        $outputs = [];
        foreach ([1, 2, 3, 4] as $seed) {
            $outputs[$seed] = $run($seed, 1);
            self::assertSame($outputs[$seed], $run($seed, 1));
            self::assertSame($outputs[$seed], $run($seed, 3));
        }
        self::assertGreaterThan(1, count(array_unique($outputs)));
    }

    public function testOverridesReachExtendedModulesAndScopedOverridesTheirModule(): void
    {
        $directory = sys_get_temp_dir() . '/tla-php-check-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents("{$directory}/Base.tla", <<<'TLA'
            ---- MODULE Base ----
            EXTENDS Naturals
            Limit == 100
            Small(n) == n \in Nat /\ n < Limit
            ====
            TLA);
        file_put_contents("{$directory}/Top.tla", <<<'TLA'
            ---- MODULE Top ----
            EXTENDS Base, Integers
            VARIABLE x
            MCNat == 0..5
            Init == x = 0
            Next == Small(x + 1) /\ x' = x + 1
            ====
            TLA);
        // Nat from Integers is Nat from Naturals: [Base] reaches it.
        file_put_contents("{$directory}/Top.cfg", "INIT Init\nNEXT Next\nCONSTANT Limit = 3\nCONSTANT Nat <- [Base] MCNat\n");
        try {
            [$result] = self::checkFile("{$directory}/Top.tla", null, false);
        } finally {
            array_map('unlink', glob("{$directory}/*") ?: []);
            rmdir($directory);
        }
        self::assertCounts([0, 3, 3, 3], $result);
    }

    /** @return list<string> */
    public static function parallelModes(): array
    {
        return [['inv'], ['assert'], ['incomplete'], ['prop'], ['deadlock'], ['constraint']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('parallelModes')]
    public function testWorkersGiveTheResultOfOne(string $mode): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('Workers need pcntl.');
        }
        $config = tempnam(sys_get_temp_dir(), 'tla-php-') . '.cfg';
        file_put_contents($config, "CONSTANT Mode = \"{$mode}\"\nINIT Init\nNEXT Next\nINVARIANT Inv\nPROPERTY Prop\nCONSTRAINT Constr\n"
            . ($mode === 'constraint' ? "CHECK_DEADLOCK FALSE\n" : ''));
        $outputs = [];
        try {
            foreach ([1, 3] as $workers) {
                $lines = [];
                $output = function (string $line) use (&$lines): void {
                    $lines[] = $line;
                };
                $model = Model::load(self::FIXTURES . '/check/Parallel.tla', $config, $output);
                $result = (new ModelChecker($model, $output, null, $workers))->run();
                $outputs[$workers] = [$result, implode("\n", array_filter($lines, fn (string $line) => !str_starts_with($line, 'Finished in')))];
            }
        } finally {
            unlink($config);
        }
        self::assertEquals($outputs[1][0], $outputs[3][0]);
        self::assertSame($outputs[1][1], $outputs[3][1]);
        self::assertSame($mode === 'constraint' ? 0 : ['inv' => 12, 'assert' => 14, 'incomplete' => 75, 'prop' => 13, 'deadlock' => 11][$mode], $outputs[3][0]->exitCode);
    }
}
