<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Objects\ObjectChecker;
use TlaPhp\Php\Run\Objects\ObjectReport;
use TlaPhp\Php\TranslationFailure;
use TlaPhp\Php\Translator;

/** BcMath\Number in scenarios and in checked classes. php-run/numbers.php compares its answers with those of PHP. */
final class NumbersTest extends TestCase
{
    use RunsScenarioCode {
        setUp as private makeDirectory;
    }

    protected function setUp(): void
    {
        $this->makeDirectory();
        if (PHP_VERSION_ID < 80400 && !str_starts_with($this->name(), 'testSaysThat')) {
            self::markTestSkipped('This PHP has no BcMath\Number');
        }
    }

    private function check(string $members, int $maxStates = 1000, string $others = ''): ObjectReport
    {
        file_put_contents("{$this->directory}/Example.php", "<?php\nuse BcMath\\Number;\nuse TlaPhp\\Php\\Attribute\\{Always, Constraint, Invariant, Range, Refines, Symmetric, Values, View};\n{$others}\nfinal class Example {\n{$members}\n}\n");
        return (new ObjectChecker("{$this->directory}/Example.php", 'Example', false, $maxStates, 'a test'))->run();
    }

    /** @return list<string> */
    private static function calls(ObjectReport $report): array
    {
        return array_map(static fn (array $step) => trim("{$step['code']} {$step['result']}"), $report->steps);
    }

