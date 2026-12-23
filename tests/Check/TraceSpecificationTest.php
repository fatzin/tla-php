<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Eval\Model;

/** A counterexample to look at again: -generateSpecTE and -loadTrace. */
final class TraceSpecificationTest extends TestCase
{
    private const string LOOP = <<<'TLA'
        ---- MODULE Loop ----
        EXTENDS Integers, TLC
        CONSTANTS Proc, None, Low
        VARIABLES n, who, f
        vars == <<n, who, f>>
        Init == n = -2 /\ who = None /\ f = [p \in Proc |-> "x \"y"]
        Step == n < 3 /\ n' = n + 1 /\ who' \in Proc /\ f' = [f EXCEPT ![who'] = "z"]
        Back == n = 3 /\ n' = Low /\ UNCHANGED <<who, f>>
        Next == Step \/ Back
        Spec == Init /\ [][Next]_vars /\ WF_vars(Next)
        Settles == <>[](n = 3)
        Moves == <>(n = 99)
        Small == n < 2
        LowDef == 0
        ====
        TLA;
    private const string CONFIG = "CONSTANTS\n  Proc = {p1, p2}\n  None = None\n  Low <- LowDef\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-trace-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents("{$this->directory}/Loop.tla", self::LOOP);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("{$this->directory}/*") ?: []);
        rmdir($this->directory);
    }

    /** @return array{CheckResult, string} the result and the states of the trace, without the names of the actions */
    private function search(string $path, CheckOptions $options = new CheckOptions()): array
    {
        $lines = [];
        $output = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $result = (new ModelChecker(Model::load($path, null, $output), $output, null, 1, null, $options))->run();
        preg_match_all('/^(?:State \d+(?:: Stuttering)?|\/\\\\ .*|Back to state \d+)/m', implode("\n", $lines), $matches);
        $states = [];
        foreach (explode('State ', implode("\n", $matches[0])) as $state) {
            $parts = explode("\n", trim($state));
            sort($parts);
            $states[] = implode("\n", $parts);
        }
        return [$result, implode("\n\n", $states)];
    }

    #[DataProvider('errors')]
    public function testTheSpecificationOfATraceHasThatTrace(string $config, int $exitCode): void
    {
        file_put_contents("{$this->directory}/Loop.cfg", self::CONFIG . $config);
        [$result, $trace] = $this->search("{$this->directory}/Loop.tla", new CheckOptions(traceSpecification: $this->directory));
        self::assertSame($exitCode, $result->exitCode);
        $files = glob("{$this->directory}/Loop_TTrace_*.tla") ?: [];
        self::assertCount(1, $files);
        [$again, $same] = $this->search($files[0]);
        self::assertSame($exitCode, $again->exitCode);
        self::assertSame($trace, $same);
        self::assertStringContainsString('n = ', $trace);
        self::assertLessThan($result->distinct, $again->distinct);
    }

    #[DataProvider('errors')]
    public function testALoadedTraceLeadsToTheSameError(string $config, int $exitCode): void
    {
        file_put_contents("{$this->directory}/Loop.cfg", self::CONFIG . $config);
        $path = "{$this->directory}/trace.json";
        [$result, $trace] = $this->search("{$this->directory}/Loop.tla", new CheckOptions(traceFiles: [['json', $path]]));
        [$again, $same] = $this->search("{$this->directory}/Loop.tla", new CheckOptions(loadedTrace: $path));
        self::assertSame($exitCode, $again->exitCode);
        self::assertSame($trace, $same);
        self::assertLessThan($result->generated, $again->generated);
    }

    /** @return iterable<string, array{string, int}> */
    public static function errors(): iterable
    {
        yield 'invariant' => ["SPECIFICATION Spec\nINVARIANT Small\n", 12];
        yield 'cycle' => ["SPECIFICATION Spec\nPROPERTY Settles\n", 13];
    }

    public function testTheSpecificationOfATraceThatStutters(): void
    {
        file_put_contents("{$this->directory}/Loop.cfg", self::CONFIG . "INIT Init\nNEXT Next\nPROPERTY Moves\n");
        [, $trace] = $this->search("{$this->directory}/Loop.tla", new CheckOptions(traceSpecification: $this->directory));
        [$again, $same] = $this->search((glob("{$this->directory}/Loop_TTrace_*.tla") ?: [''])[0]);
        self::assertSame(13, $again->exitCode);
        self::assertSame($trace, $same);
        self::assertStringContainsString('Stuttering', $trace);
    }

    public function testRefusesAFileWithoutATrace(): void
    {
        file_put_contents("{$this->directory}/Loop.cfg", self::CONFIG . "SPECIFICATION Spec\n");
        $this->expectException(TlaConfigError::class);
        $this->expectExceptionMessage('There is no trace in');
        $this->search("{$this->directory}/Loop.tla", new CheckOptions(loadedTrace: "{$this->directory}/Loop.cfg"));
    }
}
