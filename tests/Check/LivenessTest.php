<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Parser;

final class LivenessTest extends TestCase
{
    /** @return array{int, string} exit code and output */
    private static function check(string $source, string $config, int $workers = 1): array
    {
        $lines = [];
        $output = function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $model = new Model(Parser::parseModule($source), ConfigParser::parse($config), [], $output);
        $result = (new ModelChecker($model, $output, false, $workers))->run();
        return [$result->exitCode, implode("\n", $lines)];
    }

    /** Two workers and one lock: `pc` goes idle, waiting, critical, idle. */
    private const string LOCK = <<<'TLA'
        ---- MODULE Lock ----
        EXTENDS Naturals
        VARIABLES pc, lock
        vars == <<pc, lock>>
        P == {1, 2}
        Init == pc = [p \in P |-> "idle"] /\ lock = 0
        Try(p) == pc[p] = "idle" /\ pc' = [pc EXCEPT ![p] = "waiting"] /\ UNCHANGED lock
        Enter(p) == pc[p] = "waiting" /\ lock = 0 /\ pc' = [pc EXCEPT ![p] = "critical"] /\ lock' = p
        Leave(p) == pc[p] = "critical" /\ pc' = [pc EXCEPT ![p] = "idle"] /\ lock' = 0
        Next == \E p \in P : Try(p) \/ Enter(p) \/ Leave(p)
        Unfair == Init /\ [][Next]_vars
        Weak == Unfair /\ \A p \in P : WF_vars(Enter(p)) /\ WF_vars(Leave(p))
        Strong == Unfair /\ \A p \in P : SF_vars(Enter(p)) /\ WF_vars(Leave(p))
        Served(p) == pc[p] = "waiting" ~> pc[p] = "critical"
        AllServed == \A p \in P : Served(p)
        SomeServed == (\E p \in P : pc[p] = "waiting") ~> (\E p \in P : pc[p] = "critical")
        Freed == []<>(lock = 0)
        Refines == Weak
        LetForm == LET crit(p) == pc[p] = "critical" IN \A p \in P : [](crit(p) => <>~crit(p))
        ActionInside == <>(pc[1] = "critical" /\ <><<Leave(1)>>_vars)
        ====
        TLA;

    /** @return iterable<string, array{string, string, bool}> */
    public static function lockProperties(): iterable
    {
        yield 'nothing forces a step' => ['Unfair', 'AllServed', false];
        yield 'weak fairness lets one starve' => ['Weak', 'AllServed', false];
        yield 'strong fairness serves all' => ['Strong', 'AllServed', true];
        yield 'weak fairness serves someone' => ['Weak', 'SomeServed', true];
        yield 'infinitely often' => ['Weak', 'Freed', true];
        yield 'infinitely often, unfair' => ['Unfair', 'Freed', false];
        yield 'fairness as a property, implied' => ['Strong', 'Refines', true];
        yield 'fairness as a property, not implied' => ['Unfair', 'Refines', false];
        yield 'a formula inside LET' => ['Weak', 'LetForm', true];
    }

    #[DataProvider('lockProperties')]
    public function testChecksTemporalPropertiesUnderFairness(string $specification, string $property, bool $holds): void
    {
        [$exitCode, $output] = self::check(self::LOCK, "SPECIFICATION {$specification}\nPROPERTY {$property}");
        self::assertSame($holds ? 0 : 13, $exitCode, $output);
        self::assertSame(!$holds, str_contains($output, "Error: Temporal property {$property} was violated."));
        // The graph and the values of the predicates come from the workers.
        if (function_exists('pcntl_fork')) {
            $strip = fn (string $text) => preg_replace('/Finished in .*/', '', $text);
            self::assertSame($strip($output), $strip(self::check(self::LOCK, "SPECIFICATION {$specification}\nPROPERTY {$property}", 2)[1]));
        }
    }

