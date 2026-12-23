<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\Simulation;
use TlaPhp\Check\StateDump;
use TlaPhp\Error\TlaAssumptionError;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Tests\Support\ChecksSpecifications;
use TlaPhp\Value\SetValue;

/** The options of `tla check`. What is expected here is what TLC prints, unless a comment says otherwise. */
final class CheckOptionsTest extends TestCase
{
    use ChecksSpecifications;

    private const string SMALL = <<<'TLA'
        ---- MODULE Small ----
        EXTENDS Naturals, TLC
        VARIABLES x, y
        vars == <<x, y>>
        Init == x = 0 /\ y = "a"
        Up == x < 3 /\ x' = x + 1 /\ UNCHANGED y
        Flip == y = "a" /\ y' = "b" /\ UNCHANGED x
        Reset == x = 3 /\ x' = 0 /\ y' = "a"
        Next == Up \/ Flip \/ Reset
        Spec == Init /\ [][Next]_vars
        Low == x < 2
        NotB == ~(x = 1 /\ y = "b")
        Small == x < 3
        Prop == <>(x = 2)
        Post == TLCGet("distinct") = 8
        OnlyX == x
        ====
        TLA;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(static fn (string $file) => is_file($file) && unlink($file), $this->files);
        SetValue::$maxSize = SetValue::MAX_SIZE;
    }

    private function file(): string
    {
        return $this->files[] = sys_get_temp_dir() . '/tla-php-option-' . bin2hex(random_bytes(6));
    }

    /** TLC ends with exit code 0 here and says that no error was found. */
    #[DataProvider('workers')]
    public function testContinueGoesOnAfterAnError(int $workers): void
    {
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low NotB\n", options: new CheckOptions(isContinuing: true), workers: $workers);
        self::assertCounts([12, 13, 8, 5], $result);
        self::assertSame(4, substr_count($output, 'Invariant Low is violated.'));
        self::assertSame(1, substr_count($output, 'Invariant NotB is violated.'));
        self::assertStringContainsString('Error: The search went on after 5 errors, printed above.', $output);
        self::assertStringNotContainsString('No error has been found', $output);
    }

    /** @return iterable<array{int}> */
    public static function workers(): iterable
    {
        yield [1];
        yield [2];
    }

    public function testDifftraceShowsWhatChanged(): void
    {
        [, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\n", options: new CheckOptions(showsDifferences: true));
        self::assertMatchesRegularExpression('/^State 1: .*\n\/\\\\ x = 0\n\/\\\\ y = "a"\n\nState 2: .*\n\/\\\\ x = 1\n\nState 3: .*\n\/\\\\ x = 2\n\/\\\\ y = "a"$/m', $output);
    }

    public function testInvariantsOnTheCommandLine(): void
    {
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\n", options: new CheckOptions(invariants: ['x < 9', 'Low \/ y = "a"']));
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString('Invariant Low \/ y = "a" is violated.', $output);
    }

    #[DataProvider('badInvariants')]
    public function testRefusesABadInvariant(string $expression, string $message): void
    {
        $this->expectException(TlaConfigError::class);
        $this->expectExceptionMessage($message);
        self::check(self::SMALL, "SPECIFICATION Spec\n", options: new CheckOptions(invariants: [$expression]));
    }

    /** @return iterable<array{string, string}> */
    public static function badInvariants(): iterable
    {
        yield ['zz', 'Unknown operator `zz`'];
        yield ['x >', 'Expected an expression'];
        yield ["x' > 1", 'must be about one state'];
        yield ['[](x < 1)', 'must be about one state'];
    }

    public function testInvlevelStopsAtALevel(): void
    {
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\n", options: new CheckOptions(invariantLevel: 3));
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString("\nState 3: ", $output);
        self::assertStringNotContainsString("\nState 4: ", $output);
    }

    public function testPostconditions(): void
    {
        $extra = "---- MODULE Extra ----\nEXTENDS TLC\nOk == PrintT(<<\"extra\", TLCGet(\"distinct\")>>)\nNo == TLCGet(\"distinct\") = 1\n====\n";
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\n", modules: ['Extra' => $extra], options: new CheckOptions(postconditions: ['Extra!Ok']));
        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('<<"extra", 8>>', $output);
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\n", modules: ['Extra' => $extra], options: new CheckOptions(postconditions: ['Extra!No']));
        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('Postcondition Extra!No', $output);
    }

    public function testDepthFirstSearch(): void
    {
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nCONSTRAINT Small\n", options: new CheckOptions(maxDepth: 5));
        self::assertSame(0, $result->exitCode);
        foreach (['2: 1 states generated, 1', '3: 3 states generated, 3', '4: 8 states generated, 5', '5: 16 states generated, 6'] as $level) {
            self::assertStringContainsString("Starting level {$level} distinct states found.", $output);
        }
        self::assertStringContainsString("\n25 states generated, 6 distinct states found.", $output);
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT NotB\n", options: new CheckOptions(maxDepth: 9));
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString("\nState 3: ", $output);
        self::assertStringNotContainsString("\nState 4: ", $output);
    }

    public function testLncheckOffLeavesOutTemporalProperties(): void
    {
        self::assertSame(13, self::check(self::SMALL, "SPECIFICATION Spec\nPROPERTY Prop\n")[0]->exitCode);
        self::assertCounts([0, 13, 8, 5], self::check(self::SMALL, "SPECIFICATION Spec\nPROPERTY Prop\n", options: new CheckOptions(checksLiveness: false))[0]);
    }

    public function testMaxSetSize(): void
    {
        $source = "---- MODULE Big ----\nEXTENDS Naturals\nASSUME {x * x : x \\in 1..20} # {}\n====\n";
        self::assertSame(0, self::check($source)[0]->exitCode);
        $this->expectException(TlaAssumptionError::class);
        $this->expectExceptionMessage('Attempted to construct a set with too many elements (>10).');
        self::check($source, options: new CheckOptions(maxSetSize: 10));
    }

    public function testViewShowsTheView(): void
    {
        [, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\nVIEW OnlyX\n", options: new CheckOptions(showsView: true));
        self::assertMatchesRegularExpression('/^State 2: .*\n1\n/m', $output);
    }

    public function testDumpOfEveryState(): void
    {
        $file = $this->file();
        $this->files[] = "{$file}.dump";
        [$result] = self::check(self::SMALL, "SPECIFICATION Spec\nCONSTRAINT Small\n", options: new CheckOptions(dump: new StateDump($file)));
        self::assertSame(6, $result->distinct);
        $dump = (string) file_get_contents("{$file}.dump");
        self::assertStringStartsWith("State 1:\n/\\ x = 0\n/\\ y = \"a\"\n\nState 2:\n", $dump);
        self::assertSame(6, substr_count($dump, 'State '));
    }

    #[DataProvider('workers')]
    public function testDumpOfTheGraph(int $workers): void
    {
        $file = $this->file();
        $this->files[] = "{$file}.dot";
        self::check(self::SMALL, "SPECIFICATION Spec\nCONSTRAINT Small\n", options: new CheckOptions(dump: new StateDump($file, ['actionlabels'])), workers: $workers);
        $dot = (string) file_get_contents("{$file}.dot");
        self::assertStringContainsString('digraph', $dot);
        self::assertSame(7, preg_match_all('/^-?\d+ -> -?\d+/m', $dot));
        self::assertSame(3, preg_match_all('/ -> .*label="Flip"/', $dot));
        self::assertSame(4, preg_match_all('/ -> .*label="Up"/', $dot));
        self::assertStringEndsWith("}\n}", $dot);
    }

    public function testDumpTraceAsJson(): void
    {
        $file = $this->file();
        [$result] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\n", options: new CheckOptions(traceFiles: [['json', $file]]));
        self::assertSame(12, $result->exitCode);
        $trace = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['counterexample', 'vars'], array_keys($trace));
        self::assertSame(['x', 'y'], $trace['vars']);
        self::assertEquals([[1, ['x' => 0, 'y' => 'a']], [2, ['x' => 1, 'y' => 'a']], [3, ['x' => 2, 'y' => 'a']]], $trace['counterexample']['state']);
        self::assertSame(['Up', 'Up'], array_map(static fn (array $step) => $step[1]['name'], $trace['counterexample']['action']));
    }

    public function testDumpTraceAsAModule(): void
    {
        $file = $this->file();
        self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\n", options: new CheckOptions(traceFiles: [['tla', $file]]));
        self::assertStringContainsString('---- MODULE', (string) file_get_contents($file));
    }

    public function testToolWrapsMessages(): void
    {
        [, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\n", options: new CheckOptions(isTool: true));
        self::assertStringContainsString("@!@!@STARTMSG 2110:1 @!@!@\nInvariant Low is violated.\n@!@!@ENDMSG 2110 @!@!@", $output);
        self::assertStringContainsString("@!@!@STARTMSG 2217:4 @!@!@\n1: <Initial predicate>\n/\\ x = 0\n/\\ y = \"a\"\n\n@!@!@ENDMSG 2217 @!@!@", $output);
        self::assertSame(substr_count($output, 'STARTMSG'), substr_count($output, 'ENDMSG'));
    }

    public function testContinueInASimulation(): void
    {
        [$result, $output] = self::check(self::SMALL, "SPECIFICATION Spec\nINVARIANT Low\n", new Simulation(4, 10), options: new CheckOptions(isContinuing: true));
        self::assertSame(12, $result->exitCode);
        self::assertStringContainsString('The search went on after ', $output);
    }
}
