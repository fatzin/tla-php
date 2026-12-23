<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Check\Checkpoint;
use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Check\StateCodec;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;
use TlaPhp\Syntax\Extents;

/** A run that is stopped and goes on ends as one that is not stopped. */
final class CheckpointTest extends TestCase
{
    private const string RING = <<<'TLA'
        ---- MODULE Ring ----
        EXTENDS Naturals
        CONSTANTS a, b, c
        VARIABLES at, n, m
        vars == <<at, n, m>>
        Init == at = a /\ n = 0 /\ m = {}
        Step == n < 12 /\ n' = n + 1 /\ at' = (IF at = a THEN b ELSE IF at = b THEN c ELSE a) /\ UNCHANGED m
        Add == n > 0 /\ \E x \in {a, b, c} : m' = m \cup {<<x, n % 7>>} /\ m' # m /\ n' = n - 1 /\ UNCHANGED at
        Next == Step \/ Add
        Spec == Init /\ [][Next]_vars /\ WF_vars(Step)
        Bound == \A x \in {a, b, c} : <<x, 6>> \notin m /\ <<x, 5>> \notin m /\ <<x, 4>> \notin m /\ <<x, 3>> \notin m
        Few == ~(n = 9 /\ m # {} /\ at = c)
        Ends == <>(m # {} /\ n = 12)
        ====
        TLA;
    private const string CONSTANTS = "CONSTANTS a = a b = b c = c\nSPECIFICATION Spec\nCONSTRAINT Bound\nCHECK_DEADLOCK FALSE\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-checkpoint-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents("{$this->directory}/Ring.tla", self::RING);
    }

    protected function tearDown(): void
    {
        foreach ([...glob("{$this->directory}/states/*") ?: [], ...glob("{$this->directory}/*") ?: []] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->directory);
    }

    /**
     * @param int|null $stopAfter stops when this many checkpoints were written
     * @return array{?CheckResult, string} no result when it was stopped
     */
    private function search(string $config, CheckOptions $options, int $workers = 1, ?int $stopAfter = null): array
    {
        file_put_contents("{$this->directory}/Ring.cfg", $config);
        $lines = [];
        $output = static function (string $line) use (&$lines, &$stopAfter): void {
            $lines[] = $line;
            if ($stopAfter !== null && str_starts_with($line, 'Checkpointing completed') && --$stopAfter === 0) {
                throw new \LogicException('stop');
            }
        };
        $model = Model::load("{$this->directory}/Ring.tla", null, $output, $options->coverage === null ? null : new Extents());
        $model->evaluator->randomness = new Randomness(1);
        try {
            $result = (new ModelChecker($model, $output, null, $workers, null, $options))->run();
        } catch (\LogicException) {
            $result = null;
        }
        $isAboutTheRun = static fn (string $line): bool => preg_match('/^(Finished|Computing|Starting recovery|Recovery|Checkpointing|The coverage statistics)/', $line) === 1;
        return [$result, implode("\n", array_filter($lines, static fn (string $line) => !$isAboutTheRun($line)))];
    }

    private function stopped(string $config, int $workers = 1, ?int $coverage = null): Checkpoint
    {
        [$result] = $this->search($config, new CheckOptions(coverage: $coverage, checkpointInterval: 0.0, checkpointDirectory: "{$this->directory}/states"), $workers, 1);
        self::assertNull($result, 'It ended before the first checkpoint.');
        return Checkpoint::open("{$this->directory}/states", '');
    }

    #[DataProvider('searches')]
    public function testGoesOnAsIfItHadNotStopped(string $config, int $exitCode, int $before, int $after, ?int $coverage = null): void
    {
        $config = self::CONSTANTS . $config;
        [$whole, $output] = $this->search($config, new CheckOptions(coverage: $coverage), $before);
        self::assertSame($exitCode, $whole?->exitCode);
        $checkpoint = $this->stopped($config, $before, $coverage);
        [$result, $rest] = $this->search($config, new CheckOptions(coverage: $coverage, checkpointDirectory: $checkpoint->directory, recovered: $checkpoint), $after);
        self::assertEquals($whole, $result);
        self::assertSame($output, $rest);
        // It is of no more use after a run without errors.
        self::assertSame($exitCode !== 0, is_file("{$this->directory}/states/checkpoint"));
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int, 3: int, 4?: int}> */
    public static function searches(): iterable
    {
        foreach ([[1, 1], [1, 3], [3, 1], [3, 3]] as [$before, $after]) {
            yield "no error, {$before} then {$after} workers" => ['', 0, $before, $after];
            yield "invariant, {$before} then {$after} workers" => ["INVARIANT Few\n", 12, $before, $after];
            yield "liveness, {$before} then {$after} workers" => ["PROPERTY Ends\n", 13, $before, $after];
            yield "coverage, {$before} then {$after} workers" => ['', 0, $before, $after, 1];
        }
    }

    /** Before it looks for cycles it saves the search too, with no state left to visit. */
    public function testGoesOnFromTheEndOfTheSearch(): void
    {
        $config = self::CONSTANTS . "PROPERTY Ends\n";
        [$whole, $output] = $this->search($config, new CheckOptions());
        // The interval never passes, so the only checkpoint is that one.
        [$result] = $this->search($config, new CheckOptions(checkpointInterval: 1e6, checkpointDirectory: "{$this->directory}/states"), 1, 1);
        self::assertNull($result);
        $checkpoint = Checkpoint::open("{$this->directory}/states", '');
        [$result, $rest] = $this->search($config, new CheckOptions(checkpointDirectory: $checkpoint->directory, recovered: $checkpoint));
        self::assertEquals($whole, $result);
        self::assertSame($output, $rest);
    }

    public function testRefusesAnotherSpecificationConfigurationOrOption(): void
    {
        $checkpoint = $this->stopped(self::CONSTANTS);
        $options = new CheckOptions(checkpointDirectory: $checkpoint->directory, recovered: $checkpoint);
        self::assertStringContainsString('the configuration is not as in that run', $this->refusal(self::CONSTANTS . "INVARIANT Few\n", $options));
        self::assertStringContainsString('the option -inv is not as in that run', $this->refusal(self::CONSTANTS, new CheckOptions(invariants: ['n < 99'], recovered: $checkpoint)));
        file_put_contents("{$this->directory}/Ring.tla", str_replace('n < 12', 'n < 13', self::RING));
        self::assertStringContainsString('module Ring is not as in that run', $this->refusal(self::CONSTANTS, $options));
    }

    private function refusal(string $config, CheckOptions $options): string
    {
        try {
            $this->search($config, $options);
        } catch (TlaConfigError $error) {
            return $error->getMessage();
        }
        self::fail('It went on.');
    }

    public function testRefusesADamagedCheckpoint(): void
    {
        $checkpoint = $this->stopped(self::CONSTANTS);
        $path = "{$checkpoint->directory}/checkpoint";
        $data = (string) file_get_contents($path);
        $middle = intdiv(strlen($data), 2);
        foreach ([substr($data, 0, -40), substr_replace($data, chr(ord($data[$middle]) ^ 1), $middle, 1), $data . 'x', 'something else', ''] as $damaged) {
            file_put_contents($path, $damaged);
            try {
                Checkpoint::open($checkpoint->directory, '');
                self::fail('It was opened.');
            } catch (TlaConfigError $error) {
                self::assertStringContainsString($path, $error->getMessage());
            }
        }
    }

    /** A file could name any class, whose __wakeup or __destruct would then run. */
    public function testMakesNoObjectsOfOtherClassesFromAFile(): void
    {
        $data = serialize(['x' => new \ArrayObject([1])]);
        StateCodec::readsFiles(true);
        try {
            self::assertNotInstanceOf(\ArrayObject::class, StateCodec::decode($data)['x']);
        } catch (\Error) {
            // Not a value of TLA+ either.
            self::addToAssertionCount(1);
        } finally {
            StateCodec::readsFiles(false);
        }
    }

    public function testLeavesNoTemporaryFiles(): void
    {
        $this->stopped(self::CONSTANTS);
        self::assertSame(["{$this->directory}/states/checkpoint"], glob("{$this->directory}/states/*"));
    }

    public function testGoesOnWithoutACheckpointThatCannotBeWritten(): void
    {
        file_put_contents("{$this->directory}/file", '');
        [$result, $output] = $this->search(self::CONSTANTS, new CheckOptions(checkpointInterval: 0.0, checkpointDirectory: "{$this->directory}/file/states"));
        self::assertSame(0, $result?->exitCode);
        self::assertStringContainsString('cannot write there', $output);
    }
}