    public function testShowsWhereABehaviorStopsOrGoesBack(): void
    {
        [, $output] = self::check(self::LOCK, "SPECIFICATION Unfair\nPROPERTY AllServed");
        self::assertStringContainsString("State 2: <Try(1) line 7, col 11 of module <input>>\n/\\ pc = <<\"waiting\", \"idle\">>\n/\\ lock = 0\n\nState 3: Stuttering", $output);
        [, $output] = self::check(self::LOCK, "SPECIFICATION Weak\nPROPERTY AllServed");
        self::assertMatchesRegularExpression('/^Back to state \d: <Leave\(\d\) line/m', $output);
    }

    /** The code and the behavior of TLC 1.8.0 on this model. */
    public function testShowsOnlyThePrefixThatViolatesASafetyProperty(): void
    {
        $source = str_replace('====', "Quiet == [][](lock = 0)\n====", self::LOCK);
        [$exitCode, $output] = self::check($source, "SPECIFICATION Unfair\nPROPERTY Quiet");
        self::assertSame(12, $exitCode, $output);
        self::assertStringContainsString('State 3: <Enter(1)', $output);
        self::assertStringNotContainsString('State 4', $output);
        // TLC looks for a whole behavior when there is fairness.
        [$exitCode, $output] = self::check($source, "SPECIFICATION Weak\nPROPERTY Quiet");
        self::assertSame(13, $exitCode, $output);
    }

    /** @return iterable<string, array{string, string, int}> the codes of TLC 1.8.0 */
    public static function failures(): iterable
    {
        yield 'an invariant on an initial state' => ['0', 'INVARIANT Index', 75];
        yield 'an invariant later' => ['1', 'INVARIANT Index', 76];
        yield 'an invariant that is not a boolean' => ['1', 'INVARIANT Number', 76];
        yield 'an action property' => ['1', 'PROPERTY Action', 75];
    }

    #[DataProvider('failures')]
    public function testExitsAsTlcWhenSomethingCannotBeEvaluated(string $first, string $check, int $expected): void
    {
        $source = "---- MODULE Codes ----\nEXTENDS Naturals, Sequences\nVARIABLE s\nPair == <<1, 2>>\nSpec == s = {$first} /\\ [][s < 4 /\\ s' = s + 1]_s\n"
            . "Index == Pair[s] > 0\nNumber == IF s < 3 THEN TRUE ELSE 5\nAction == [][Pair[s'] > 0]_s\n====";
        [$exitCode, $output] = self::check($source, "SPECIFICATION Spec\n{$check}\nCHECK_DEADLOCK FALSE");
        self::assertSame($expected, $exitCode, $output);
    }

    public function testRefusesActionsOutsideTheFormsTlcChecks(): void
    {
        $this->expectException(TlaUnsupportedError::class);
        $this->expectExceptionMessage('Temporal formulas containing actions must be of forms <>[]A or []<>A.');
        self::check(self::LOCK, "SPECIFICATION Weak\nPROPERTY ActionInside");
    }

    /**
     * In the instance, `Take` changes `total` to any smaller number, whatever
     * the variables behind it: it is enabled until `total` is 0.
     */
    public function testReadsEnabledInTheVariablesOfTheInstance(): void
    {
        $directory = dirname(__DIR__) . '/fixtures/check/Instance';
        foreach (['Two' => 0, 'Stuck' => 13] as $config => $exitCode) {
            $lines = [];
            $output = function (string $line) use (&$lines): void {
                $lines[] = $line;
            };
            $model = Model::load("{$directory}/Two.tla", "{$directory}/{$config}.cfg", $output);
            $result = (new ModelChecker($model, $output))->run();
            self::assertSame($exitCode, $result->exitCode, implode("\n", $lines));
        }
    }

    // Random graphs and formulas, against a direct reading of the semantics

    private const int SIZE = 4;
    /** Lengths of the paths and cycles the direct reading tries. */
    private const int LONGEST_PATH = 4;
    private const int LONGEST_CYCLE = 5;

