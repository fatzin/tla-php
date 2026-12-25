<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;
use TlaPhp\Php\ClassChecker;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\MemoryGroup;
use TlaPhp\Php\TranslationFailure;
use TlaPhp\Php\Run\Objects\ObjectChecker;
use TlaPhp\Php\Run\Objects\ObjectReport;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Translator;

/** Classes without an exact translation, which are checked by running their code in the interpreter. */
final class ObjectCheckerTest extends TestCase
{
    private const string SUBSCRIPTION = __DIR__ . '/../fixtures/php-objects/Subscription.php';
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    private function check(string $members, bool $findStuck = false, int $maxStates = 1000, string $others = '', string $class = 'Example'): ObjectReport
    {
        file_put_contents("{$this->directory}/Example.php", "<?php\nuse TlaPhp\\Php\\Attribute\\{Always, Invariant, Constraint, Eventually, Fair, Ignore, Range, Refines, Symmetric, Values, View};\n{$others}\nfinal class Example {\n{$members}\n}\n");
        return (new ObjectChecker("{$this->directory}/Example.php", $class, $findStuck, $maxStates, 'a test'))->run();
    }

    /** @return list<string> */
    private static function calls(ObjectReport $report): array
    {
        return array_map(static fn (array $step) => trim("{$step['code']} {$step['result']}"), $report->steps);
    }

    public function testFindsTheBugInAClassAsApplicationsHaveThem(): void
    {
        $report = (new ObjectChecker(self::SUBSCRIPTION, null, false, 1000, 'a test'))->run();
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame(['new Subscription(gateway: FakeGateway(calls: 0), price: Money(amount: 1))', 'renew()', 'renew()'], self::calls($report));
        self::assertSame('Subscription::activeIsPaid()', $report->violated['name'] ?? null);
        self::assertSame("'Refused 1'", explode(', ', rtrim($report->steps[2]['state']['events'][0], ']'))[1]);
    }

