<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/** `tla php`, from the arguments to the report. */
final class PhpCommandTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/php';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->directory}/*") ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return array{int, string, string} */
    private static function runPhp(string ...$arguments): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);
        $exitCode = (new Application($stdout, $stderr))->run(['php', ...array_values($arguments)]);
        rewind($stdout);
        rewind($stderr);
        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    /** @return array{int, array<string, mixed>} */
    private static function runJson(string ...$arguments): array
    {
        [$exitCode, $output] = self::runPhp(...[...$arguments, '--json']);
        $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame($exitCode, $data['exitCode']);
        return [$exitCode, $data];
    }

    private function writeClass(string $members, string $name = 'Example'): string
    {
        $file = "{$this->directory}/{$name}.php";
        file_put_contents($file, "<?php\nuse TlaPhp\\Php\\Attribute\\{Constraint, Eventually, Fair, Ignore, Invariant, Range, Values};\nfinal class {$name} {\n{$members}\n}\n");
        return $file;
    }

    public function testShowsTheCallsThatBreakAnInvariant(): void
    {
        $file = self::FIXTURES . '/Account.php';
        [$exitCode, $output] = self::runPhp($file);
        self::assertSame(12, $exitCode);
        self::assertStringStartsWith(<<<TEXT
            Invariant violated: Account::holdsAreCovered()
              at {$file}:59

              1. new Account(limit: 1)  (line 16)
                   \$balance = 0, \$held = 0, \$limit = 1
              2. hold(amount: 1) returned true at line 36  (line 30)
                   \$balance = 0, \$held = 1, \$limit = 1
              3. withdraw(amount: 1)  (line 40)
                   \$balance = -1, \$held = 1, \$limit = 1

            TEXT, $output);
    }

    /** @return iterable<string, array{string}> what makes the class translated, or run by the interpreter */
    public static function provideWays(): iterable
    {
        yield 'translated to TLA+' => [''];
        yield 'run by the interpreter' => [' private float $x = 0.0;'];
    }

    #[DataProvider('provideWays')]
    public function testAnErrorOfPhpIsABugAndAnExceptionIsAnAnswer(string $more): void
    {
        $file = $this->writeClass("private int \$n = 0;{$more}\npublic function add(): void { \$this->n = min(2, \$this->n + 1); }\npublic function share(): int { return intdiv(1, 1 - \$this->n); }");
        [$exitCode, $data] = self::runJson($file);
        self::assertSame([14, 'error'], [$exitCode, $data['status']]);
        self::assertStringStartsWith('Example::share() throws DivisionByZeroError', $data['problem']['message']);
        self::assertSame(['add'], array_values(array_diff(array_column(array_column($data['trace'], 'call'), 'method'), ['__construct'])));
        self::assertSame(['share', 6], [$data['failedCall']['method'], $data['failedCall']['threw']['line']]);
        // The same when it is announced, or is an exception.
        $file = $this->writeClass("private int \$n = 0;{$more}\npublic function add(): void { \$this->n = min(2, \$this->n + 1); }\n/** @throws \\ArithmeticError */ public function share(): int { return intdiv(1, 1 - \$this->n); }\npublic function take(): void { if (\$this->n === 0) { throw new \\UnderflowException(); } \$this->n--; }");
        [$exitCode, $data] = self::runJson($file);
        self::assertSame([0, 'ok', []], [$exitCode, $data['status'], $data['neverFinished']]);
    }

    #[DataProvider('provideWays')]
    public function testThrowsVoidAllowsNoException(string $more): void
    {
        [$exitCode, $output] = self::runPhp($this->writeClass("private int \$n = 1;{$more}\n/** @throws void */ public function take(): void { if (\$this->n === 0) { throw new \\UnderflowException('Empty'); } \$this->n--; }"));
        self::assertSame(14, $exitCode);
        self::assertMatchesRegularExpression('/^Example::take\(\) throws UnderflowException(: Empty)?, though the PHPDoc of the method says that it throws nothing\n/', $output);
        self::assertStringContainsString('<- the problem is in this call', $output);
    }

    #[DataProvider('provideWays')]
    public function testAConstructorThatFailsIsABug(string $more): void
    {
        [$exitCode, $data] = self::runJson($this->writeClass("private int \$n = 0;{$more}\npublic function __construct(#[Values(1, 0)] int \$by) { \$this->n = intdiv(4, \$by); }"));
        self::assertSame(14, $exitCode);
        self::assertStringStartsWith('Example::__construct() throws DivisionByZeroError', $data['problem']['message']);
        self::assertSame(['by' => 0], $data['failedCall']['arguments']);
    }

    #[DataProvider('provideWays')]
    public function testSaysWhichMethodsNeverFinished(string $more): void
    {
        $file = $this->writeClass("private int \$n = 0;{$more}\npublic function add(): void { \$this->n = min(3, \$this->n + 1); }\npublic function pay(): void { if (\$this->n < 9) { throw new \\DomainException(); } \$this->n = 0; }\npublic function none(): int { throw new \\LogicException(); }\npublic function late(): void { if (\$this->n < 3) { throw new \\DomainException(); } }\n#[Invariant] public function ok(): bool { return true; }");
        [$exitCode, $output] = self::runPhp($file);
        self::assertSame(0, $exitCode);
        self::assertStringStartsWith("WARNING: Example::", $output);
        self::assertStringContainsString("No other error found in Example.\n", $output);
        self::assertStringNotContainsString("\nNo error found", $output);
        $never = self::runJson($file)[1]['neverFinished'];
        sort($never);
        self::assertSame(['Example::none()', 'Example::pay()'], $never);
    }

    #[DataProvider('provideWays')]
    public function testSaysThatNothingChanged(string $more): void
    {
        $buy = 'public function buy(): void { if ($this->isOpen) { $this->add(); } } private function add(): void { $this->sold++; } #[Invariant] public function ok(): bool { return $this->sold <= 1; }';
        $file = $this->writeClass("private int \$sold = 0; private bool \$isOpen = false;{$more}\n{$buy}");
        [$exitCode, $output] = self::runPhp($file);
        self::assertSame(0, $exitCode);
        self::assertStringStartsWith("WARNING: nothing changed in anything that was tried, so only the state at the start was looked at. Nothing below says that it works.\nNo other error found in Example.\n", $output);
        self::assertStringContainsString('Example::buy() never changed anything, in any state that was reached, though ' . basename($file) . ':', $output);
        self::assertTrue(self::runJson($file)[1]['nothingChanged']);
        // Another one does change something, so only a note is left.
        $file = $this->writeClass("private int \$sold = 0; private bool \$isOpen = false; private bool \$isNew = true;{$more}\n{$buy}\npublic function use(): void { \$this->isNew = false; }");
        $output = self::runPhp($file)[1];
        self::assertStringStartsWith("No error found in Example.\n", $output);
        self::assertStringContainsString('Example::buy() never changed anything', $output);
        self::assertStringNotContainsString('Example::use() never', $output);
    }

    #[DataProvider('provideWays')]
    public function testAClassThatChangesNothingIsNoWarning(string $more): void
    {
        [$exitCode, $data] = self::runJson($this->writeClass("private int \$n = 1;{$more}\npublic function get(): int { \$n = \$this->n; \$n++; return \$n; }\n#[Invariant] public function ok(): bool { return \$this->n === 1; }"));
        self::assertSame([0, false, []], [$exitCode, $data['nothingChanged'], array_filter($data['notes'], static fn (string $note) => str_contains($note, 'never changed'))]);
    }

    #[DataProvider('provideWays')]
    public function testComparesWhatMethodsReturnWithTheirPhpDoc(string $more): void
    {
        $file = $this->writeClass(<<<PHP
            private int \$n = 0;{$more}
            /** @return int<0, 2> */ public function add(): int { \$this->n = min(\$this->n + 1, 2); return \$this->n; }
            /** @return int<0, 1> */ public function get(): int { return \$this->n; }
            /** @return non-empty-list<int> */ public function all(): array { return []; }
            /** @return array<string, int> */ public function named(): array { return ['1' => 1, 'b' => 2]; }
            /** @return Something<int> */ public function unknown(): array { return []; }
            /** @return int<0, 1>|null */ public function maybe(): ?int { return null; }
            #[Invariant] public function ok(): bool { return \$this->n < 3; }
            PHP);
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(0, $exitCode);
        $told = array_values(array_filter($data['notes'], static fn (string $note) => str_starts_with($note, 'WARNING: ')));
        sort($told);
        self::assertCount(2, $told, implode("\n", $told));
        self::assertMatchesRegularExpression('/^WARNING: Example::all\(\) returned \[\], and its PHPDoc in \S+:\d+ says non-empty-list<int>$/', $told[0]);
        self::assertMatchesRegularExpression('/^WARNING: Example::get\(\) returned 2, and its PHPDoc in \S+:\d+ says int<0, 1>$/', $told[1]);
    }

    public function testCountsTheStatesInsideTheConstraint(): void
    {
        $members = 'private float $x = 0.0; private int $n = 0; private int $m = 0; public function step(#[Range(0, 30)] int $m): void { $this->n++; $this->m = $m; } #[Constraint] public function small(): bool { return $this->n === 0 || $this->m === 0 && $this->n < 9; }';
        // 9 states inside, and 30 just outside of it for each of them but the last.
        self::assertSame(0, self::runPhp($this->writeClass($members), '--max-states', '60')[0]);
        [$exitCode, $output] = self::runPhp($this->writeClass($members), '--max-states', '20');
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('are just outside of it, one call away. A smaller #[Constraint] does not help much', $output);
        [$exitCode, $output] = self::runPhp($this->writeClass(str_replace(['< 9', 'Range(0, 30)'], ['< 900', 'Range(0, 1)'], $members)), '--max-states', '70');
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('more than 70 states inside the #[Constraint]. Make it or the ranges smaller', $output);
    }

    public function testShowsNumbersThatJsonDoesNotHave(): void
    {
        $file = $this->writeClass('private float $a = 1.0; private float $b = 1.0; private float $c = 0.5; public function grow(): void { $this->a = INF; $this->b = -INF; $this->c = NAN; } #[Invariant] public function ok(): bool { return $this->a < 9.0; }');
        self::assertStringContainsString('$a = INF, $b = -INF, $c = NAN', self::runPhp($file)[1]);
        self::assertSame(['a' => 'INF', 'b' => '-INF', 'c' => 'NAN'], self::runJson($file)[1]['trace'][1]['properties']);
    }

    public function testShowsEveryInvariantThatTheLastStateViolates(): void
    {
        $members = 'private int $n = 0; public function add(): void { $this->n++; } #[Invariant] public function a(): bool { return $this->n < 2; } #[Invariant] public function b(): bool { return $this->n < 3; } #[Invariant] public function c(): bool { return $this->n !== 2; }';
        foreach (['', ' private float $x = 0.0;'] as $more) {
            $file = $this->writeClass($members . $more);
            [$exitCode, $data] = self::runJson($file);
            self::assertSame(12, $exitCode);
            self::assertStringEndsWith('::a()', $data['violated']['name']);
            self::assertCount(1, $data['alsoViolated']);
            self::assertStringEndsWith('::c()', $data['alsoViolated'][0]['name']);
            self::assertMatchesRegularExpression('/^  also violated there: \w+::c\(\), line \d+$/m', self::runPhp($file)[1]);
        }
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function provideGrowth(): iterable
    {
        $grows = 'private int $n = 0; public function add(): void { $this->n++; }';
        yield 'a number' => ["{$grows} #[Invariant] public function ok(): bool { return \$this->n !== 200; }", 'after 100 calls $n is 100, and there is no #[Constraint]'];
        yield 'a negative number' => ['private int $n; public function __construct() { $this->n = 0; } public function take(#[Range(1, 2)] int $by): void { $this->n -= $by; } #[Invariant] public function ok(): bool { return $this->n > -200; }', 'after 100 calls $n is -100,'];
        yield 'a list' => ['/** @var list<int> */ private array $all = []; public function add(): void { $this->all[] = 1; } #[Invariant] public function ok(): bool { return count($this->all) < 150; }', 'after 100 calls $all has 100 elements'];
        yield 'an invariant ends it' => ["{$grows} #[Invariant] public function ok(): bool { return \$this->n < 50; }", null];
        yield 'a limit in the code' => ['private int $n = 0; public function add(): void { if ($this->n < 50) { $this->n++; } }', null];
        yield 'a constraint' => ["{$grows} #[Constraint] public function few(): bool { return \$this->n < 150; }", null];
    }

    #[DataProvider('provideGrowth')]
    public function testWarnsBeforeASearchThatMayNotEnd(string $members, ?string $warning): void
    {
        $error = self::runPhp($this->writeClass($members))[2];
        $warning === null ? self::assertSame('', $error) : self::assertStringContainsString($warning, $error);
    }

    public function testAMethodThatChangesNothingNeedsNoValues(): void
    {
        $file = $this->writeClass('private int $n = 0; public function turn(): void { $this->n = 1 - $this->n; } public function isOwnedBy(int $owner): bool { return $this->n === $owner; }');
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(0, $exitCode);
        self::assertArrayNotHasKey('engine', $data);
        // PHP may warn or throw in this one, so it does.
        $file = $this->writeClass('/** @var list<int> */ private array $all = [1]; public function get(int $at): int { return $this->all[$at]; }');
        [$exitCode, , $error] = self::runPhp($file);
        self::assertSame(255, $exitCode);
        self::assertStringContainsString('$at is int, which has no finite set of values to try', $error);
    }

    public function testTellsEverythingThatHasNoValuesAtOnce(): void
    {
        $file = $this->writeClass("private float \$a = 0.0;\npublic function one(float \$x, string \$y, bool \$z): void { \$this->a = \$x; }\npublic function two(array \$w): void { \$this->a++; }");
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(255, $exitCode);
        self::assertSame([[5, '$x'], [5, '$y'], [6, '$w']], array_map(static fn (array $error) => [$error['line'], strtok($error['message'], ' ')], $data['errors']));
    }

    public function testTheCorrectedClassPasses(): void
    {
        [$exitCode, $output] = self::runPhp(self::FIXTURES . '/FixedAccount.php', '--workers', '2');
        self::assertSame(0, $exitCode);
        self::assertStringContainsString("No error found in TlaPhp\\Tests\\Fixtures\\Php\\FixedAccount.\n  holds: FixedAccount::holdsAreCovered(), line ", $output);
        self::assertStringContainsString('36 distinct states', $output);
    }

    public function testJsonHasTheSameInformation(): void
    {
        $file = self::FIXTURES . '/Account.php';
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(12, $exitCode);
        self::assertSame('violation', $data['status']);
        self::assertSame(['message' => 'Invariant violated: Account::holdsAreCovered()', 'file' => $file, 'line' => 59], $data['problem']);
        self::assertSame(['name' => 'Account::holdsAreCovered()', 'file' => $file, 'line' => 59], $data['violated']);
        self::assertCount(3, $data['trace']);
        self::assertSame([
            'call' => ['method' => 'hold', 'arguments' => ['amount' => 1], 'file' => $file, 'line' => 30, 'returned' => true, 'returnedAtLine' => 36],
            'properties' => ['balance' => 0, 'held' => 1, 'limit' => 1],
        ], $data['trace'][1]);
    }

    public function testChecksTemporalAttributes(): void
    {
        [$exitCode, $data] = self::runJson(self::FIXTURES . '/Order.php');
        self::assertSame(13, $exitCode);
        self::assertSame('Temporal property violated: #[Eventually] of Order::isDone()', $data['problem']['message']);
        self::assertSame(['backToStep' => 1, 'call' => null], $data['loop']);
        self::assertSame([], $data['notChecked']);
        self::assertSame(['Order::describe() has #[Ignore]: formats a text'], $data['notInModel']);
    }

    public function testShowsACallThatIsRepeatedForEver(): void
    {
        $file = $this->writeClass(<<<'PHP'
            private bool $isOn = false; private bool $isDone = false;
            #[Fair] public function flip(): void { $this->isOn = !$this->isOn; }
            #[Eventually] public function done(): bool { return $this->isDone; }
            PHP);
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(13, $exitCode);
        self::assertSame(1, $data['loop']['backToStep']);
        self::assertSame('flip', $data['loop']['call']['method']);
        self::assertStringContainsString('back to step 1, and so on for ever', self::runPhp($file)[1]);
    }

    public function testFairnessMakesAnEventualityHold(): void
    {
        $members = <<<'PHP'
            private int $a = 0;
            %s public function next(): void { if ($this->a === 2) { throw new \LogicException(); } $this->a++; }
            public function start(): bool { return $this->a === 0; }
            #[Eventually(after: 'start')] public function done(): bool { return $this->a === 2; }
            PHP;
        self::assertSame(0, self::runPhp($this->writeClass(sprintf($members, '#[Fair(strong: true)]')))[0]);
        self::assertSame(13, self::runPhp($this->writeClass(sprintf($members, '')))[0]);
    }

    public function testSaysWhatWasNotChecked(): void
    {
        // The invariant stops the search before the temporal property is looked at.
        [$exitCode, $data] = self::runJson($this->writeClass(<<<'PHP'
            private int $a = 0;
            public function next(): void { $this->a = 1; }
            #[Invariant] public function isZero(): bool { return $this->a === 0; }
            #[Eventually] public function isOne(): bool { return $this->a === 1; }
            PHP));
        self::assertSame(12, $exitCode);
        self::assertSame(['#[Eventually] of Example::isOne()'], $data['notChecked']);
    }

    public function testFindsStatesWhereNothingCanHappen(): void
    {
        $file = $this->writeClass('private int $a = 0; public function next(): void { if ($this->a === 2) { throw new \LogicException(); } $this->a++; }');
        self::assertSame(0, self::runPhp($file)[0]);
        [$exitCode, $data] = self::runJson($file, '--stuck');
        self::assertSame(11, $exitCode);
        self::assertSame('stuck', $data['status']);
        self::assertCount(3, $data['trace']);
    }

    /** @return iterable<string, array{string, string, int, string|null}> members, message, exit code, and the method that failed */
    public static function stops(): iterable
    {
        yield 'undefined key' => ['/** @var list<int> */ private array $l = [1]; private int $a = 0; public function run(): void { $this->a = $this->l[1]; }', 'undefined array key in $this->l[1]', 14, 'run'];
        yield 'undefined key in a change' => ["/** @var array<string, int> */ private array \$m = ['x' => 1]; public function run(): void { \$this->m['y']++; }", "undefined array key in \$this->m['y']", 14, 'run'];
        yield 'key of an empty array' => ['private int $a = 0; public function run(): void { $x = []; $this->a = $x[0]; }', 'this key is undefined, the array is empty', 14, 'run'];
        yield 'change of an empty array' => ['private int $a = 0; public function run(): void { $x = []; $x[0] += 1; $this->a = 1; }', 'this key is undefined, the array is empty', 14, 'run'];
        yield 'null in a sum' => ['private ?int $n = null; private int $a = 0; public function run(): void { $this->a = $this->n + 1; }', 'null is used as int', 14, 'run'];
        yield 'null in a list' => ['private ?int $n = null; /** @var list<int> */ private array $l = []; public function run(): void { $this->l[] = $this->n; }', 'null is stored in list<int>', 14, 'run'];
        yield 'literal null in a list' => ['/** @var list<int> */ private array $l = []; public function run(): void { $this->l[] = null; }', 'null is stored in list<int>', 14, 'run'];
        yield 'warning in a method that changes nothing' => ['/** @var list<int> */ private array $l = [1]; public function get(#[Range(0, 1)] int $i): int { return $this->l[$i]; }', 'undefined array key in $this->l[$i]', 14, 'get'];
        yield 'gap in a list' => ['/** @var list<int> */ private array $l = []; public function run(): void { $this->l[1] = 1; }', 'this key leaves a gap, so the array is no longer a list', 14, 'run'];
        yield 'endless loop' => ['private int $a = 1; public function run(): void { while ($this->a !== 0) { $this->a = 3 - $this->a; } }', 'this loop did not end after 1000 iterations', 14, 'run'];
        yield 'zero in a compound remainder' => ['private int $a = 1; private int $b = 0; public function run(): void { $this->a %= $this->b; }', 'the divisor is 0; PHP throws, but some versions set the property to 0 first', 14, 'run'];
        yield 'invariant that throws' => ['private int $a = 0; public function run(): void { $this->a = 1; } #[Invariant] public function ok(): bool { return intdiv(1, 1 - $this->a) === 1; }', 'Example::ok() throws DivisionByZeroError', 14, 'run'];
        yield 'constructor that always throws' => ['private int $a = 0; public function __construct() { throw new \LogicException(); }', 'The constructor throws with every argument it was given', 255, null];
        yield 'more than 32 bits' => ['private int $a = 2; public function run(): void { $this->a = $this->a * $this->a; }', 'an integer left the 32-bit range the checker has', 75, 'run'];
    }

    #[DataProvider('stops')]
    public function testStopsWhereTheModelCannotFollow(string $members, string $message, int $exitCode, ?string $method): void
    {
        $file = $this->writeClass($members);
        [$actual, $data] = self::runJson($file);
        self::assertSame('error', $data['status']);
        self::assertStringContainsString($message, $data['problem']['message']);
        self::assertSame($exitCode, $actual);
        self::assertSame($method, $data['failedCall']['method'] ?? null);
        if ($exitCode === 14) {
            self::assertSame([$file, 4], [$data['problem']['file'], $data['problem']['line']]);
        }
    }

    public function testRefusesUnsupportedCode(): void
    {
        $file = $this->writeClass("public function run(float \$x): void {}\nprivate float \$a = 0.0;");
        [$exitCode, $data] = self::runJson($file);
        self::assertSame(255, $exitCode);
        self::assertSame('not-translated', $data['status']);
        self::assertSame([$file, 4], [$data['errors'][0]['file'], $data['errors'][0]['line']]);
        [$exitCode, $output, $error] = self::runPhp($file);
        self::assertSame([255, ''], [$exitCode, $output]);
        self::assertStringContainsString("{$file}:4: \$x is float, which has no finite set of values to try", $error);
    }

    public function testSyntaxErrorsExitWith150(): void
    {
        [$exitCode, $data] = self::runJson($this->writeClass('private int = 0;'));
        self::assertSame(150, $exitCode);
        self::assertSame('syntax-error', $data['status']);
        self::assertSame(4, $data['errors'][0]['line']);
    }

    public function testWritesTheSpecification(): void
    {
        $file = $this->writeClass('private int $a = 0; public function run(): void { $this->a = 1; } #[Invariant] public function ok(): bool { return $this->a < 1; }');
        [$exitCode, $output] = self::runPhp($file, '--write', $this->directory);
        self::assertSame([0, "{$this->directory}/Example.tla\n{$this->directory}/Example.cfg\n"], [$exitCode, $output]);
        // Written again over its own files, and checked by `tla check` with the same result.
        [$exitCode, $data] = self::runJson($file, '--write', $this->directory);
        self::assertSame([0, 'written'], [$exitCode, $data['status']]);
        $stream = fopen('php://memory', 'w+');
        self::assertNotFalse($stream);
        self::assertSame(12, (new Application($stream, $stream))->run(['check', "{$this->directory}/Example.tla"]));
    }

    public function testDoesNotOverwriteFilesItDidNotWrite(): void
    {
        $file = $this->writeClass('private int $a = 0;');
        file_put_contents("{$this->directory}/Example.cfg", 'mine');
        [$exitCode, , $error] = self::runPhp($file, '--write', $this->directory);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Example.cfg was not generated by tla php; not overwriting it.', $error);
        self::assertStringEqualsFile("{$this->directory}/Example.cfg", 'mine');
        self::assertFileDoesNotExist("{$this->directory}/Example.tla");
    }

    public function testChoosesAClass(): void
    {
        $file = "{$this->directory}/two.php";
        file_put_contents($file, "<?php\nnamespace N;\nclass A { private int \$a = 0; }\nclass B { private int \$b = 0; }");
        self::assertSame(255, self::runPhp($file)[0]);
        self::assertStringContainsString('No error found in N\B.', self::runPhp($file, '--class', 'B')[1]);
        self::assertStringContainsString('No error found in N\A.', self::runPhp($file, '-class', '\N\A')[1]);
        self::assertStringContainsString('This file does not declare the class C', self::runPhp($file, '--class', 'C')[2]);
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function badArguments(): iterable
    {
        yield 'nothing' => [[], 1, 'Usage: tla php File.php'];
        yield 'two files' => [['a.php', 'b.php'], 1, 'tla php takes one file or directory.'];
        yield 'unknown option' => [['a.php', '--fast'], 1, 'Unknown option `--fast`.'];
        yield 'option without a value' => [['a.php', '--class'], 1, '--class needs a value.'];
        yield 'bad workers' => [['a.php', '--workers', '0'], 1, '--workers needs a number or auto.'];
        yield 'missing file' => [['/nowhere/a.php'], 255, '/nowhere/a.php:1: Cannot read this file'];
        yield 'missing directory' => [[self::FIXTURES . '/Account.php', '--write', '/nowhere'], 1, '/nowhere is not a directory.'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('badArguments')]
    public function testRefusesBadArguments(array $arguments, int $expected, string $message): void
    {
        [$exitCode, $output, $error] = self::runPhp(...$arguments);
        self::assertSame([$expected, ''], [$exitCode, $output]);
        self::assertStringContainsString($message, $error);
    }

    public function testTellsGithubWhereTheProblemIs(): void
    {
        $file = realpath(self::FIXTURES . '/Account.php');
        $summary = (string) tempnam(sys_get_temp_dir(), 'tla-summary-');
        $root = dirname((string) $file);
        putenv("GITHUB_WORKSPACE={$root}");
        putenv("GITHUB_STEP_SUMMARY={$summary}");
        try {
            [$exitCode, $output] = self::runPhp((string) $file, '--github');
            $written = (string) file_get_contents($summary);
            [$refused, $none] = self::runPhp(self::FIXTURES . '/Account.php', '--class', 'Nope', '--github');
        } finally {
            putenv('GITHUB_WORKSPACE');
            putenv('GITHUB_STEP_SUMMARY');
            unlink($summary);
        }
        self::assertSame(12, $exitCode);
        self::assertStringStartsWith('Invariant violated: Account::holdsAreCovered()', $output);
        self::assertStringContainsString("\n::error file=Account.php,line=59,title=TlaPhp\\Tests\\Fixtures\\Php\\Account%3A Invariant violated%3A Account%3A%3AholdsAreCovered()::Invariant violated: Account::holdsAreCovered()%0A", $output);
        // The steps are in the message, and all of it is one line.
        self::assertMatchesRegularExpression('/^::error .*%0A  3\. withdraw\(amount: 1\)  \(line 40\)%0A.*$/m', $output);
        self::assertStringContainsString('<details open><summary>❌ TlaPhp\Tests\Fixtures\Php\Account</summary>', $written);
        self::assertSame(255, $refused);
        self::assertStringContainsString('::error file=Account.php,line=1,', $none);
    }

    public function testTheActionChecksEveryFileWithAnAttribute(): void
    {
        $script = dirname(__DIR__, 2) . '/bin/tla-action';
        $file = $this->writeClass("private int \$n = 0;\npublic function add(): void { \$this->n = min(2, \$this->n + 1); }\n#[\\TlaPhp\\Php\\Attribute\\Invariant] public function isSmall(): bool { return \$this->n < 2; }");
        $directory = dirname($file);
        file_put_contents("{$directory}/Helper.php", '<?php function help() { return 1; }');
        $run = static function (string $paths) use ($script, $directory): array {
            exec('cd ' . escapeshellarg($directory) . ' && GITHUB_STEP_SUMMARY= GITHUB_WORKSPACE=' . escapeshellarg($directory) . ' TLA_PATHS=' . escapeshellarg($paths) . ' TLA_ARGUMENTS="--max-seconds 60" bash ' . escapeshellarg($script) . ' 2>&1', $lines, $exitCode);
            return [$exitCode, implode("\n", $lines)];
        };
        try {
            [$exitCode, $output] = $run(".\n");
            self::assertSame(12, $exitCode, $output);
            self::assertStringContainsString('(exit code 12)', $output);
            self::assertStringNotContainsString('Helper.php', $output);
            self::assertSame([1, '::error title=TLA-PHP::There is no file or directory $(id)'], $run('$(id)'));
        } finally {
            unlink("{$directory}/Helper.php");
        }
    }
}