    /**
     * A counterexample must satisfy the specification and violate the property,
     * and when there is none, no short path and cycle may be one.
     */
    public function testAgreesWithTheSemanticsOnRandomGraphs(): void
    {
        mt_srand(20261221);
        $verdicts = [0, 0];
        for ($case = 0; $case < 150; $case++) {
            $pairs = [];
            for ($i = 0; $i < self::SIZE ** 2; $i++) {
                $pairs[] = [intdiv($i, self::SIZE), $i % self::SIZE];
            }
            $steps = array_filter($pairs, fn (array $pair) => $pair[0] !== $pair[1]);
            $some = fn (array $all, int $percent) => array_values(array_filter($all, fn () => mt_rand(1, 100) <= $percent));
            $model = [
                'A' => $some($steps, 25), 'B' => $some($steps, 25),
                'P' => $some(range(0, self::SIZE - 1), 50), 'Q' => $some(range(0, self::SIZE - 1), 40),
            ];
            $initial = $some(range(0, self::SIZE - 1), 35) ?: [0];
            $fairness = [['WF', 'A'], ['SF', 'A'], ['WF', 'B'], ['SF', 'B']];
            $fairness = $some($fairness, 25);
            $property = self::randomFormula(mt_rand(1, 3));
            if (mt_rand(1, 4) === 1) {
                $property = [['/\\', '\\/', '=>'][mt_rand(0, 2)], [['WF', 'SF'][mt_rand(0, 1)], 'A'], $property];
            }

            $action = fn (array $pairs) => $pairs === [] ? 'FALSE' : implode(' \\/ ', array_map(fn (array $pair) => "(s = {$pair[0]} /\\ s' = {$pair[1]})", $pairs));
            $set = fn (array $states) => '{' . implode(', ', $states) . '}';
            $source = "---- MODULE Graph ----\nEXTENDS Naturals\nVARIABLE s\nA == {$action($model['A'])}\nB == {$action($model['B'])}\n"
                . "P == s \\in {$set($model['P'])}\nQ == s \\in {$set($model['Q'])}\n"
                . "Spec == s \\in {$set($initial)} /\\ [][A \\/ B]_s" . implode('', array_map(fn (array $fair) => ' /\\ ' . self::format($fair), $fairness))
                . "\nProp == " . self::format($property) . "\n====";
            [$exitCode, $output] = self::check($source, "SPECIFICATION Spec\nPROPERTY Prop");
            $verdicts[$exitCode === 0 ? 0 : 1]++;

            $isCounterexample = function (array $states, int $loop) use ($model, $fairness, $property): bool {
                foreach ($fairness as $fair) {
                    if (!self::evaluate($fair, $states, $loop, $model)[0]) {
                        return false;
                    }
                }
                return !self::evaluate($property, $states, $loop, $model)[0];
            };
            if ($exitCode === 13 && str_contains($output, 'counter-example')) {
                preg_match_all('/^s = (\d)/m', $output, $match);
                $states = array_map(intval(...), $match[1]);
                $loop = preg_match('/^Back to state (\d+)/m', $output, $back) === 1 ? (int) $back[1] - 1 : count($states) - 1;
                self::assertContains($states[0], $initial);
                foreach ($states as $index => $state) {
                    $next = $states[$index + 1] ?? $states[$loop];
                    self::assertTrue($state === $next || in_array([$state, $next], [...$model['A'], ...$model['B']], true), $source);
                }
                self::assertTrue($isCounterexample($states, $loop), "{$source}\n{$output}");
            } elseif ($exitCode === 0) {
                self::assertNull(self::findCounterexample($initial, [...$model['A'], ...$model['B']], $isCounterexample), $source);
            }
        }
        self::assertGreaterThan(30, min($verdicts));
    }