    /** A method can see that an argument was left out, which its default value does not show. */
    public function testLeavesOutArgumentsWhereTheMethodCanSeeIt(): void
    {
        $report = $this->check(<<<'PHP'
            private string $did = '';
            public function add(#[Values(1)] int $to, #[Values(2)] int $by = 2, bool $twice = false): void { $this->did = func_num_args() . ' ' . $to . $by . ($twice ? 'y' : 'n'); }
            #[Invariant] public function wasToldAll(): bool { return $this->did !== '1 12n'; }
            PHP);
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame(['new Example()', 'add(to: 1)'], self::calls($report));

        // Every other way to call it: without the last one, and with all of them.
        $report = $this->check(<<<'PHP'
            private string $did = '';
            public function add(#[Values(1)] int $to, #[Values(2)] int $by = 2, bool $twice = false): void { $this->did = count(func_get_args()) . ' ' . $to . $by . ($twice ? 'y' : 'n'); }
            #[Invariant] public function isKnown(): bool { return in_array($this->did, ['', '1 12n', '2 12n', '3 12n', '3 12y'], true); }
            PHP);
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertStringContainsString('5 distinct states', $report->toText());
        self::assertStringContainsString('Example::add() is called without more arguments than it declares', $report->toText());
    }

    public function testSaysWhenADefaultIsNeverTried(): void
    {
        $code = <<<'PHP'
            private array $did = [];
            public function set(#[Range(1, 3)] int $x = DEFAULT): void { $this->did = [$x]; }
            #[Invariant] public function neverZero(): bool { return $this->did !== [0]; }
            PHP;
        $report = $this->check(str_replace('DEFAULT', '0', $code));
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertStringContainsString('$x of Example::set() always gets one of its values, and its default is none of them', $report->toText());
        self::assertStringNotContainsString('its default is none', $this->check(str_replace('DEFAULT', '2', $code))->toText());
    }

    public function testChecksTemporalPropertiesOnTheStatesItFound(): void
    {
        // Canceled only once it is paid, and active only after the gateway answered.
        $code = str_replace(
            ["        \$this->status = Status::Active;\n        try {", "            \$this->record('paid');", "            \$this->receipt = null;\n", "    public function cancel(): void\n    {\n"],
            ['        try {', "            \$this->status = Status::Active;\n            \$this->record('paid');", '', "    #[Eventually]\n    public function isPaid(): bool\n    {\n        return \$this->receipt !== null;\n    }\n\n    public function cancel(): void\n    {\n        if (\$this->receipt === null) {\n            throw new \\DomainException('Nothing to cancel');\n        }\n"],
            (string) file_get_contents(self::SUBSCRIPTION),
        );
        $file = "{$this->directory}/Subscription.php";
        file_put_contents($file, $code);
        $report = (new ObjectChecker($file, null, false, 1000, 'a test'))->run();
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertCount(3, $report->checked);

        // Without fairness it may never be renewed.
        file_put_contents($file, str_replace("    #[Fair(strong: true)]\n", '', $code));
        $report = (new ObjectChecker($file, null, false, 1000, 'a test'))->run();
        self::assertSame(13, $report->exitCode);
        self::assertSame(1, $report->loopsTo);
        self::assertStringContainsString('no other call is made', $report->toText());
    }

    public function testShowsTheCallThatGoesBack(): void
    {
        $report = $this->check('private bool $on = false; #[Fair] public function turn(): void { $this->on = !$this->on; } #[Eventually(after: "isOn")] public function never(): bool { return false; } public function isOn(): bool { return $this->on; }');
        self::assertSame(13, $report->exitCode);
        self::assertNotNull($report->loopsTo);
        self::assertStringContainsString('back to step', $report->toText());
    }

    public function testWritesTheStatesAsASpecification(): void
    {
        file_put_contents("{$this->directory}/Example.php", "<?php\nuse TlaPhp\\Php\\Attribute\\Invariant;\ntrait T { private float \$a = 0.0; }\nclass Example { use T; public function half(): void { \$this->a = \$this->a === 0.0 ? 0.5 : 1.0; } #[Invariant] public function isSmall(): bool { return \$this->a <= 1.0; } }");
        $stream = fopen('php://memory', 'w+');
        self::assertNotFalse($stream);
        self::assertSame(0, (new Application($stream, $stream))->run(['php', "{$this->directory}/Example.php", '--write', $this->directory]));
        $module = (string) file_get_contents("{$this->directory}/Example.tla");
        self::assertStringContainsString("\\* 2: \$a = 0.5\n", $module);
        self::assertStringContainsString('INVARIANT holds_isSmall', (string) file_get_contents("{$this->directory}/Example.cfg"));
        self::assertSame(0, (new Application($stream, $stream))->run(['check', "{$this->directory}/Example.tla"]));
        file_put_contents("{$this->directory}/Example.tla", str_replace('holds_isSmall == state \in {1, 2, 3}', 'holds_isSmall == state \in {1, 2}', $module));
        self::assertSame(12, (new Application($stream, $stream))->run(['check', "{$this->directory}/Example.tla"]));
    }

    /** @return iterable<string, array{string, bool}> file, and whether the order of keys makes more states than the translation has */
    public static function provideTranslated(): iterable
    {
        foreach (['Account', 'Arithmetic', 'AuditLog', 'Conditions', 'FixedAccount', 'Inventory', 'JobQueue', 'MixedTypes', 'Order', 'Warnings'] as $name) {
            yield $name => [__DIR__ . "/../fixtures/php/{$name}.php", $name === 'Inventory'];
        }
    }

    #[DataProvider('provideTranslated')]
    public function testAgreesWithTheTranslation(string $file, bool $keepsOrder): void
    {
        foreach ((new Program($file))->getClassNames($file) as $class) {
            $expected = (new ClassChecker(Translator::translate($file, $class)))->run();
            $actual = (new ObjectChecker($file, $class, false, 100_000, 'a test'))->run();
            self::assertSame(
                [$expected->status, $expected->result->exitCode, $expected->result->depth, $expected->violated?->label, count($expected->steps), $expected->loopsTo],
                [$actual->status, $actual->exitCode, $actual->depth, $actual->violated['name'] ?? null, count($actual->steps), $actual->loopsTo],
                $actual->toText(),
            );
            if ($keepsOrder) {
                self::assertGreaterThan($expected->result->distinct, $actual->distinct);
            } else {
                self::assertSame($expected->result->distinct, $actual->distinct);
            }
        }
    }

    public function testMakesObjectsWithStaticFactories(): void
    {
        $report = $this->check('private function __construct(private int $n) {} public static function of(#[Range(0, 3)] int $n): self { if ($n === 2) { throw new \DomainException(); } return new self($n); } #[Invariant] public function small(): bool { return $this->n < 3; }');
        self::assertSame(['Example::of(n: 3)'], self::calls($report));
        self::assertSame(3, $report->distinct);
    }

    public function testRefusesACheckWhoseAttributeWasNotImported(): void
    {
        file_put_contents("{$this->directory}/Example.php", "<?php\nnamespace App;\nfinal class Example { private int \$n = 0; public function up(): void { \$this->n = 1; } #[Invariant] public function small(): bool { return \$this->n < 1; } }\n");
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('There is no attribute App\\Invariant: write `use TlaPhp\\Php\\Attribute\\Invariant;`');
        (new ObjectChecker("{$this->directory}/Example.php", null, false, 1000, 'a test'))->run();
    }

    public function testDoesNotCountAWeakMapThatKeepsWhatPhpWouldDrop(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('count() of a WeakMap is not modelled');
        $this->check('private \WeakMap $seen; private ?object $key = null; public function __construct() { $this->seen = new \WeakMap(); } public function use(): void { $this->key = new \stdClass(); $this->seen[$this->key] = 1; } public function drop(): void { $this->key = null; } #[Invariant] public function noLeftovers(): bool { return count($this->seen) === ($this->key === null ? 0 : 1); }');
    }

    public function testCallsAnInvokableObjectAndTellsWhatAnswersToAnyName(): void
    {
        $report = $this->check('private int $n = 0; public function __invoke(): void { if ($this->n < 3) { $this->n++; } } public function __call(string $name, array $arguments): void {} #[Invariant] public function small(): bool { return $this->n < 2; }');
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame(['new Example()', '__invoke()', '__invoke()'], self::calls($report));
        self::assertSame(['Example::__call() answers to names that are not known'], $report->skipped);
    }

    public function testSaysThatAReturnedClosureIsNotCalled(): void
    {
        $report = $this->check('private int $n = 0; public function counter(): \Closure { return function (): void { $this->n++; }; } #[Invariant] public function small(): bool { return $this->n < 1; }');
        self::assertStringContainsString('Example::counter() returns a closure, which is not called', $report->toText());
    }

    public function testKeepsWhatIsSharedAndWhatIsStatic(): void
    {
        $report = $this->check(
            'private array $items; private static int $count = 0; public function __construct() { $one = new Item(); $this->items = [$one, $one]; } public function add(): void { $this->items[0]->n = 1; self::$count = 1; } #[Invariant] public function same(): bool { return $this->items[1]->n === self::$count; }',
            others: 'final class Item { public int $n = 0; }',
        );
        self::assertSame([0, 2], [$report->exitCode, $report->distinct], $report->toText());
    }

    public function testArgumentsAreNewForEachCall(): void
    {
        $report = $this->check(
            'private ?Item $kept = null; public function keep(Item $item): void { $item->n++; $this->kept = $item; } #[Invariant] public function once(): bool { return ($this->kept->n ?? 0) <= 1; }',
            others: 'final class Item { public int $n = 0; }',
        );
        self::assertSame([0, 2], [$report->exitCode, $report->distinct], $report->toText());
    }

    public function testUsesEveryImplementationInTheFile(): void
    {
        $report = $this->check(
            'public float $total = 0.0; public function pay(Rate $rate): void { $this->total = $rate->get(); } #[Invariant] public function low(): bool { return $this->total < 2; }',
            others: 'interface Rate { function get(): float; } final class Low implements Rate { function get(): float { return 1.5; } } final class High implements Rate { function get(): float { return 2.5; } }',
        );
        self::assertSame(['new Example()', 'pay(rate: High())'], self::calls($report));
    }

    public function testReportsWhereEveryCallThrows(): void
    {
        $members = 'private float $n = 0.0; public function add(): void { if ($this->n > 1) { throw new \DomainException(); } $this->n++; } public function get(): float { return $this->n; }';
        self::assertSame(0, $this->check($members)->exitCode);
        $report = $this->check($members, true);
        self::assertSame([11, 'stuck'], [$report->exitCode, $report->status]);
        self::assertCount(3, $report->steps);
    }

    public function testStopsWherePhpOnlyWarns(): void
    {
        $report = $this->check('private array $m = []; public function set(#[Values("a", "b")] string $k): void { $this->m = ["a" => [1.5]]; } public function get(#[Values("a", "b")] string $k): array { return $this->m[$k] ?? $this->m["c"]; }');
        self::assertSame([14, 'error'], [$report->exitCode, $report->status]);
        self::assertSame("get(k: 'a')", $report->failedCall['code'] ?? null);
        self::assertStringContainsString('Undefined array key', (string) $report->problem);
    }

    public function testAnUnfinishedSearchIsNotAPass(): void
    {
        $members = 'private float $n = 0.0; public function add(): void { $this->n++; }';
        self::assertSame([2, 'incomplete'], [$this->check($members, maxStates: 20)->exitCode, $this->check($members, maxStates: 20)->status]);
        $report = $this->check("{$members} #[Constraint] public function few(): bool { return \$this->n < 5; }");
        self::assertSame([0, 5, true], [$report->exitCode, $report->distinct, $report->isBounded]);
    }

    public function testChecksPhpDocTypes(): void
    {
        $report = $this->check('/** @var array<string, int<0, 2>> */ private array $m = []; private float $f = 0.0; public function add(): void { $this->m["a"] = ($this->m["a"] ?? 0) + 1; }');
        self::assertSame(12, $report->exitCode);
        self::assertCount(4, $report->steps);
        self::assertStringContainsString('PHPDoc', (string) $report->problem);
    }

    private const string CHECKOUT = 'private int $charged = 0; private bool $done = false;
        public function __construct(private readonly Gateway $gateway) {}
        public function pay(): void { if ($this->done || !$this->gateway->with("a")->ready()) { return; } $this->charged++; if ($this->gateway->charge(5) === Result::Paid) { $this->done = true; } }
        #[Constraint] public function few(): bool { return $this->charged < 4; }
        #[Invariant] public function once(): bool { return $this->charged <= 1; }';
    private const string GATEWAY = 'enum Result { case Paid; case Refused; } interface Gateway { public function charge(int $cents): Result; public function ready(): bool; /** @return $this */ public function with(string $x); }';

    public function testAnInterfaceAnswersAnythingItsTypesAllow(): void
    {
        $report = $this->check(self::CHECKOUT, others: self::GATEWAY);
        self::assertSame(12, $report->exitCode);
        self::assertSame(['Gateway::ready() returns true', 'Gateway::charge() returns Result::Refused'], $report->steps[1]['call']['choices']);
        self::assertSame('when Gateway::ready() returns true and Gateway::charge() returns Result::Refused', $report->steps[1]['result']);
        self::assertStringContainsString('implements Gateway, so a stand-in was passed', implode("\n", $report->notes));
        // One that always works has no such error.
        $report = $this->check(self::CHECKOUT, others: self::GATEWAY . ' final class Works implements Gateway { public function charge(int $cents): Result { return Result::Paid; } public function ready(): bool { return true; } public function with(string $x) { return $this; } }');
        self::assertSame(0, $report->exitCode);
        self::assertStringNotContainsString('stand-in', implode("\n", $report->notes));
    }

    public function testAnImplementationMayChooseItsAnswers(): void
    {
        $members = 'private array $seen = []; public function __construct(private Names $names) {} public function ask(): void { $this->seen = [$this->names->next(), random_int(1, 2)]; } #[Invariant] public function ok(): bool { return $this->seen !== ["b", 2]; }';
        $interface = 'interface Names { public function next(): string; }';
        $report = $this->check($members, others: "{$interface} final class Some implements Names { public function next(): string { return \\TlaPhp\\Php\\Model::choose(['a', 'b']); } }");
        self::assertSame(12, $report->exitCode);
        self::assertSame(['chooses "b"', 'chooses 2'], $report->steps[1]['call']['choices']);
        // 1 object, and 4 calls from each state until the one that is wrong.
        self::assertSame(5, $report->generated);
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('Names::next() returns string, which has no finite set of values to try. Write a class there that implements it');
        $this->check($members, others: $interface);
    }

    public function testAStandInChecksItsArguments(): void
    {
        $report = $this->check('private float $x = 0.0; public function __construct(private Gateway $gateway) {} public function pay(): void { $this->x = 1.0; $this->gateway->charge("five"); }', others: 'interface Gateway { public function charge(int $cents): void; }');
        self::assertSame(14, $report->exitCode);
        self::assertStringStartsWith('Example::pay() throws TypeError: ', (string) $report->problem);
        self::assertSame('threw TypeError at line 3', $report->failedCall['result'] ?? null);
    }

    public function testReadsTheTypesOfUntypedParametersInPhpDoc(): void
    {
        $report = $this->check('/** @var array */ protected $names = []; /**
            * @param  "a"|"b"|null  $k
            * @param  bool  $on
            * @param  \Kind|null  $kind
            */ public function set($k, $on, $kind) { $this->names = [$k, $on, $kind]; } #[Invariant] public function ok(): bool { return $this->names !== ["b", true, Kind::B]; }', others: 'enum Kind { case A; case B; }');
        self::assertSame(12, $report->exitCode);
        self::assertSame(1 + 18, $this->check('/** @var array */ protected $names = []; /**
            * @param  "a"|"b"|null  $k
            * @param  bool  $on
            * @param  Kind|null  $kind
            */ public function set($k, $on, $kind) { $this->names = [$k, $on, $kind]; }', others: 'enum Kind { case A; case B; }')->distinct);
    }

    public function testLeavesOutAMethodThatPlainlyChangesNothing(): void
    {
        $members = 'private float $n = 0.0; private ?Item $item = null; public function turn(): void { $this->n = 1.0; $this->item = new Item(); }';
        $others = 'final class Item { public int $n = 0; public function add(): int { return ++$this->n; } }';
        $report = $this->check("{$members} public function isAt(float \$x): bool { \$same = \$this->n === \$x; return \$same && \$this->get() > 0; } private function get(): float { return \$this->n; }", others: $others);
        self::assertSame(0, $report->exitCode);
        self::assertStringContainsString('isAt() changes nothing, and was not called for lack of values: $x is float', implode("\n", $report->skipped));
        foreach (['$this->item->add()', '$this->n++', '$this->n = $x', 'next($this->all)'] as $change) {
            try {
                $this->check("{$members} private array \$all = [1, 2]; public function isAt(float \$x): bool { return (bool) ({$change}); }", others: $others);
                self::fail("{$change} was left out");
            } catch (TranslationFailure $failure) {
                self::assertStringContainsString('$x is float', $failure->getMessage());
            }
        }
    }

    public function testASubclassSaysWhatToTry(): void
    {
        $others = 'class Places { protected array $places = []; public function mark(string $place): void { $this->places[$place] = 1; } public function has(string $place): bool { return isset($this->places[$place]); } }';
        $report = $this->check('', others: $others . ' final class Marks extends Places { public function mark(#[Values("a", "b")] string $place): void { parent::mark($place); } #[Invariant] public function one(): bool { return count($this->places) < 2; } }', class: 'Marks');
        self::assertSame(['new Marks()', "mark(place: 'a')", "mark(place: 'b')"], self::calls($report));
        self::assertStringContainsString('has() changes nothing', $report->skipped[0]);
    }

    public function testSaysWhatGrowsWhenItDoesNotFinish(): void
    {
        $report = $this->check('private float $n = 0.0; private int $m = 0; public function add(): void { $this->n++; $this->m = 1 - $this->m; }', maxStates: 50);
        self::assertSame(2, $report->exitCode);
        self::assertStringEndsWith('$n grows with every call', (string) $report->problem);
    }

    public function testFindsTheOtherPackagesOfARepository(): void
    {
        mkdir("{$this->directory}/src/One", recursive: true);
        mkdir("{$this->directory}/src/Two");
        file_put_contents("{$this->directory}/composer.json", '{"autoload": {"psr-4": {"Big\\\\": "src/"}}}');
        file_put_contents("{$this->directory}/src/One/composer.json", '{"autoload": {"psr-4": {"Big\\\\One\\\\": ""}}}');
        file_put_contents("{$this->directory}/src/Two/Counts.php", '<?php namespace Big\Two; trait Counts { private float $n = 0.0; public function add(): void { $this->n = 1.0; } }');
        file_put_contents("{$this->directory}/src/One/Example.php", '<?php namespace Big\One; class Example { use \Big\Two\Counts; }');
        self::assertSame(2, (new ObjectChecker("{$this->directory}/src/One/Example.php", null, false, 100, 'test'))->run()->distinct);
    }

    public function testKeepsReferencesBetweenProperties(): void
    {
        $members = 'private array $a = []; private array $b = []; public function link(): void { $this->b = &$this->a; } public function add(): void { $this->a[] = 1; }
            #[Constraint] public function small(): bool { return count($this->a) < 3; } #[Invariant] public function ok(): bool { return count($this->b) !== 2; }';
        $report = $this->check($members);
        self::assertSame(['new Example()', 'link()', 'add()', 'add()'], self::calls($report));
        // Without the invariant: $b empty, or equal to $a with $a unlinked, or linked; each with 0 to 2 elements, and 3 outside.
        $report = $this->check(str_replace('count($this->b) !== 2', '$this->b === [] || $this->a === $this->b', $members));
        self::assertSame([0, 6], [$report->exitCode, $report->distinct]);
    }

    public function testRefusesToWriteThroughAReferenceWhatThePropertyCannotHold(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('Writing a value that $b cannot hold through a reference to it is not supported');
        $this->check('private array $b = []; public function link(): void { $b = []; $this->b = &$b; $b = 1; }');
    }

    public function testRefusesAStandInWithStaticMethods(): void
    {
        $this->expectException(TranslationFailure::class);
        $this->expectExceptionMessage('a stand-in cannot answer its static method names()');
        $this->check('private array $n = []; public function add(Names $x): void { $this->n = $x::names(); }', others: 'interface Names { public static function names(): array; }');
    }

    public function testMakesDatesOfTimestamps(): void
    {
        $report = $this->check('private array $n = []; public function add(): void { $this->n = [\DateTimeImmutable::createFromTimestamp(-1.25)->format("Y-m-d H:i:s.v e"), \DateTime::createFromTimestamp(86400)->format("c")]; }');
        self::assertSame(2, $report->distinct);
        $report = $this->check('private array $n = []; public function add(): void { $this->n = [\DateTimeImmutable::createFromTimestamp(-1.25)->format("Y-m-d H:i:s.v e"), \DateTime::createFromTimestamp(86400)->format("c")]; } #[Invariant] public function ok(): bool { return $this->n === []; }');
        self::assertSame("['1969-12-31 23:59:58.750 +00:00', '1970-01-02T00:00:00+00:00']", $report->steps[1]['state']['n'][0]);
    }

    public function testSaysThatPhpOwnClassIsNotModelled(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('The class PharData of PHP is not modelled');
        $this->check('public function run(): void { new \PharData("x"); }');
    }

    // The code of frameworks

    /** @param array<string, string> $files classes of Symfony by their file, in the project */
    private function checkWith(array $files, string $code): ObjectReport
    {
        file_put_contents("{$this->directory}/composer.json", '{"autoload": {"psr-4": {"Symfony\\\\": "symfony/"}}}');
        foreach ($files as $file => $source) {
            @mkdir(dirname("{$this->directory}/symfony/{$file}"), recursive: true);
            file_put_contents("{$this->directory}/symfony/{$file}", "<?php\n{$source}");
        }
        file_put_contents("{$this->directory}/Example.php", "<?php\nuse TlaPhp\\Php\\Attribute\\{Invariant, Range, Values};\n{$code}");
        return ObjectChecker::check("{$this->directory}/Example.php", null, false, 1000, 'a test', null, static fn (ObjectChecker $checker) => $checker->run());
    }

    private const array ITEM = ['Contracts/Cache/ItemInterface.php' => 'namespace Symfony\Contracts\Cache; interface ItemInterface { const RESERVED_CHARACTERS = "{}"; }'];

    public function testUsesTheRealCodeWhereAStandInLacksSomething(): void
    {
        $code = 'final class Item implements \Symfony\Contracts\Cache\ItemInterface { public function check(string $key): bool { return strpbrk($key, self::RESERVED_CHARACTERS) === false; } }
            final class Example { private ?bool $last = null; public function run(#[Values("a", "{")] string $key): void { $this->last = (new Item())->check($key); } #[Invariant] public function ok(): bool { return $this->last !== false; } }';
        $report = $this->checkWith(self::ITEM, $code);
        self::assertSame(12, $report->exitCode);
        self::assertStringContainsString('The real code of the framework ran', $report->notes[1]);
        self::assertStringContainsString('the stand-in for Symfony\Contracts\Cache\ItemInterface lacks something', $report->notes[1]);
        // Without it, nothing is known about the constant: it is no error of the code.
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('Item::RESERVED_CHARACTERS is not modelled');
        $this->checkWith(['Contracts/Cache/ItemInterface.php' => 'namespace Other;'], $code);
    }

    public function testUsesTheRealCodeOfWhatAClassIsBuiltOn(): void
    {
        $bag = ['Component/HttpFoundation/HeaderBag.php' => 'namespace Symfony\Component\HttpFoundation; class HeaderBag { protected array $headers = []; public function __construct(array $headers = []) {} public function set(string $key, mixed $value): void { $this->headers[$key] = "real"; } public function count(): int { return count($this->headers); } }'];
        $code = 'final class Example extends \Symfony\Component\HttpFoundation\HeaderBag { public function __construct() { parent::__construct(); } public function one(): void { $this->set("a", 1); } #[Invariant] public function ok(): bool { return $this->headers === []; } }';
        $report = $this->checkWith($bag, $code);
        self::assertSame("['a' => 'real']", $report->steps[1]['state']['headers'][0]);
        self::assertStringContainsString('because Example is built on Symfony\Component\HttpFoundation\HeaderBag', $report->notes[1]);
        self::assertStringContainsString('set(), which is inherited from the framework, for lack of values', $report->skipped[0]);
        // One that cannot run leaves the stand-in, and that is told.
        $bag = str_replace('$this->headers[$key] = "real";', '$this->headers[$key] = (new \PharData("x"))->getPath();', $bag);
        $code = str_replace('$this->headers === []', 'true', $code);
        $report = $this->checkWith($bag, $code);
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertStringStartsWith('WARNING: the real code of Symfony\Component\HttpFoundation\HeaderBag was not used, because of HeaderBag.php:2: The class PharData of PHP is not modelled', $report->notes[1]);
    }

    public function testTellsWhichStandInsRan(): void
    {
        $code = 'final class Example { private int $n = 0; public function run(): void { $envelope = new \Symfony\Component\Messenger\Envelope($this); $this->n = count($envelope->all()); } }';
        $note = $this->checkWith([], $code)->notes[1];
        self::assertMatchesRegularExpression('~^Not the code of the framework, but a stand-in in stubs/ of TLA-PHP ran for Symfony\\\\Component\\\\Messenger\\\\Envelope \(symfony\.php:\d+\)\.~', $note);
        $note = $this->checkWith(['Component/Messenger/Envelope.php' => 'namespace Symfony\Component\Messenger; class Envelope {}'], $code)->notes[1];
        self::assertStringContainsString('; the real one is in the project)', $note);
    }

    public function testKeepsWhereNextLeftAnArray(): void
    {
        $report = $this->check('private array $items = ["a", "b"]; private mixed $at = "a"; public function next(): void { next($this->items); $this->at = current($this->items); } public function rewind(): void { $this->at = reset($this->items); } public function last(): string { return end($this->items); } #[Invariant] public function ok(): bool { return $this->at !== false && end($this->items) === "b"; }');
        self::assertSame(['next()', 'next()'], array_slice(array_column($report->steps, 'code'), 1), $report->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideLostReferences(): iterable
    {
        yield 'call_user_func()' => ['$x = [2, 1]; call_user_func("sort", $x);', 'sort(): Argument #1 ($array) must be passed by reference, value given'];
        yield 'a callback' => ['array_map(function (&$x) { $x = 1; }, [2]);', 'Argument #1 ($x) must be passed by reference, value given'];
        yield 'the result of a call' => ['$x = array_pop(array_values([1]));', 'Only variables should be passed by reference'];
        yield 'a generator' => ['$f = function (&$x) {}; $f(...(function () { yield 1; })());', 'Cannot pass by-reference argument 1 of Example::{closure}() by unpacking a Traversable'];
    }

    #[DataProvider('provideLostReferences')]
    public function testStopsWherePhpWarnsThatAReferenceIsLost(string $body, string $message): void
    {
        $report = $this->check("public function run(): void { {$body} }");
        self::assertSame(14, $report->exitCode);
        self::assertStringContainsString($message, $report->toText());
    }

    public function testAFacadeOrARandomNameDoesNotMakeANewStateEachTime(): void
    {
        $report = $this->check('private int $n = 0; public function run(): void { \Illuminate\Support\Facades\Cache::store("a"); } public function name(): void { uniqid(); app(\ArrayObject::class); }');
        // Before any, with the cache, and with only the application.
        self::assertSame([0, 3], [$report->exitCode, $report->distinct], $report->toText());
    }

    public function testEndsBeforeTheMemoryDoes(): void
    {
        $file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, '<?php final class Grows { private array $items = []; private ?\Closure $none = null; public function add(): void { $this->items[] = 1; } }');
        try {
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/../../bin/tla', 'php', $file, '--memory', '48M'])) . ' 2>&1', $output, $code);
        } finally {
            unlink($file);
        }
        self::assertSame(2, $code, implode("\n", $output));
        self::assertMatchesRegularExpression('/^Not finished: \d+ states filled the memory\. Bound them with #\[Constraint\] or smaller ranges, or raise --memory\. \$items grows with every call$/m', implode("\n", $output));
    }

    /** PHP of some images has no limit. The time is there so that a mistake does not take the memory of the machine. */
    public function testHasALimitWhenPhpHasNone(): void
    {
        $file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, '<?php final class Grows { private array $items = []; private ?\Closure $none = null; public function add(): void { $this->items[] = 1; } }');
        try {
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'memory_limit=-1', __DIR__ . '/../../bin/tla', 'php', $file, '--memory', '48M', '--max-seconds', '10'])) . ' 2>&1', $output, $code);
        } finally {
            unlink($file);
        }
        self::assertSame(2, $code, implode("\n", $output));
        self::assertMatchesRegularExpression('/^Not finished: \d+ states filled the memory\./m', implode("\n", $output));
    }

    /** The kernel kills who takes more than the container has, and then there is no report. */
    public function testKnowsWhatTheContainerMayUse(): void
    {
        $directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir("{$directory}/a/b", recursive: true);
        mkdir("{$directory}/memory/docker/c", recursive: true);
        $read = static function (string $groups) use ($directory): ?int {
            file_put_contents("{$directory}/groups", $groups);
            return MemoryGroup::readLimit("{$directory}/groups", $directory);
        };
        try {
            self::assertNull($read("0::/a/b\n"));
            file_put_contents("{$directory}/a/b/memory.max", "max\n");
            self::assertNull($read("0::/a/b\n"));
            file_put_contents("{$directory}/a/memory.max", "1500\n");
            self::assertSame(1500, $read("0::/a/b\n"));
            file_put_contents("{$directory}/a/b/memory.max", "900\n");
            self::assertSame(900, $read("0::/a/b\n"));
            file_put_contents("{$directory}/memory.max", "700\n");
            self::assertSame(700, $read("0::/\n"));
            // The first version of the groups.
            file_put_contents("{$directory}/memory/docker/c/memory.limit_in_bytes", "600\n");
            self::assertSame(600, $read("5:cpu,cpuacct:/docker/x\n4:memory:/docker/c\n"));
            self::assertNull($read("5:cpu,cpuacct:/docker/x\n"));
            self::assertNull(MemoryGroup::readLimit("{$directory}/none", $directory));
        } finally {
            foreach (['groups', 'memory.max', 'a/memory.max', 'a/b/memory.max', 'memory/docker/c/memory.limit_in_bytes'] as $file) {
                @unlink("{$directory}/{$file}");
            }
            foreach (['a/b', 'a', 'memory/docker/c', 'memory/docker', 'memory', ''] as $inner) {
                rmdir("{$directory}/{$inner}");
            }
        }
    }

    public function testKnowsTheInterfacesOfPhp(): void
    {
        $handler = 'final class Handler implements \SessionHandlerInterface { public function open(string $path, string $name): bool { return true; } public function close(): bool { return true; } public function read(string $id): string|false { return ""; } public function write(string $id, string $data): bool { return true; } public function destroy(string $id): bool { return true; } public function gc(int $max_lifetime): int|false { return 0; } }';
        self::assertSame(0, $this->check('private int $n = 0; public function __construct(private Handler $handler) {} public function run(): void { $this->n = (int) $this->handler->write("a", "b"); }', others: $handler)->exitCode);
        foreach (['\PharData' => 'Handler needs PharData of PHP, which is not modelled', 'Missing' => 'Handler needs Missing, which was not found'] as $parent => $message) {
            try {
                $this->check('public function __construct(private Handler $handler) {} public function run(): void {}', others: "final class Handler extends {$parent} {}");
                self::fail('It was accepted');
            } catch (PhpSourceError $error) {
                // Only a scenario has #[Bind].
                self::assertSame($message, substr($error->getMessage(), -strlen($message)));
            } catch (TranslationFailure $failure) {
                self::assertCount(1, $failure->errors);
                self::assertSame($message, substr($failure->errors[0]->getMessage(), -strlen($message)));
            }
        }
    }

    public function testSerializesPlainValues(): void
    {
        $report = $this->check('private mixed $kept = null; public function put(#[Values(1, "a;b", null, 1.5, ["x" => [1, true]])] mixed $value): void { $text = serialize($value); $this->kept = unserialize($text) === $value ? $text : "wrong"; } public function moment(): void { $this->kept = \Carbon\Carbon::createFromTimestamp(1700000000)->getPreciseTimestamp(3); } #[Invariant] public function ok(): bool { return in_array($this->kept, [null, "i:1;", "s:3:\"a;b\";", "N;", "d:1.5;", "a:1:{s:1:\"x\";a:2:{i:0;i:1;i:1;b:1;}}", 1700000000000.0], true); }');
        self::assertSame([0, 7], [$report->exitCode, $report->distinct], $report->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideRefused(): iterable
    {
        yield 'a parameter without values' => ['private int $n = 0; public function run(float $x): void { $this->n++; }', '$x is float'];
        yield 'an object without a shape' => ['private int $n = 0; public function run(\stdClass $x): void { $this->n = $x->n; }', '$x is stdClass'];
        yield 'a database' => ['public function run(\PDO $db): void { $db->query("SELECT 1"); }', 'needs a scenario'];
        yield 'an interface nobody implements' => ['private int $n = 0; public function run(\Countable $c): void { $this->n = count($c); }', 'implements Countable'];
        yield 'input' => ['public function run(): void { file_get_contents("a"); }', 'file_get_contents'];
        yield 'a wide random number' => ['public function run(): int { return random_int(0, 500); }', 'too many results'];
        yield 'an invariant that depends on a choice' => ['private int $n = 0; public function run(): void {} #[Invariant] public function ok(): bool { return random_int(0, 1) === 0; }', 'cannot depend on a choice'];
        yield 'an invariant that changes the object' => ['private int $n = 0; public function run(): void {} #[Invariant] public function ok(): bool { $this->n++; return true; }', 'changes the object'];
        yield 'a write to a returned reference' => ['private array $a = []; private function &all(): array { return $this->a; } public function run(): void { $this->all()[] = 1; }', 'returns by reference is not supported'];
        yield 'an invariant with parameters without values' => ['#[Invariant] public function ok(int $x): bool { return true; }', 'no finite set of values'];
        yield 'a constraint with parameters' => ['#[Constraint] public function ok(bool $x): bool { return true; }', 'cannot have parameters'];
        yield 'a file outside of the project that is no PHP' => ['private mixed $x = null; public function run(): void { $this->x = include "/etc/passwd"; }', 'it is outside of the project'];
    }

    public function testRefusesAnArgumentMadeInSeveralWays(): void
    {
        $this->expectException(TranslationFailure::class);
        $this->expectExceptionMessage('or passed to a call, cannot depend on a choice');
        $this->check('private int $n = 0; public function take(Dice $dice): void { $this->n = $dice->n; }', others: 'final class Dice { public int $n; public function __construct() { $this->n = random_int(1, 6); } }');
    }

    #[DataProvider('provideRefused')]
    public function testRefuses(string $members, string $message): void
    {
        try {
            $this->check($members);
        } catch (PhpSourceError|TranslationFailure $failure) {
            $error = $failure instanceof TranslationFailure ? $failure->errors[0] : $failure;
            self::assertStringContainsString($message, $error->getMessage());
            self::assertSame([5, 255], [$error->phpLine, $error->getExitCode()]);
            return;
        }
        self::fail('It was accepted');
    }

    private const string COUNTER = <<<'PHP'
        private int $count = 0;
        private ?\ArrayObject $other = null;
        public function step(#[Range(1, 2)] int $by): void { if ($this->count < 4) { $this->count += $by; } }
        public function reset(): void { if ($this->count === 5) { $this->count = 0; } }
        #[Always] public function neverDecreases(self $before): bool { return $this->count >= $before->count; }
        PHP;

    public function testARuleAboutStepsSeesTheObjectBeforeAndAfter(): void
    {
        $report = $this->check(self::COUNTER);
        self::assertSame(13, $report->exitCode, $report->toText());
        self::assertSame('Broken by the last step: Example::neverDecreases()', $report->problem);
        self::assertSame(['new Example()', 'step(by: 1)', 'step(by: 2)', 'step(by: 2)', 'reset()'], self::calls($report));
        self::assertSame('0', $report->steps[4]['state']['count'][0]);

        $report = $this->check(str_replace('=== 5', '=== 9', self::COUNTER));
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertSame(['Example::neverDecreases()'], array_column($report->checked, 'name'));
    }

    public function testTheTranslationSaysTheSameOfSteps(): void
    {
        $class = str_replace("private ?\\ArrayObject \$other = null;\n", '', self::COUNTER);
        foreach (['=== 5' => [13, 5], '=== 9' => [0, 0]] as $when => [$exitCode, $steps]) {
            file_put_contents("{$this->directory}/Example.php", "<?php\nuse TlaPhp\\Php\\Attribute\\{Always, Range};\nfinal class Example {\n" . str_replace('=== 5', $when, $class) . "\n}\n");
            $report = (new ClassChecker(Translator::translate("{$this->directory}/Example.php")))->run();
            self::assertSame($exitCode, $report->result->exitCode, $report->toText());
            self::assertCount($steps, $report->steps);
        }
    }

    public function testARuleAboutStepsNeedsTheObjectBefore(): void
    {
        $this->expectExceptionMessage('needs one parameter: the object before the step');
        $this->check(str_replace('self $before', '', self::COUNTER));
    }

    public function testARuleAboutStepsIsAskedOfStepsBetweenStatesWithTheSameView(): void
    {
        $report = $this->check(<<<'PHP'
            private int $count = 2;
            private array $log = [];
            public function lower(): void { $this->count = max(0, $this->count - 1); }
            #[View] public function nothing(): int { return 0; }
            #[Always] public function neverDecreases(self $before): bool { return $this->count >= $before->count; }
            PHP);
        self::assertSame(13, $report->exitCode, $report->toText());
    }

    public function testAViewSaysWhatCountsAsAState(): void
    {
        $members = <<<'PHP'
            private array $commits = [];
            public function commit(#[Values('a', 'b')] string $author, #[Values('n1', 'n2')] string $nonce): void { if (count($this->commits) < 2) { $this->commits[] = [$author, $nonce]; } }
            #[View] public function authors(): array { return array_column($this->commits, 0); }
            #[Invariant] public function isBounded(): bool { return count($this->commits) <= 2; }
            PHP;
        self::assertSame(7, $this->check($members)->distinct);
        self::assertSame(21, $this->check(str_replace(['#[View] ', 'function authors(): array {'], ['', 'function authors(): array { static $calls;'], $members))->distinct);
        self::assertStringContainsString('only the first was looked at, because of #[View]', $this->check($members)->toText());
        // The invariant still sees all of the object.
        self::assertSame(12, $this->check(str_replace('<= 2; }', '< 2; }', $members))->exitCode);
    }

    private const string STORE = <<<'PHP'
        private array $active = [];
        private ?User $last = null;
        public function activate(User $u): void { $this->active[$u->value] = true; $this->last = $u; }
        #[Invariant] public function isBounded(): bool { return count($this->active) <= 3; }
        PHP;

    public function testCasesThatMayChangePlacesAreLookedAtOnce(): void
    {
        $enum = "enum User: string { case A = 'u1'; case B = 'u2'; case C = 'u3'; }";
        self::assertSame(34, $this->check(self::STORE, others: $enum)->distinct);
        $report = $this->check(self::STORE, others: "#[Symmetric] {$enum}");
        self::assertSame(0, $report->exitCode, $report->toText());
        // None, one of three, two of three and all three: the last one is always active.
        self::assertSame(4, $report->distinct);
        self::assertStringNotContainsString('WARNING', $report->toText());

        $report = $this->check(str_replace('<= 3', '< 3', self::STORE), others: "#[Symmetric] {$enum}");
        self::assertSame(['new Example()', 'activate(u: User::A)', 'activate(u: User::B)', 'activate(u: User::C)'], self::calls($report));
    }

    public function testWarnsWhenACaseIsSingledOut(): void
    {
        $enum = "#[Symmetric] enum User: string { case A = 'u1'; case B = 'u2'; case C = 'u3'; }";
        self::assertStringContainsString("Example.php:8 names 'u3'", $this->check(str_replace('count($this->active) <= 3', '!isset($this->active[\'u3\'])', self::STORE), others: $enum)->toText());
        self::assertStringContainsString('names User::B', $this->check(str_replace('count($this->active) <= 3', '$this->last !== User::B', self::STORE), others: $enum)->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideEnumsThatAreNotSymmetric(): iterable
    {
        yield 'numbers' => ['enum User: int { case A = 1; case B = 2; }', 'needs cases without values, or with words as values'];
        yield 'a value that is the name of another' => ["enum User: string { case A = 'B'; case B = 'A'; }", 'all equal to the names of their cases, or never'];
        yield 'too many' => ['enum User { case A; case B; case C; case D; case E; case F; case G; }', 'is for few cases'];
    }

    #[DataProvider('provideEnumsThatAreNotSymmetric')]
    public function testRefusesSymmetryThatItCannotFollow(string $enum, string $message): void
    {
        $this->expectExceptionMessage($message);
        $this->check(self::STORE, others: "#[Symmetric] {$enum}");
    }

    public function testStatesThatDifferInMoreThanTheCasesStayApart(): void
    {
        // Who asked last matters: the same two users, in the other roles.
        $report = $this->check(<<<'PHP'
            private ?User $first = null;
            private ?User $second = null;
            public function ask(User $u): void { if ($this->first === null) { $this->first = $u; } elseif ($this->second === null) { $this->second = $u; } }
            #[Invariant] public function isTrue(): bool { return true; }
            PHP, others: '#[Symmetric] enum User { case A; case B; case C; }');
        // Nobody; one; twice the same; two different ones.
        self::assertSame(4, $report->distinct, $report->toText());
    }

    public function testATextMadeOfACaseKeepsStatesApart(): void
    {
        // The label tells whether the first user is the last one, which no exchange may hide.
        $report = $this->check(<<<'PHP'
            private ?string $label = null;
            private ?User $last = null;
            public function begin(User $u): void { $this->label ??= "user:{$u->value}"; $this->last ??= $u; }
            public function change(User $u): void { if ($this->label !== null) { $this->last = $u; } }
            #[Invariant] public function isSame(): bool { return $this->last === null || $this->label === "user:{$this->last->value}"; }
            PHP, others: "#[Symmetric] enum User: string { case A = 'u1'; case B = 'u2'; case C = 'u3'; }");
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertStringContainsString("such as 'user:u1' has 'u1' in it", $report->toText());
    }

    private const string LEDGER = <<<'PHP'
        private array $balances = ['a' => 2, 'b' => 2];
        private ?array $pending = null;
        public function begin(#[Values('a', 'b')] string $from, #[Range(1, 2)] int $n): void { if ($this->pending === null && $this->balances[$from] >= $n) { $this->pending = [$from, $n]; } }
        public function commit(): void
        {
            if ($this->pending === null) { return; }
            [$from, $n] = $this->pending;
            $this->balances[$from] -= $n;
            $this->balances[$from === 'a' ? 'b' : 'a'] += $n;
            $this->pending = null;
        }
        #[Refines('Bank.tla')] public function asBank(): array { return ['balances' => $this->balances]; }
        PHP;

    private function writeBank(): void
    {
        file_put_contents("{$this->directory}/Bank.tla", <<<'TLA'
            ---- MODULE Bank ----
            EXTENDS Integers
            CONSTANTS Owners, Start
            VARIABLE balances
            Init == balances = [o \in Owners |-> Start]
            Transfer(f, t, a) == balances[f] >= a /\ f # t /\ balances' = [balances EXCEPT ![f] = @ - a, ![t] = @ + a]
            Next == \E f, t \in Owners, a \in 1..2 : Transfer(f, t, a)
            Spec == Init /\ [][Next]_balances
            FairSpec == Spec /\ WF_balances(Next)
            ====
            TLA);
        file_put_contents("{$this->directory}/Bank.cfg", "CONSTANTS\n  Owners = {\"a\", \"b\"} \\* two\n  Start = 2\nSPECIFICATION Spec\nINVARIANT Unknown\n");
    }

    public function testAClassFollowsASpecification(): void
    {
        $this->writeBank();
        $report = $this->check(self::LEDGER);
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertSame(['#[Refines] of Example::asBank(), Bank!Spec'], array_column($report->checked, 'name'));

        $lost = $this->check(str_replace("\$this->balances[\$from === 'a' ? 'b' : 'a'] += \$n;", '', self::LEDGER));
        self::assertSame(13, $lost->exitCode, $lost->toText());
        self::assertSame("Not allowed by the specification: #[Refines] of Example::asBank(), Bank!Spec", $lost->problem);
        self::assertSame(['new Example()', "begin(from: 'a', n: 1)", 'commit()'], self::calls($lost));

        $start = $this->check(str_replace("['a' => 2,", "['a' => 1,", self::LEDGER));
        self::assertSame(13, $start->exitCode, $start->toText());
        self::assertSame(['new Example()'], self::calls($start));

        // Nobody has to call anything, so what the specification says must happen may not.
        $unfair = $this->check(str_replace("'Bank.tla'", "'Bank.tla', 'FairSpec'", self::LEDGER));
        self::assertSame(13, $unfair->exitCode, $unfair->toText());
        self::assertNotNull($unfair->loopsTo);
    }

    public function testSaysWhatIsWrongWithARefinement(): void
    {
        $this->writeBank();
        foreach (["['balances' => \$this->balances]" => ["['balance' => 1]", 'the array lacks balances'], "'Bank.tla'" => ["'Shop.tla'", 'there is no file'], 'private ?array $pending = null;' => ['private ?array $pending = null; #[View] public function v(): int { return 1; }', '#[View] leaves some out']] as $from => [$to, $message]) {
            try {
                $this->check(str_replace($from, $to, self::LEDGER));
                self::fail("Not refused: {$to}");
            } catch (PhpSourceError $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    private function checkFunctions(string $code): ObjectReport
    {
        file_put_contents("{$this->directory}/cart.php", "<?php\nnamespace App;\nuse TlaPhp\\Php\\Attribute\\{Always, Constraint, Eventually, Fair, Ignore, Invariant, Range, Values};\n{$code}");
        return ObjectChecker::check("{$this->directory}/cart.php", null, false, 200_000, null, null, static fn (ObjectChecker $checker) => $checker->run());
    }

    private const string CART = <<<'PHP'
        $stock = 2;
        $sold = [];
        function buy(#[Values('ann', 'bob')] string $who): bool
        {
            global $stock, $sold;
            if ($stock < 1) { return false; }
            $stock--;
            $sold[] = $who;
            return true;
        }
        function nextId(): int { static $id = 0; return $id = ($id + 1) % 3; }
        #[Invariant] function isNotOversold(): bool { global $stock; return $stock >= 0; }
        PHP;

    public function testFunctionsShareGlobalAndStaticVariables(): void
    {
        $report = $this->checkFunctions(self::CART);
        self::assertSame(0, $report->exitCode, $report->toText());
        // None, one or two sold, to two people: 1 + 2 + 4, for each of three numbers.
        self::assertSame(21, $report->distinct);
        self::assertStringStartsWith('No error found in the functions of cart.php.', $report->toText());

        $withoutRule = str_replace('#[Invariant] function', 'function', self::CART);
        self::assertStringContainsString('the functions of cart.php have nothing to check; mark a boolean function with #[Invariant]', $this->checkFunctions($withoutRule)->toText());

        $report = $this->checkFunctions(str_replace('$stock < 1', '$stock < 0', self::CART));
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame('Invariant violated: App\isNotOversold()', $report->problem);
        self::assertSame('-1', $report->steps[3]['state']['stock'][0]);

        $this->expectExceptionMessage('changes a global or static variable, so checking it would change the result');
        $this->checkFunctions(self::CART . "\n#[Invariant] function isShort(): bool { return nextId() < 9; }");
    }

    public function testAnInvariantMayHaveParameters(): void
    {
        $split = <<<'PHP'
            function split(int $total, int $parts): array { return array_fill(0, $parts, intdiv($total, $parts)); }
            #[Invariant] function losesNothing(#[Range(0, 5)] int $total, #[Range(1, 3)] int $parts): bool { return array_sum(split($total, $parts)) === $total; }
            PHP;
        $report = $this->checkFunctions($split);
        self::assertSame([12, 'Invariant violated: App\losesNothing(1, 2)'], [$report->exitCode, $report->problem]);
        self::assertSame(['App\split(): only called by the other functions, for lack of values'], $report->skipped);
        self::assertSame(0, $this->checkFunctions(str_replace('=== $total', '=== $total - $total % $parts', $split))->exitCode);

        $report = $this->check('private int $n = 0; public function add(): void { $this->n = min(3, $this->n + 1); } #[Invariant] public function isFar(#[Range(4, 5)] int $from): bool { return $from - $this->n > 1; }');
        self::assertSame('Invariant violated: Example::isFar(4)', $report->problem);
        self::assertCount(4, $report->steps);
    }

    public function testFunctionsHaveTheOtherAttributesToo(): void
    {
        $code = <<<'PHP'
            $count = 3;
            #[Fair] function lower(): void { global $count; $count = max(0, $count - 1); }
            #[Eventually] function isEmpty(): bool { global $count; return $count === 0; }
            #[Always] function neverRises(array $before): bool { global $count; return $count <= $before['count']; }
            PHP;
        $report = $this->checkFunctions($code);
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertSame(['App\neverRises()', '#[Eventually] of App\isEmpty()'], array_column($report->checked, 'name'));
        self::assertSame(13, $this->checkFunctions(str_replace('#[Fair] ', '', $code))->exitCode);
        self::assertSame('Broken by the last step: App\neverRises()', $this->checkFunctions(str_replace('max(0, $count - 1)', '($count + 1) % 5', $code))->problem);
    }

    public function testAnErrorInAFunctionIsABug(): void
    {
        $report = $this->checkFunctions('function share(#[Range(0, 2)] int $among): int { return intdiv(6, $among); }');
        self::assertSame(14, $report->exitCode);
        self::assertStringStartsWith('App\share() throws DivisionByZeroError', (string) $report->problem);
    }
}
