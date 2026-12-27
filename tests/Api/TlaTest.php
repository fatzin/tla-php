<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Api\InvalidOptions;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Api\Problem;
use TlaPhp\Api\Report;
use TlaPhp\Api\SpecificationOptions;
use TlaPhp\Api\Step;
use TlaPhp\Api\Verdict;
use TlaPhp\Cli\Application;
use TlaPhp\Tla;

final class TlaTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    // The same as the command line

    /** @return iterable<string, array{string, PhpOptions, list<string>}> */
    public static function provideRuns(): iterable
    {
        yield 'a violated rule' => ['php/Account.php', new PhpOptions(), []];
        yield 'no error' => ['php/FixedAccount.php', new PhpOptions(), []];
        yield 'warnings' => ['php/Conditions.php', new PhpOptions(), []];
        yield 'stuck' => ['php/JobQueue.php', new PhpOptions(stuck: true), ['--stuck']];
        yield 'an object that is run' => ['php-objects/Subscription.php', new PhpOptions(), []];
        yield 'an object, with a limit' => ['php-objects/Subscription.php', new PhpOptions(maxStates: 2), ['--max-states', '2']];
        yield 'workers' => ['php/Account.php', new PhpOptions(workers: 2), ['--workers', '2']];
        yield 'a scenario' => ['api/Voucher.php', new PhpOptions(), []];
        yield 'a scenario with all options' => [
            'api/Voucher.php',
            new PhpOptions(class: 'Voucher', project: self::FIXTURES . '/php', database: 'postgres', isolation: 'repeatable-read', crashes: 1, redeliveries: 1, serial: true, maxStates: 5000, maxSeconds: 60, memory: '1G', failures: 1),
            ['--class', 'Voucher', '--project', self::FIXTURES . '/php', '--database', 'postgres', '--isolation', 'repeatable-read', '--crashes', '1', '--redeliveries', '1', '--serial', '--max-states', '5000', '--max-seconds', '60', '--memory', '1G', '--failures', '1'],
        ];
        yield 'a scenario, with a limit' => ['api/Voucher.php', new PhpOptions(maxStates: 3), ['--max-states', '3']];
        yield 'a directory' => ['scenarios/plain', new PhpOptions(), []];
        yield 'a directory where some cannot be run' => ['scenarios/locks-laravel', new PhpOptions(maxStates: 300), ['--max-states', '300']];
        yield 'a class that is not there' => ['php/Account.php', new PhpOptions(class: 'Nope'), ['--class', 'Nope']];
        yield 'a file that is not there' => ['php/Nope.php', new PhpOptions(), []];
    }

    /** @param list<string> $arguments */
    #[DataProvider('provideRuns')]
    public function testSaysWhatTheCommandLineSays(string $path, PhpOptions $options, array $arguments): void
    {
        $path = self::FIXTURES . "/{$path}";
        $report = Tla::checkPhp($path, $options);
        [$exitCode, $text] = self::runCommand('php', $path, ...$arguments);
        self::assertSame($text, $report->text);
        self::assertSame($exitCode, $report->exitCode);
        [$exitCode, $json] = self::runCommand('php', $path, '--json', ...$arguments);
        self::assertSame($json, $report->toJson());
        self::assertSame($exitCode, $report->exitCode);
        self::assertJsonStringEqualsJsonString($json, (string) json_encode($report));
        self::assertSame($exitCode === 0 && $report->results[0]->warnings === [], $report->isSuccess());
    }

    /** @return iterable<string, array{string, SpecificationOptions, list<string>}> */
    public static function provideSpecifications(): iterable
    {
        yield 'a violated invariant' => ['DieHard', new SpecificationOptions(seed: 1), []];
        yield 'a deadlock' => ['Features', new SpecificationOptions(seed: 1), []];
        yield 'without a search for deadlocks' => ['Features', new SpecificationOptions(seed: 1, deadlock: false), ['-deadlock']];
        yield 'random behaviors' => ['Features', new SpecificationOptions(seed: 1, simulate: 3, depth: 2), ['-simulate', 'num=3', '-depth', '2']];
        yield 'depth first' => ['Features', new SpecificationOptions(seed: 1, maxDepth: 3), ['-dfid', '3']];
        yield 'one more invariant' => ['DieHard', new SpecificationOptions(seed: 1, invariants: ['big < 5'], liveness: false, workers: 2, maxSetSize: 100), ['-inv', 'big < 5', '-lncheck', 'off', '-workers', '2', '-maxSetSize', '100']];
        yield 'another configuration' => ['DieHard', new SpecificationOptions(seed: 1, config: 'nope.cfg'), ['-config', 'nope.cfg']];
        yield 'without a configuration' => ['Cell', new SpecificationOptions(seed: 1), []];
        yield 'one that is not there' => ['Nope', new SpecificationOptions(seed: 1), []];
    }

    /** @param list<string> $arguments */
    #[DataProvider('provideSpecifications')]
    public function testChecksSpecificationsAsTheCommandLineDoes(string $name, SpecificationOptions $options, array $arguments): void
    {
        $path = self::FIXTURES . "/check/{$name}.tla";
        $report = Tla::checkSpecification($path, $options);
        [$exitCode, $text] = self::runCommand('check', $path, '-seed', '1', ...$arguments);
        $withoutTime = static fn (string $text) => preg_replace('/^Finished in .*$/m', '', $text);
        self::assertSame($withoutTime($text), $withoutTime($report->text));
        self::assertSame($exitCode, $report->exitCode);
    }

    /** @return array{int, string} the exit code, and what is printed */
    private static function runCommand(string ...$arguments): array
    {
        [$out, $errors] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $limit = (string) ini_get('memory_limit');
        try {
            $exitCode = (new Application($out, $errors))->run(array_values($arguments));
        } finally {
            ini_set('memory_limit', $limit);
        }
        return [$exitCode, stream_get_contents($out, offset: 0) . stream_get_contents($errors, offset: 0)];
    }

    /** An option that one of the two gets and the other does not is seen here. */
    public function testHasTheOptionsOfTheCommandLine(): void
    {
        preg_match('/^## tla php$(.*?)^### Exit codes$/ms', (string) file_get_contents(__DIR__ . '/../../docs/cli.md'), $section);
        preg_match_all('/`--([a-z-]+)/', $section[1], $options);
        // How it is told, which is what the report has methods for.
        $here = array_diff(array_unique($options[1]), ['json', 'write']);
        $parameters = array_map(
            static fn (\ReflectionParameter $parameter) => strtolower((string) preg_replace('/(?=[A-Z])/', '-', $parameter->name)),
            (new \ReflectionMethod(PhpOptions::class, '__construct'))->getParameters(),
        );
        self::assertEqualsCanonicalizing(array_values($here), $parameters);
    }

    /** There is no specification to write when the code already fails, so its report is what comes out. */
    public function testWritesTheReportOfCodeThatFails(): void
    {
        $path = self::FIXTURES . '/php-objects/Subscription.php';
        [$exitCode, $text] = self::runCommand('php', $path, '--write', sys_get_temp_dir());
        self::assertSame([12, Tla::checkPhp($path)->text], [$exitCode, $text]);
    }

    // The verdict

    /** @return iterable<string, array{string, Verdict, int, ?string}> */
    public static function provideClasses(): iterable
    {
        $rule = '#[\TlaPhp\Php\Attribute\Invariant] public function isSmall(): bool { return $this->a < 5; }';
        yield 'nothing is wrong' => ["final class A { private int \$a = 0; public function f(): void { \$this->a = 1; } {$rule} }", Verdict::NoErrorFound, 0, null];
        yield 'a rule is false' => ["final class A { private int \$a = 0; public function f(): void { \$this->a = 6; } {$rule} }", Verdict::Violated, 12, null];
        yield 'no rule' => ['final class A { private int $a = 0; public function f(): void { $this->a = 1; } }', Verdict::Warned, 0, 'There is no rule to check: only errors of PHP were looked for'];
        yield 'a method that always throws' => ["final class A { private int \$a = 0; public function f(): void { \$this->a = 1; } public function g(): void { if (\$this->a >= 0) { throw new \\DomainException('no'); } \$this->a = 2; } {$rule} }", Verdict::Warned, 0, 'A::g() threw every time, and never did its work'];
        yield 'an error of PHP' => ["final class A { private int \$a = 0; public function f(): void { \$this->a = intdiv(1, \$this->a); } {$rule} }", Verdict::Failed, 14, null];
        yield 'syntax' => ['final class A { public function f( }', Verdict::NotChecked, 150, null];
        yield 'not modelled' => ["final class A { private int \$a = 0; public function f(string \$x): void { \$this->a = strlen(\$x); } {$rule} }", Verdict::NotChecked, 255, null];
        yield 'nothing to make an object of' => ["abstract class A { private int \$a = 0; {$rule} }", Verdict::NotChecked, 255, null];
        $run = 'use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario}; use TlaPhp\Php\Model; #[Scenario(serial: %s)] final class S { public function setUp(): void { Model::table("t", ["a" => "int"]); Model::insert("t", ["a" => 0]); } #[Process(times: 2)] public function go(\PDO $pdo): void { %s } %s }';
        $write = '$a = $pdo->query("SELECT a FROM t")->fetchColumn(); $pdo->exec("UPDATE t SET a = " . ($a + 1));';
        $true = '#[AtEnd] public function isThere(): bool { return count(Model::rows("t")) === 1; }';
        yield 'a scenario without a rule at all' => [sprintf($run, 'false', $write, ''), Verdict::Warned, 0, 'There is no rule to check: only errors of PHP were looked for'];
        yield 'a scenario whose rule holds, and that loses something' => [sprintf($run, 'null', $write, $true), Verdict::Warned, 0, 'what the scenario checks holds, but in some order the processes end as they never do one after the other, so something may be lost or done twice. --serial shows how'];
        yield 'a scenario that is checked against the queue' => [sprintf($run, 'null', '$pdo->exec("UPDATE t SET a = a + 1");', ''), Verdict::NoErrorFound, 0, null];
        yield 'a scenario that never does its work' => [sprintf($run, 'null', 'throw new \RuntimeException("no");', $true), Verdict::Warned, 0, 'go() threw every time, and never did its work'];
    }

    #[DataProvider('provideClasses')]
    public function testOnlyCallsItASuccessWhenSomethingWasChecked(string $code, Verdict $verdict, int $exitCode, ?string $warning): void
    {
        $report = Tla::checkPhp($this->write("<?php\n{$code}\n"));
        self::assertSame($verdict, $report->verdict, $report->text);
        self::assertSame($exitCode, $report->exitCode);
        self::assertSame($verdict === Verdict::NoErrorFound, $report->isSuccess());
        self::assertSame($warning === null ? [] : [$warning], $report->results[0]->warnings);
        self::assertSame($report->isSuccess() ? null : $report->results[0], $report->getFailure());
        self::assertSame($verdict === Verdict::NoErrorFound || $verdict === Verdict::Warned, $report->results[0]->problems === []);
    }

    public function testRequestsThatAreAlwaysRefusedAreNoSuccess(): void
    {
        $data = ['neverFinished' => [], 'alwaysRefused' => ['S::go()' => ['status' => 404, 'request' => 'GET /x', 'why' => null]], 'checked' => [], 'serial' => true, 'exitCode' => 0, 'notes' => ['WARNING: a.php:1: something is missing', 'all is well']];
        $warnings = (new \ReflectionMethod(\TlaPhp\Php\PhpCheck::class, 'findWarnings'))->invoke(null, $data);
        self::assertSame(['GET /x in S::go() answered 404 every time, so it never did its work', 'a.php:1: something is missing'], $warnings);
        self::assertSame(Verdict::Warned, Verdict::of(0, $warnings));
    }

    public function testALimitIsNoSuccess(): void
    {
        foreach ([new PhpOptions(maxStates: 2), new PhpOptions(maxSeconds: 0)] as $options) {
            $report = Tla::checkPhp(self::FIXTURES . '/api/Voucher.php', $options);
            self::assertSame([Verdict::Incomplete, 2, false], [$report->verdict, $report->exitCode, $report->isSuccess()]);
            self::assertStringStartsWith('Not finished: ', $report->results[0]->problems[0]->message);
        }
        // A class with an exact translation, which is checked as a specification.
        $class = self::FIXTURES . '/php/FixedAccount.php';
        $report = Tla::checkPhp($class, new PhpOptions(maxSeconds: 0));
        self::assertSame([Verdict::Incomplete, 2, false], [$report->verdict, $report->exitCode, $report->isSuccess()]);
        self::assertStringStartsWith('Not finished: after 0 seconds ', $report->results[0]->problems[0]->message);
        self::assertSame(Verdict::NoErrorFound, Tla::checkPhp($class, new PhpOptions(maxSeconds: 60))->verdict);
    }

    /** @return iterable<string, array{string, string, SpecificationOptions, Verdict, int}> the definitions of Spec.tla, its configuration, options, and what comes out */
    public static function provideOutcomes(): iterable
    {
        $counter = "VARIABLE x\nInit == x = 0\nNext == x' = (x + 1) % 5\nSmall == x < 5\nTiny == x < 3\nComes == <>(x = 4)";
        $config = "INIT Init\nNEXT Next\n";
        yield 'a rule holds' => [$counter, "{$config}INVARIANT Small", new SpecificationOptions(), Verdict::NoErrorFound, 0];
        yield 'a rule is false' => [$counter, "{$config}INVARIANT Tiny", new SpecificationOptions(), Verdict::Violated, 12];
        yield 'a property is false' => [$counter, "SPECIFICATION Spec\nPROPERTY Comes", new SpecificationOptions(), Verdict::NotChecked, 151];
        yield 'something never happens' => [$counter, "{$config}PROPERTY Comes", new SpecificationOptions(), Verdict::Violated, 13];
        yield 'properties are left out' => [$counter, "{$config}INVARIANT Small\nPROPERTY Comes", new SpecificationOptions(liveness: false), Verdict::Warned, 0];
        yield 'only deadlocks are looked for' => [$counter, $config, new SpecificationOptions(), Verdict::NoErrorFound, 0];
        yield 'nothing is looked for' => [$counter, $config, new SpecificationOptions(deadlock: false), Verdict::Warned, 0];
        yield 'random behaviors' => [$counter, "{$config}INVARIANT Small", new SpecificationOptions(simulate: 5, depth: 50), Verdict::Incomplete, 0];
        yield 'random behaviors that find something' => [$counter, "{$config}INVARIANT Tiny", new SpecificationOptions(simulate: 5), Verdict::Violated, 12];
        yield 'not deep enough' => [$counter, "{$config}INVARIANT Small", new SpecificationOptions(maxDepth: 3), Verdict::Incomplete, 0];
        yield 'deep enough' => [$counter, "{$config}INVARIANT Small", new SpecificationOptions(maxDepth: 9), Verdict::NoErrorFound, 0];
        yield 'it stops itself' => [$counter . "\nStop == x = 2 => TLCSet(\"exit\", TRUE)", "{$config}INVARIANTS Small Stop", new SpecificationOptions(), Verdict::Incomplete, 0];
        yield 'nothing to begin with' => ["VARIABLE x\nInit == x = 0 /\\ x = 1\nNext == x' = x\nSmall == x < 5", "{$config}INVARIANT Small", new SpecificationOptions(), Verdict::Warned, 0];
        yield 'an assumption' => ['ASSUME 1 + 1 = 3', '', new SpecificationOptions(), Verdict::Violated, 10];
        yield 'only assumptions' => ['ASSUME 1 + 1 = 2', '', new SpecificationOptions(), Verdict::NoErrorFound, 0];
        yield 'nothing at all' => ['Two == 2', '', new SpecificationOptions(), Verdict::Warned, 0];
        yield 'an evaluation that fails' => ["VARIABLE x\nInit == x = 0\nNext == x' = x + \"a\"", $config, new SpecificationOptions(), Verdict::NotChecked, 75];
        yield 'an assertion' => ["VARIABLE x\nInit == x = 0\nNext == Assert(FALSE, \"no\") /\\ x' = x", $config, new SpecificationOptions(), Verdict::Failed, 14];
        yield 'a deadlock' => ["VARIABLE x\nInit == x = 0\nNext == x = 0 /\\ x' = 1", $config, new SpecificationOptions(), Verdict::Stuck, 11];
        yield 'syntax' => ['Two == (', '', new SpecificationOptions(), Verdict::NotChecked, 150];
    }

    #[DataProvider('provideOutcomes')]
    public function testOnlyCallsASpecificationASuccessWhenEveryStateWasChecked(string $definitions, string $config, SpecificationOptions $options, Verdict $verdict, int $exitCode): void
    {
        $file = $this->write('', 'Spec.tla');
        file_put_contents($file, "---- MODULE Spec ----\nEXTENDS Integers, TLC\n{$definitions}\n====\n");
        $this->files[] = $settings = substr($file, 0, -4) . '.cfg';
        file_put_contents($settings, $config);
        $report = Tla::checkSpecification($file, $options);
        self::assertSame([$verdict, $exitCode], [$report->verdict, $report->exitCode], $report->text);
        self::assertSame($verdict === Verdict::NoErrorFound, $report->isSuccess());
        self::assertSame(in_array($verdict, [Verdict::NoErrorFound, Verdict::Warned], true), $report->results[0]->problems === []);
        self::assertSame($verdict === Verdict::Warned, $exitCode === 0 && $report->results[0]->warnings !== []);
        self::assertSame($verdict->value, $report->toArray()['status']);
    }

    public function testTheWorstOfSeveralResultsCounts(): void
    {
        $results = [];
        foreach ([[0, []], [0, ['a warning']], [12, []], [2, []]] as [$exitCode, $warnings]) {
            $results[] = new \TlaPhp\Api\Result('A', Verdict::of($exitCode, $warnings), $exitCode, [], [], null, $warnings, [], 1, 1, "{$exitCode}\n", []);
        }
        self::assertSame(Verdict::Violated, (new Report($results, true))->verdict);
        self::assertSame(12, (new Report($results, true))->exitCode);
        self::assertSame(Verdict::Warned, (new Report([$results[0], $results[1]], true))->verdict);
        self::assertSame($results[1], (new Report($results, true))->getFailure());
        self::assertSame("0\n\n0\n\n12\n\n2\n", (new Report($results, true))->text);
        $this->expectException(\LogicException::class);
        new Report([], true);
    }

    // The counterexample

    public function testTellsTheStepsOfAScenario(): void
    {
        $file = (string) realpath(self::FIXTURES . '/scenarios/plain/Transfer.php');
        $result = Tla::checkPhp($file)->results[0];
        self::assertSame('Plain\Transfer', $result->name);
        self::assertEquals([new Problem('Invariant violated: Transfer::noMoneyAppears()', $file, 50)], $result->problems);
        self::assertCount(6, $result->steps);
        self::assertEquals(new Step('withdraw #1', "select balance from accounts where id = '1'", 'balance 100', $file, 21, []), $result->steps[0]);
        self::assertEquals(new Step('withdraw #1', 'commit', 'ends', $file, 28, ['accounts 1: balance 100 -> 40', 'cash: + 60']), $result->steps[3]);
        self::assertSame([19, 21], [$result->states, $result->tried]);
        self::assertStringContainsString('Database: MySQL', $result->notes[0]);
    }

    public function testTellsTheStepsOfAClass(): void
    {
        $file = self::FIXTURES . '/php/Account.php';
        self::assertEquals([
            new Step(null, 'new Account(limit: 1)', null, $file, 16, ['$balance = 0', '$held = 0', '$limit = 1']),
            new Step(null, 'hold(amount: 1)', 'returned true at line 36', $file, 30, ['$held: 0 -> 1']),
            new Step(null, 'withdraw(amount: 1)', null, $file, 40, ['$balance: 0 -> -1']),
        ], Tla::checkPhp($file)->results[0]->steps);
    }

    /** With a translation and without one, the call that fails is the last step. */
    public function testTheCallThatFailsIsAStep(): void
    {
        foreach (['', ' extends P'] as $parent) {
            $file = $this->write("<?php\nabstract class P { protected int \$b = 0; }\nfinal class A{$parent} {\n    private int \$a = 2;\n    public function f(): void { \$this->a--; }\n    public function g(): void { \$this->a = intdiv(4, \$this->a); }\n}\n");
            $steps = Tla::checkPhp($file)->results[0]->steps;
            self::assertSame(['new A()', 'f()', 'f()', 'g()'], array_column($steps, 'action'));
            self::assertSame([['$a: 1 -> 0'], []], [array_values(array_filter($steps[2]->changes)), $steps[3]->changes]);
            self::assertSame('threw DivisionByZeroError at line 6', $steps[3]->result);
            self::assertSame([$file, 6], [$steps[3]->file, $steps[3]->line]);
        }
    }

    public function testTellsTheStepsOfASpecification(): void
    {
        $file = $this->write('', 'Spec.tla');
        file_put_contents($file, "---- MODULE Spec ----\nEXTENDS Integers\nVARIABLES x, y\nInit == x = 0 /\\ y = 0\nAdd(n) == x < 2 /\\ x' = x + n /\\ y' = y\nBack == x = 2 /\\ x' = 1 /\\ y' = y\nNext == Add(1) \\/ Back\nSpec == Init /\\ [][Next]_<<x, y>> /\\ WF_<<x, y>>(Next)\nComes == <>(y = 1)\n====\n");
        $this->files[] = $config = substr($file, 0, -4) . '.cfg';
        file_put_contents($config, "SPECIFICATION Spec\nPROPERTY Comes\n");
        $result = Tla::checkSpecification($file)->results[0];
        self::assertSame(Verdict::Violated, $result->verdict, $result->text);
        self::assertEquals([new Problem('Temporal property Comes was violated.', $file, 9)], $result->problems);
        self::assertEquals([
            new Step(null, 'Initial predicate', null, null, null, ['x = 0', 'y = 0']),
            new Step(null, 'Add(1)', null, $file, 5, ['x: 0 -> 1']),
            new Step(null, 'Add(1)', null, $file, 5, ['x: 1 -> 2']),
        ], $result->steps);
        self::assertSame(2, $result->backToStep);
    }

    // Wrong calls

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function provideWrongCalls(): iterable
    {
        yield 'database' => [static fn () => new PhpOptions(database: 'oracle'), "There is no database 'oracle'"];
        yield 'isolation' => [static fn () => new PhpOptions(isolation: 'nope'), "There is no isolation level 'nope'"];
        yield 'a number' => [static fn () => new PhpOptions(crashes: -1), 'crashes needs a number from 0 on, not -1.'];
        yield 'workers' => [static fn () => new PhpOptions(workers: 0), 'workers needs a number from 1 on, not 0.'];
        yield 'memory' => [static fn () => new PhpOptions(memory: 'much'), "memory needs a size such as 4G, not 'much'."];
        yield 'seed' => [static fn () => new SpecificationOptions(seed: 1 << 40), 'seed needs a 32-bit integer'];
        yield 'two searches' => [static fn () => new SpecificationOptions(simulate: 1, maxDepth: 2), 'maxDepth does not work with simulate'];
        yield 'depth first with workers' => [static fn () => new SpecificationOptions(workers: 2, maxDepth: 2), 'maxDepth works with one worker only.'];
        yield 'project' => [static fn () => Tla::checkPhp(self::FIXTURES . '/api/Voucher.php', new PhpOptions(project: '/nope')), 'project needs the directory of an application'];
        yield 'of a scenario' => [static fn () => Tla::checkPhp(self::FIXTURES . '/php/Account.php', new PhpOptions(crashes: 0)), '--crashes is for scenarios'];
        yield 'of a class' => [static fn () => Tla::checkPhp(self::FIXTURES . '/api/Voucher.php', new PhpOptions(stuck: true)), '--stuck is for classes'];
        yield 'of code that is run' => [static fn () => Tla::checkPhp(self::FIXTURES . '/php/Account.php', new PhpOptions(maxStates: 5)), '--max-states is for code that is run'];
        yield 'a directory without scenarios' => [static fn () => Tla::checkPhp(self::FIXTURES . '/php'), 'There is no class with #[Scenario]'];
    }

    /** @param \Closure(): mixed $call */
    #[DataProvider('provideWrongCalls')]
    public function testThrowsForAWrongCall(\Closure $call, string $message): void
    {
        $this->expectException(InvalidOptions::class);
        $this->expectExceptionMessage($message);
        $call();
    }

    private function write(string $text, string $name = 'A.php'): string
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'tla-api-');
        $this->files[] = $base;
        // The name of a module is that of its file for TLC only.
        $file = $base . strrchr($name, '.');
        $this->files[] = $file;
        file_put_contents($file, $text);
        return $file;
    }
}