    /** @return list<mixed> an operator and its operands */
    private static function randomFormula(int $depth): array
    {
        if ($depth === 0 || mt_rand(1, 4) === 1) {
            return ['state', ['P', 'Q'][mt_rand(0, 1)]];
        }
        $operator = ['~', '[]', '<>', '[]', '<>', '/\\', '\\/', '=>', '~>'][mt_rand(0, 8)];
        return in_array($operator, ['~', '[]', '<>'], true)
            ? [$operator, self::randomFormula($depth - 1)]
            : [$operator, self::randomFormula($depth - 1), self::randomFormula($depth - 1)];
    }

    /** @param list<mixed> $formula */
    private static function format(array $formula): string
    {
        return match (true) {
            $formula[0] === 'state' => $formula[1],
            $formula[0] === 'WF', $formula[0] === 'SF' => "{$formula[0]}_s({$formula[1]})",
            count($formula) === 2 => "({$formula[0]}" . self::format($formula[1]) . ')',
            default => '(' . self::format($formula[1]) . " {$formula[0]} " . self::format($formula[2]) . ')',
        };
    }

    /**
     * The value of a formula at each position of the behavior that goes through
     * the states and then from the last back to position `$loop`, forever.
     *
     * @param list<mixed> $formula
     * @param list<int> $states
     * @param array<string, list<mixed>> $model
     * @return list<bool>
     */
    private static function evaluate(array $formula, array $states, int $loop, array $model): array
    {
        $positions = array_keys($states);
        if ($formula[0] === 'state') {
            return array_map(fn (int $state) => in_array($state, $model[$formula[1]], true), $states);
        }
        if ($formula[0] === 'WF' || $formula[0] === 'SF') {
            $taken = false;
            $enabled = [];
            foreach (array_slice($positions, $loop) as $position) {
                $enabled[] = in_array($states[$position], array_column($model[$formula[1]], 0), true);
                $taken = $taken || in_array([$states[$position], $states[$position + 1] ?? $states[$loop]], $model[$formula[1]], true);
            }
            $holds = $taken || !in_array($formula[0] === 'WF' ? false : true, $enabled, true) === ($formula[0] === 'SF');
            return array_fill(0, count($states), $holds);
        }
        if ($formula[0] === '~>') {
            return self::evaluate(['[]', ['=>', $formula[1], ['<>', $formula[2]]]], $states, $loop, $model);
        }
        $left = self::evaluate($formula[1], $states, $loop, $model);
        $right = isset($formula[2]) ? self::evaluate($formula[2], $states, $loop, $model) : [];
        return array_map(fn (int $position) => match ($formula[0]) {
            '~' => !$left[$position],
            '[]' => !in_array(false, array_slice($left, min($position, $loop)), true),
            '<>' => in_array(true, array_slice($left, min($position, $loop)), true),
            '/\\' => $left[$position] && $right[$position],
            '\\/' => $left[$position] || $right[$position],
            '=>' => !$left[$position] || $right[$position],
        }, $positions);
    }

    /**
     * @param list<int> $initial
     * @param list<array{int, int}> $steps
     * @param \Closure(list<int>, int): bool $isCounterexample
     * @return list<int>|null
     */
    private static function findCounterexample(array $initial, array $steps, \Closure $isCounterexample): ?array
    {
        $next = [];
        for ($state = 0; $state < self::SIZE; $state++) {
            $next[$state] = [$state];
        }
        foreach ($steps as [$from, $to]) {
            if (!in_array($to, $next[$from], true)) {
                $next[$from][] = $to;
            }
        }
        $paths = array_map(fn (int $state) => [$state], $initial);
        while ($paths !== []) {
            $path = array_pop($paths);
            foreach (array_keys($path) as $loop) {
                if ($loop < self::LONGEST_PATH && count($path) - $loop <= self::LONGEST_CYCLE
                    && in_array($path[$loop], $next[$path[count($path) - 1]], true) && $isCounterexample($path, $loop)) {
                    return $path;
                }
            }
            if (count($path) < self::LONGEST_CYCLE + 1) {
                foreach ($next[$path[count($path) - 1]] as $state) {
                    $paths[] = [...$path, $state];
                }
            }
        }
        return null;
    }
}