    public function testKeepsNumbersInTheStatesOfAClass(): void
    {
        $report = $this->check(<<<'PHP'
            private Number $balance;
            /** @var list<Number> */
            private array $paid = [];
            public function __construct(private readonly Number $limit = new Number('0.30')) { $this->balance = new Number(0); }
            public function add(#[Values('0.10', 1)] Number $amount): void
            {
                if ($this->balance + $amount > $this->limit) { throw new DomainException("Over {$this->limit}"); }
                $this->balance += $amount;
                $this->paid[] = $amount;
            }
            #[Invariant] public function isTheSum(): bool { return $this->balance == array_reduce($this->paid, fn (Number $sum, Number $one) => $sum + $one, new Number(0)); }
            #[Invariant] public function isNeverFull(): bool { return $this->balance < $this->limit; }
            PHP);
        self::assertSame(12, $report->exitCode, $report->toText());
        // With floats it would never be equal: 0.1 + 0.1 + 0.1 is more than 0.3.
        self::assertSame(["new Example(limit: Number('0.30'))", "add(amount: Number('0.10'))", "add(amount: Number('0.10'))", "add(amount: Number('0.10'))"], self::calls($report));
        self::assertSame("Number('0.30')", $report->steps[3]['state']['balance'][0]);
        self::assertStringContainsString("Number('0.30')", (string) json_encode($report->toArray()));
        self::assertStringContainsString('$limit of Example::__construct() only has its default value', $report->toText());
    }

    /** They are equal for `==`, and a program can tell them apart: were their states taken for one, the second would never be looked at. */
    public function testEqualNumbersWithOtherScalesAreOtherStates(): void
    {
        $report = $this->check(<<<'PHP'
            private Number $price;
            public function __construct() { $this->price = new Number(0); }
            public function set(#[Values('1.0', '1.00')] Number $price): void { $this->price = $price; }
            #[Invariant] public function isShort(): bool { return strlen((string) $this->price) < 4; }
            PHP);
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame(['new Example()', "set(amount: Number('1.00'))"], array_map(static fn (string $call) => str_replace('price:', 'amount:', $call), self::calls($report)));

        // What makes them differ may come much later.
        $report = $this->check(<<<'PHP'
            private Number $price;
            private int $step = 0;
            public function __construct() { $this->price = new Number(0); }
            public function set(#[Values('1.0', '1.00', '01.0')] Number $price): void { if ($this->step === 0) { $this->price = $price; $this->step = 1; } }
            public function split(): void { if ($this->step === 1) { $this->price /= 3; $this->step = 2; } }
            #[Invariant] public function hasFewDigits(): bool { return $this->price->scale < 12; }
            PHP);
        self::assertSame(12, $report->exitCode, $report->toText());
        self::assertSame("Number('0.333333333333')", $report->steps[2]['state']['price'][0]);
        $report = $this->check('private ?Number $price = null; public function set(#[Values("1.0", "1.00", "01.0", "1.0")] Number $price): void { $this->price = $price; } #[Invariant] public function isOne(): bool { return $this->price === null || $this->price == 1; }');
        self::assertSame([0, 3], [$report->exitCode, $report->distinct], $report->toText());
    }

    public function testOtherChecksSeeNumbers(): void
    {
        $report = $this->check(<<<'PHP'
            private Number $total;
            public function __construct() { $this->total = new Number('10.00'); }
            public function pay(#[Values('2.50', '-2.50')] Number $amount): void { $this->total -= $amount; }
            #[Constraint] public function isNear(): bool { return $this->total > 0 && $this->total < 20; }
            #[Always] public function neverGrows(self $before): bool { return $this->total <= $before->total; }
            PHP);
        self::assertSame(13, $report->exitCode, $report->toText());
        self::assertSame(['new Example()', "pay(amount: Number('-2.50'))"], self::calls($report));

        // The view leaves out the scale, as its author asks.
        $view = 'private Number $rate; public function __construct() { $this->rate = new Number(1); } public function set(#[Values("1", "1.0", "1.00", "2")] Number $rate): void { $this->rate = $rate; } #[View] public function amount(): string { return bcadd((string) $this->rate, "0", 4); } #[Invariant] public function isLow(): bool { return $this->rate < 3; }';
        $report = $this->check($view);
        self::assertSame([0, 2], [$report->exitCode, $report->distinct], $report->toText());
    }

    public function testNeedsValuesThatAreExact(): void
    {
        foreach ([
            ['public function set(Number $to): void { $this->to = $to; }', 'Use #[Values(...)]'],
            ['public function set(#[Values(0.1)] Number $to): void { $this->to = $to; }', "A number of BcMath is not made of the float 0.1, which is not exact: write it as a text, such as '0.10'"],
            ['public function set(#[Values("1e3")] ?Number $to): void { $this->to = $to; }', "'1e3' is no number of BcMath"],
        ] as [$method, $message]) {
            try {
                $this->check("private ?Number \$to = null; {$method} #[Invariant] public function isAny(): bool { return true; }");
                self::fail($method);
            } catch (TranslationFailure|PhpSourceError $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        $report = $this->check('private ?Number $to = null; public function set(#[Range(1, 3)] ?Number $to, #[Values(new Number("0.5"))] Number $by): void { $this->to = $to?->mul($by); } #[Invariant] public function isLow(): bool { return $this->to < "1.5"; }');
        self::assertSame(["new Example()", "set(to: Number('3'), by: Number('0.5'))"], self::calls($report));
    }

    /** It would have to round, so the code runs itself. */
    public function testIsNeverTranslated(): void
    {
        file_put_contents("{$this->directory}/Account.php", '<?php use BcMath\Number; use TlaPhp\Php\Attribute\Invariant; final class Account { private Number $balance; public function __construct() { $this->balance = new Number("0.1"); } public function twice(): void { $this->balance *= 1; } #[Invariant] public function isLow(): bool { return $this->balance < 1; } }');
        try {
            Translator::translate("{$this->directory}/Account.php", null);
            self::fail('It was translated');
        } catch (TranslationFailure $failure) {
            self::assertStringContainsString('The type BcMath\Number of property $balance is not translated: a translation has whole numbers only, and never rounds', $failure->getMessage());
        }
    }

    public function testASpecificationHasNoSuchValue(): void
    {
        file_put_contents("{$this->directory}/Bank.tla", "---- MODULE Bank ----\nEXTENDS Integers\nVARIABLE balance\nInit == balance = 0\nNext == balance' = balance + 1\nSpec == Init /\\ [][Next]_balance\n====\n");
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage("TLA+ has no value for Number('0.50')");
        $this->check('private Number $balance; public function __construct() { $this->balance = new Number("0.50"); } #[Refines("Bank.tla")] public function asBank(): array { return ["balance" => $this->balance]; }');
    }

    private const string RECORDS = '#[Scenario] class S {
        public function setUp(): void { %s }
        #[Process] public function run(%s): void { %s }
        #[AtEnd] public function same(): bool { return Model::recorded("seen") === [%s]; }
    }';

    /** @return iterable<string, array{string, string, string, 3?: string, 4?: string}> set up, code, what it records, other classes, and the parameters */
    public static function provideCode(): iterable
    {
        yield 'what is recorded' => ['', 'Model::record("seen", new Number("1.50") + 1); Model::record("seen", ["a" => new Number("1.0")]);', '"2.50", ["a" => "1.0"]'];
        yield 'values to choose from' => ['', '$n = Model::choose([new Number("1.0"), new Number("1.00")]); Model::record("seen", $n->mul(3) == 3);', 'true'];
        yield 'PDO' => ['Model::table("t", ["price" => "decimal(8, 3)", "note" => "varchar(20)"]);',
            '$pdo = new \PDO("mysql:"); $n = new Number("1.005"); $pdo->prepare("INSERT INTO t (price, note) VALUES (?, ?)")->execute([$n, $n * 2]);
            $q = $pdo->prepare("UPDATE t SET price = price + :by WHERE price = :is"); $q->bindValue("by", new Number("0.1")); $q->bindValue("is", $n); $q->execute(); Model::record("seen", $q->rowCount());
            $row = $pdo->query("SELECT price, note FROM t")->fetch(\PDO::FETCH_NUM); Model::record("seen", $row); Model::record("seen", new Number($row[0]) - $n);', '1, ["1.105", "2.010"], "0.100"'];
        yield 'the query builder of Laravel' => ['Model::table("t", ["price" => "decimal(8, 2)"]);',
            '$t = fn () => \Illuminate\Support\Facades\DB::table("t"); $id = $t()->insertGetId(["price" => new Number("19.99")]); $t()->where("price", new Number("19.99"))->update(["price" => new Number("19.99") * 2]); $t()->where("id", $id)->increment("price", 1);
            Model::record("seen", $t()->value("price")); Model::record("seen", new Number($t()->sum("price")) > "40.97");', '"40.98", true'];
        yield 'Eloquent' => ['Model::table("bills", ["total" => "decimal(8, 2)"]);',
            '$bill = Bill::create(["total" => new Number("7.10")]); $bill->total = $bill->total->add("0.05"); $bill->save(); Model::record("seen", [Bill::find($bill->id)->total::class, Bill::find($bill->id)->total, Bill::where("total", new Number("7.15"))->count()]);', '["BcMath\\\\Number", "7.15", 1]',
            'class AsNumber implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes { public function get($model, string $key, mixed $value, array $attributes): Number { return new Number($value); } public function set($model, string $key, mixed $value, array $attributes): string { return (string) $value; } }
            class Bill extends \Illuminate\Database\Eloquent\Model { public $timestamps = false; protected $guarded = []; protected $casts = ["total" => AsNumber::class]; }'];
        yield 'a decimal of Eloquent, which never becomes a float' => ['Model::table("bills", ["total" => "decimal(18, 3)"]);',
            '$bill = new Bill(); $seen = []; foreach (["12345678901234567890.125", "-1.005", "-0.004", ".5", 1.5, 1.0E+20, "1.5e-2"] as $value) { $bill->total = $value; $seen[] = $bill->total; }
            $bill->total = new Number("123456789012345.005"); $seen[] = $bill->total; $bill->save(); $seen[] = Bill::find($bill->id)->getAttributes()["total"]; $bill->total = new Number("123456789012345.01"); $seen[] = $bill->isDirty(); Model::record("seen", $seen);',
            '["12345678901234567890.13", "-1.01", "0.00", "0.50", "1.50", "100000000000000000000.00", "0.02", "123456789012345.01", "123456789012345.005", false]',
            'class Bill extends \Illuminate\Database\Eloquent\Model { public $timestamps = false; protected $casts = ["total" => "decimal:2"]; }'];
        yield 'Doctrine' => ['\TlaPhp\Php\Rows::add(Bill::class, ["total" => new Number("7.10")]);',
            '$bill = $em->find(Bill::class, 1); $was = $bill->total; $bill->total += "0.05"; $em->flush(); $em->clear();
            $bill = $em->find(Bill::class, 1); $seen = [$was->value, $bill->total->value, $bill->total->scale]; $bill->total = new Number("7.15"); $em->flush();
            Model::record("seen", [...$seen, count($em->getRepository(Bill::class)->findBy(["total" => new Number("7.15")]))]);', '["7.10", "7.15", 2, 1]',
            'use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class Bill { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column(precision: 8, scale: 2)] public Number $total; }', '\Doctrine\ORM\EntityManagerInterface $em'];
        yield 'Doctrine takes no text for one' => ['', 'try { \Doctrine\DBAL\Types\Type::getType("number")->convertToDatabaseValue("1.0", new \Doctrine\DBAL\Platforms\MySQLPlatform()); } catch (\Exception $e) { Model::record("seen", $e->getMessage()); }',
            '"Could not convert PHP value \'1.0\' to type Doctrine\\\\DBAL\\\\Types\\\\NumberType. Expected one of the following types: null, BcMath\\\\Number."'];
        yield 'a cache' => ['', '\Illuminate\Support\Facades\Cache::put("rate", ["now" => new Number("0.10")]); $rate = \Illuminate\Support\Facades\Cache::get("rate")["now"]; Model::record("seen", [$rate instanceof Number, $rate, $rate->scale, $rate + 1]);', '[true, "0.10", 2, "1.10"]'];
        yield 'a cache that can be another number' => ['', '\Illuminate\Support\Facades\Cache::put("rate", new Number("1.0")); \Illuminate\Support\Facades\Cache::put("rate", new Number("1.00")); Model::record("seen", (string) \Illuminate\Support\Facades\Cache::get("rate"));', '"1.00"'];
        yield 'a job' => ['Pay::dispatch(new Number("0.10"));', '', '"0.30"', 'class Pay implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Foundation\Queue\Queueable; public function __construct(public Number $amount) {} public function handle(): void { Model::record("seen", $this->amount * 3); } }'];
        yield 'what setUp() leaves' => ['$this->fee = new Number("0.25"); $this->same = [$this->fee, $this->fee];', '$this->fee += 1; Model::record("seen", [$this->fee, $this->same[0], $this->same[0] === $this->same[1]]);', '["1.25", "0.25", true]'];
    }

    #[DataProvider('provideCode')]
    public function testWorksInScenarios(string $setUp, string $code, string $seen, string $others = '', string $parameters = ''): void
    {
        $scenario = str_replace('class S {', 'class S { private Number $fee; private array $same = [];', self::RECORDS);
        $report = $this->runCode(sprintf($scenario, $setUp, $parameters, $code, $seen), before: "use BcMath\\Number;\n{$others}");
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testShowsNumbersInATrace(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            #[Process] public function run(): void { Model::record("paid", Model::choose([new Number("1.0"), new Number("1.00")])->div(3)); }
            #[AtEnd] public function isShort(): bool { return strlen(Model::recorded("paid")[0]) < 14; }
        }', before: 'use BcMath\Number;');
        self::assertSame('violation', $report->status, $report->toText());
        self::assertStringContainsString('1.00', $report->toText());
        self::assertStringContainsString('0.333333333333', $report->toText());
    }

    /** PHP goes on with 1 after a warning, whatever the number is, and that is no answer to rely on. */
    public function testRefusesACastThatPhpWarnsAbout(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { Model::record("n", (int) new \BcMath\Number("7.5")); } #[AtEnd] public function isAny(): bool { return true; } }');
        self::assertSame('error', $report->status, $report->toText());
        self::assertStringContainsString('PHP only warns here: Object of class BcMath\Number could not be converted to int', $report->toText());
    }

    /** scripts/compare-numbers.php runs random expressions in PHP and in the interpreter. */
    public function testAnswersAsPhpDoes(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/compare-numbers.php') . ' --count=1000 --seed=1 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        self::assertStringContainsString('As in a scenario: 0 differ', implode("\n", $output));
    }

    /** What PHP refuses is not converted without a word, for a float is not exact. */
    public function testAFunctionThatWantsAFloatRefusesThem(): void
    {
        foreach (['round($n, 2)', 'number_format($n, 2)', 'intdiv($n, 1)', '$n + 0.5 . ""'] as $code) {
            $report = $this->runCode("declare(strict_types=1); #[Scenario] class S { #[Process] public function run(): void { \$n = new \\BcMath\\Number('1.50'); {$code}; } #[AtEnd] public function isAny(): bool { return true; } }", before: '');
            self::assertSame('error', $report->status, $code . $report->toText());
            self::assertStringContainsString('TypeError', $report->toText());
        }
    }

    public function testSaysThatAnOlderPhpHasNone(): void
    {
        if (PHP_VERSION_ID >= 80400) {
            self::markTestSkipped('This PHP has BcMath\Number');
        }
        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('BcMath\Number came with PHP 8.4');
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { Model::record("n", new \BcMath\Number(1)); } }');
        throw new \RuntimeException($report->toText());
    }
}
