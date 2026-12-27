<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/** What is not modelled is an error at its line in the application, and never ignored. */
final class ScenarioLimitsTest extends TestCase
{
    use RunsScenarioCode;

    public function testAnErrorOfPhpIsABugInAJobToo(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p() { intdiv(1, 0); } }');
        self::assertSame(14, $report->exitCode);
        self::assertStringContainsString('DivisionByZeroError', (string) $report->problem);
        // Announced, it is an answer like any exception; but the process never did its work.
        $report = $this->runCode('#[Scenario] class S { /** @throws \DivisionByZeroError */ #[Process] public function p() { intdiv(1, 0); } #[Process] public function q() {} }');
        self::assertSame([0, ['p()']], [$report->exitCode, $report->neverFinished]);
        self::assertStringStartsWith('WARNING: p() threw every time, and never did its work.', $report->toText());
        // Messenger wraps what its handlers throw.
        $handler = 'final class M {} #[\Symfony\Component\Messenger\Attribute\AsMessageHandler] final class H { public function __invoke(M $m): void { %s; } }';
        $scenario = '#[Scenario] class S { #[Process] public function p(\Symfony\Component\Messenger\MessageBusInterface $bus) { $bus->dispatch(new M()); } }';
        self::assertSame(14, $this->runCode($scenario, before: sprintf($handler, 'strlen([])'))->exitCode);
        self::assertSame(0, $this->runCode($scenario, before: sprintf($handler, 'throw new \RuntimeException()'))->exitCode);
    }

    public function testSaysThatNothingChanged(): void
    {
        $code = '#[Scenario] class S { #[Process(times: 2)] public function buy() { if (\Illuminate\Support\Facades\Cache::get("open")) { \Illuminate\Support\Facades\Cache::increment("sold"); } } %s }';
        $report = $this->runCode(sprintf($code, ''));
        self::assertSame([0, true], [$report->exitCode, $report->nothingChanged]);
        self::assertStringStartsWith("WARNING: nothing changed in anything that was tried, so only the state at the start was looked at. Nothing below says that it works.\n", $report->toText());
        // With another that does its work, a note says who did not.
        $report = $this->runCode(sprintf($code, '#[Process] public function other() { \Illuminate\Support\Facades\Cache::put("a", 1); }'));
        self::assertSame([0, false], [$report->exitCode, $report->nothingChanged]);
        self::assertStringContainsString('buy() changed nothing, in any order. ', $report->toText());
        self::assertStringNotContainsString('other() changed nothing', $report->toText());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function provideDumps(): iterable
    {
        yield 'mysqldump --no-data --routines --triggers' => ['mysql', '23000', ['The TRIGGER t ', 'The VIEW rich ', 'The FUNCTION f ', 'The PROCEDURE p ', 'The generated column orders.tax ']];
        yield 'pg_dump -s' => ['postgres', '23505', ['The TRIGGER t ', 'The VIEW rich ', 'The FUNCTION touch ', 'The unique index one_open of orders ']];
    }

    /**
     * What the databases themselves write, for whoever has no migrations that run.
     *
     * @param list<string> $notes
     */
    #[DataProvider('provideDumps')]
    public function testReadsTheDumpsOfTheDatabases(string $database, string $state, array $notes): void
    {
        copy(__DIR__ . "/../fixtures/dumps/{$database}.sql", "{$this->directory}/schema.sql");
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(): void {
                Model::schema("schema.sql");
                $user = \TlaPhp\Php\Rows::add("users");
                foreach ([[$user, 1], [$user, 1], [99, 1]] as [$of, $number]) {
                    try { Model::insert("orders", ["user_id" => $of, "number" => $number, "total" => 1]); Model::record("seen", "ok"); } catch (\Throwable $e) { Model::record("seen", $e->sqlState); }
                }
            }
            #[Process] public function p(): void {}
            #[AtEnd] public function same(): bool { return Model::recorded("seen") === ["ok", "' . $state . '", "' . ($database === 'mysql' ? '23000' : '23503') . '"] && Model::rows("users")[0]["role"] === "user"; }
        }', ['database' => $database]);
        self::assertSame('ok', $report->status, $report->toText());
        foreach ($notes as $note) {
            self::assertStringContainsString($note, implode("\n", $report->notes));
        }
    }

    /** The tables of the other migrations are there, and the report says that something may be missing. */
    public function testAMigrationThatFailsLeavesTheOthers(): void
    {
        $migration = '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { %s } };';
        $this->addFile('database/migrations/2026_01_01_000000_a.php', sprintf($migration, 'throw new \RuntimeException("needs the old server");'));
        $this->addFile('database/migrations/2026_01_02_000000_b.php', sprintf($migration, '\Illuminate\Support\Facades\Schema::create("items", fn ($t) => $t->id());'));
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(): void { \Illuminate\Support\Facades\DB::table("items")->count(); } }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: needs the old server', implode("\n", $report->notes));
    }

    public function testAProcessThatFinishesInSomeOrderIsNotWarnedAbout(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process(times: 2)] public function p() { Model::step("a"); Model::mayThrow(new \RuntimeException("no")); } }');
        self::assertSame([0, []], [$report->exitCode, $report->neverFinished]);
    }

    public function testSaysWhereEntitiesAreLookedFor(): void
    {
        mkdir("{$this->directory}/other");
        file_put_contents("{$this->directory}/composer.json", '{"autoload": {"psr-4": {"Other\\\\": "other/"}}}');
        file_put_contents("{$this->directory}/other/Thing.php", '<?php namespace Other; use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class Thing { #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null; }');
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('because Other\Thing was not found among the entities: they are looked for in src/ and in the file of the scenario');
        $this->runCode(self::process('$em->persist(new \Other\Thing()); $em->flush();', '\Doctrine\ORM\EntityManagerInterface $em'));
    }

    public function testTheClockOfSymfony(): void
    {
        $report = $this->runCode('#[Scenario] class S { private array $seen = []; #[Process] public function p() { $a = \Symfony\Component\Clock\Clock::get()->now(); \Symfony\Component\Clock\Clock::get()->sleep(5); $b = (new \Symfony\Component\Clock\Clock())->now(); Model::record("t", $b->getTimestamp() - $a->getTimestamp()); Model::record("t", $b::class); } #[AtEnd] public function ok(): bool { return Model::recorded("t") === [5, "Symfony\\\\Component\\\\Clock\\\\DatePoint"]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** A class that stands for an interface that is modelled is used itself, and not the model of the interface. */
    #[DataProvider('getFakes')]
    public function testAFakeForAnInterfaceOfTheFrameworkIsUsed(string $interface, string $body): void
    {
        $report = $this->runCode("#[Scenario] #[\\TlaPhp\\Php\\Attribute\\Bind(\\{$interface}::class, Fake::class)] class S { #[Process] public function p(Needs \$needs, \\{$interface} \$own) { Model::record('is', \$needs->it::class); Model::record('is', \$own::class); } #[AtEnd] public function ok(): bool { return Model::recorded('is') === [Fake::class, Fake::class]; } }", before: "final class Fake implements \\{$interface} { {$body} } final class Needs { public function __construct(public \\{$interface} \$it) {} }");
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function getFakes(): iterable
    {
        yield 'the bus' => ['Symfony\Component\Messenger\MessageBusInterface', 'public function dispatch(object $message, array $stamps = []): \Symfony\Component\Messenger\Envelope { return new \Symfony\Component\Messenger\Envelope($message, $stamps); }'];
        yield 'a clock' => ['Psr\Clock\ClockInterface', 'public function now(): \DateTimeImmutable { return new \DateTimeImmutable("@0"); }'];
        yield 'a log' => ['Psr\Log\LoggerInterface', ''];
    }

    public function testAFakeMayExtendAReadonlyClassAndRemember(): void
    {
        $report = $this->runCode('#[Scenario] #[\TlaPhp\Php\Attribute\Bind(Pay::class, FakePay::class)] class S { #[Process] public function p(Pay $pay) { $pay->go(); Model::record("n", $pay->go()); } #[AtEnd] public function ok(): bool { return Model::recorded("n") === [2]; } }', before: 'final readonly class Pay { public function __construct(private string $key) {} public function go(): int { return 0; } } final class FakePay extends Pay { private int $calls = 0; public function __construct() {} public function go(): int { return ++$this->calls; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testFunctionsForTheEndOfTheProcessRunThen(): void
    {
        $code = '#[Scenario] class S { #[Process] public function p() { register_shutdown_function(function (string $x) { Model::record("n", error_get_last() ?? $x); }, "last"); Model::record("n", "first"); %s } #[AtEnd] public function ok(): bool { return Model::recorded("n") === ["first", "last"]; } }';
        foreach (['', 'throw new \RuntimeException("no");'] as $end) {
            $report = $this->runCode(sprintf($code, $end));
            self::assertSame('ok', $report->status, $report->toText());
        }
    }

    public function testAMethodWithoutItsAttributeIsNotMissedInSilence(): void
    {
        $text = $this->runCode('#[Scenario] class S { #[Process] public function p() { $this->helper(); } public function helper(): void {} public function never(): bool { return false; } }')->toText();
        self::assertStringContainsString('never() of the scenario has no attribute, and nobody calls it', $text);
        self::assertStringNotContainsString('helper()', $text);
    }

    /** One process that runs the statement in line 7. */
    private static function process(string $statement, string $parameters = ''): string
    {
        return "#[Scenario] class S { #[Process] public function p({$parameters}) {\n{$statement}\n} }";
    }

    /** @return iterable<string, array{string, string, string}> parameters, the statement, part of the message */
    public static function provideUnsupported(): iterable
    {
        yield 'a method the Laravel adapter does not know' => ['', '\Illuminate\Support\Facades\DB::table("a")->whereFullText("b", "c")->get();', 'whereFullText'];
        yield 'a facade without a stand-in' => ['', '\Illuminate\Support\Facades\Vite::asset("a");', 'Vite'];
        yield 'a method the Doctrine adapter does not know' => ['\Doctrine\ORM\EntityManagerInterface $em', '$em->getProxyFactory();', 'getProxyFactory'];
        yield 'a method of the DBAL' => ['\Doctrine\DBAL\Connection $db', '$db->createSchemaManager();', 'createSchemaManager'];
        yield 'a Symfony class without a stand-in' => ['', '(new \Symfony\Component\Process\Process(["ls"]))->run();', 'Symfony\Component\Process\Process'];
        yield 'a method of CodeIgniter' => ['\CodeIgniter\Database\BaseConnection $db', '$db->table("a")->getCompiledSelect();', 'getCompiledSelect'];
        yield 'one more argument than is modelled' => ['', '(new \Illuminate\Support\Collection([1, 2]))->pop(2);', 'at most'];
        yield 'the same through a facade' => ['', '\Illuminate\Support\Facades\Cache::forget("a", 2);', 'at most'];
        yield 'a method only the stand-in has' => ['', '\Illuminate\Support\Facades\DB::table("a")->toStatement();', 'toStatement'];
        yield 'a script in Redis' => ['\Redis $redis', '$redis->eval("return redis.call(\'get\', KEYS[1])", ["a", "b"], 1);', 'Scripts in Redis'];
        yield 'a class of CakePHP without a stand-in' => ['', 'new \Cake\Http\Client();', 'Cake\Http\Client'];
        yield 'a class of Laminas without a stand-in' => ['', 'new \Laminas\Mail\Message();', 'Laminas\Mail\Message'];
        yield 'a method of Slim' => ['', '\Slim\Factory\AppFactory::create()->getRouteCollector();', 'getRouteCollector'];
        yield 'a method of Yii 2' => ['', '(new \yii\db\Query())->from("a")->batch();', 'batch'];
        yield 'a method of Yii 3' => ['\Yiisoft\Db\Connection\ConnectionInterface $db', '$db->getSchema();', 'getSchema'];
        yield 'a function of PHP that reads the world' => ['', 'file_get_contents("https://example.com");', 'file_get_contents'];
        yield 'an unknown function' => ['', 'some_helper(1);', 'some_helper'];
        yield 'SQL that is not modelled' => ['\PDO $db', '$db->query("SELECT SUM(a) OVER (ORDER BY a ROWS BETWEEN 1 PRECEDING AND CURRENT ROW) FROM b");', ''];
        yield 'shell' => ['', '`ls`;', ''];
    }

    #[DataProvider('provideUnsupported')]
    public function testRefusesWithTheLine(string $parameters, string $statement, string $message): void
    {
        try {
            $report = $this->runCode(self::process($statement, $parameters));
        } catch (PhpSourceError $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertStringEndsWith('/S.php', $error->phpFile);
            self::assertSame(7, $error->phpLine);
            return;
        }
        self::fail('It was accepted: ' . $report->toText());
    }

    public function testMakesTheServicesOfTheConstructorForEachProcess(): void
    {
        $services = 'class Counter { public int $n = 0; public function next(): int { return ++$this->n; } }';
        $report = $this->runCode('#[Scenario] class S {
            private array $kept = [];
            public function __construct(private readonly Counter $counter) {}
            public function setUp(): void { $this->counter->next(); $this->kept = [$this->counter->next()]; }
            #[Process(times: 2)] public function p(): void { Model::record("n", [$this->counter->next(), $this->kept]); }
            #[AtEnd] public function ok(): bool { return Model::recorded("n") === [[1, [2]], [1, [2]]]; }
        }', before: $services);
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testRefusesAServiceKeptFromTheSetUp(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('setUp() keeps a service in $counter, but each process has its own services');
        $this->runCode('#[Scenario] class S { private $counter; public function setUp(Counter $counter): void { $this->counter = $counter; } #[Process] public function p(): void { $this->counter->n = 1; } }', before: 'class Counter { public int $n = 0; }');
    }

    public function testAClassOfTheScenarioStandsForOneThatIsNotInstalled(): void
    {
        $report = $this->runCode('#[Scenario, Bind(\Stripe\StripeClient::class, FakeStripe::class)] class S { #[Process] public function p(Checkout $checkout): void { Model::record("id", $checkout->pay()); } #[AtEnd] public function ok(): bool { return Model::recorded("id") === ["ch_1"]; } }', before: 'class FakeStripe { public function charge(): string { return "ch_1"; } }
            class Checkout { public function __construct(private \Stripe\StripeClient $stripe) {} public function pay(): string { return $this->stripe->charge(); } }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('FakeStripe stands for Stripe\StripeClient, as #[Bind] says', $report->toText());
    }

    /** @return iterable<string, array{list<string>, ?string}> the files of the project, and what App can do there */
    public static function provideProjects(): iterable
    {
        yield 'Symfony' => [['config/bundles.php', 'vendor/symfony/http-kernel/composer.json'], '$app->service(...), $app->command(...) or $app->post(...)'];
        yield 'Laravel' => [['bootstrap/app.php', 'vendor/laravel/framework/composer.json'], '$app->service(...), $app->command(...) or $app->post(...)'];
        yield 'another framework' => [['public/index.php', 'vendor/autoload.php'], '$app->post(...) or $app->command(...)'];
        yield 'a package' => [['vendor/autoload.php', 'vendor/symfony/http-kernel/composer.json'], null];
        yield 'no packages' => [['config/bundles.php'], null];
    }

    /** @param list<string> $files */
    #[DataProvider('provideProjects')]
    public function testSaysThatTheRealCodeCanRunInstead(array $files, ?string $calls): void
    {
        foreach ($files as $file) {
            $this->addFile($file, str_ends_with($file, '.json') ? '{}' : '<?php');
        }
        $entity = 'use Doctrine\ORM\Mapping as ORM; #[ORM\Entity, ORM\InheritanceType("JOINED")] class Doc { #[ORM\Id, ORM\Column] public int $id = 1; }';
        $services = 'class Sender { public function __construct(private string $url) {} } interface Mailer {}';
        foreach (['#[InheritanceType] of App\Doc is not modelled' => 'Doctrine\ORM\EntityManagerInterface $em', 'Nothing says what $url of App\Sender is' => 'Sender $sender', 'App\Mailer is an interface' => 'Mailer $mailer'] as $message => $parameter) {
            try {
                $this->runCode("#[Scenario] class S { #[Process] public function p({$parameter}): void { isset(\$em) ? \$em->find(Doc::class, 1) : null; } }", before: $parameter === 'Sender $sender' || $parameter === 'Mailer $mailer' ? $services : $entity);
                self::fail('It was accepted');
            } catch (PhpSourceError $error) {
                self::assertStringContainsString($message, $error->getMessage());
                $calls === null ? self::assertStringNotContainsString('$app', $error->getMessage()) : self::assertStringContainsString("take `App \$app` (TlaPhp\\Php\\App) as a parameter, and call {$calls}", $error->getMessage());
            }
        }
        // In a scenario that is wrong itself, the real code would change nothing.
        try {
            $this->runCode('#[Scenario] class S { private $sender; public function setUp(Counter $counter): void { $this->sender = $counter; } #[Process] public function p(): void { echo $this->sender->n; } }', before: 'class Counter { public int $n = 0; }');
            self::fail('It was accepted');
        } catch (PhpSourceError $error) {
            self::assertStringNotContainsString('$app', $error->getMessage());
        }
    }

    /** Both classes are in a file that the scenario loads itself, whose name says nothing about the second one. */
    public function testFindsTheClassesOfBindInFilesThatTheScenarioIncludes(): void
    {
        $this->addFile('lib/names.php', '<?php namespace App; interface Named { public function name(): string; } require_once __DIR__ . "/more.php";');
        $this->addFile('lib/more.php', '<?php namespace App; class First implements Named { public function name(): string { return "first"; } } final class Second extends First { public function name(): string { return "second"; } }');
        $this->addFile('other.php', '<?php namespace App; final class Third extends First { public function name(): string { return "third"; } }');
        foreach (['Second' => 'second', 'Third' => 'third'] as $class => $name) {
            $report = $this->runCode("require_once __DIR__ . '/lib/names.php'; require_once dirname(__FILE__) . '/other.php'; #[Scenario, Bind(First::class, {$class}::class)] class S { #[Process] public function p(First \$one): void { Model::record('name', \$one->name()); } #[AtEnd] public function ok(): bool { return Model::recorded('name') === ['{$name}']; } }");
            self::assertSame('ok', $report->status, $report->toText());
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> configuration files, and what the real bundle calls the tables with them */
    public static function provideNamingStrategies(): iterable
    {
        $kept = '{"PhotoFile":["fileName","id","imageSize_pixelWidth","mainAlbum_id"],"photofile_bigalbum":["bigalbum_id","photofile_id"],"BigAlbum":["id","shortTitle"]}';
        $changed = '{"photo_file":["file_name","id","image_size_pixel_width","main_album_id"],"photo_file_big_album":["big_album_id","photo_file_id"],"big_album":["id","short_title"]}';
        $strategy = 'naming_strategy: doctrine.orm.naming_strategy.';
        yield 'none' => [['doctrine.yaml' => "doctrine:\n    orm:\n        auto_mapping: true\n"], $kept];
        yield 'the default' => [['doctrine.yaml' => "doctrine:\n    orm:\n        {$strategy}default\n"], $kept];
        yield 'underscore' => [['doctrine.yaml' => "doctrine:\n    orm:\n        {$strategy}underscore\n"], $changed];
        yield 'that of Flex' => [['doctrine.yaml' => "doctrine:\n    orm:\n        {$strategy}underscore_number_aware\n"], $changed];
        yield 'of a manager' => [['doctrine.yaml' => "doctrine:\n    orm:\n        entity_managers:\n            default:\n                {$strategy}underscore\n"], $changed];
        yield 'in production' => [['doctrine.yaml' => "doctrine:\n    orm:\n        auto_mapping: true\nwhen@prod:\n    doctrine:\n        orm:\n            {$strategy}underscore\n"], $changed];
        yield 'PHP' => [['doctrine.php' => '<?php return static function ($c) { $c->extension("doctrine", ["orm" => ["auto_mapping" => true]]); };'], $kept];
        yield 'no configuration' => [[], $changed];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideNamingStrategies')]
    public function testNamesTablesAndColumnsAsTheBundleOfDoctrineDoes(array $files, string $names): void
    {
        foreach ($files as $file => $text) {
            $this->addFile("config/packages/{$file}", $text);
        }
        $entities = 'use Doctrine\ORM\Mapping as ORM; use Symfony\Component\Messenger\MessageBusInterface;
            #[ORM\Entity] class BigAlbum { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column] public string $shortTitle = "t"; }
            #[ORM\Embeddable] class ImageSize { #[ORM\Column] public int $pixelWidth = 1; }
            #[ORM\Entity] class PhotoFile { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column] public string $fileName = "a"; #[ORM\ManyToOne] public ?BigAlbum $mainAlbum = null;
                #[ORM\ManyToMany(targetEntity: BigAlbum::class)] public $otherAlbums; #[ORM\Embedded] public ImageSize $imageSize;
                public function __construct() { $this->otherAlbums = new \Doctrine\Common\Collections\ArrayCollection(); $this->imageSize = new ImageSize(); } }';
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(\Doctrine\ORM\EntityManagerInterface $em, MessageBusInterface $bus): void {
            $photo = new PhotoFile(); $photo->mainAlbum = new BigAlbum(); $photo->otherAlbums->add($photo->mainAlbum); $em->persist($photo->mainAlbum); $em->persist($photo); $em->flush();
        } #[AtEnd] public function shows(): bool {
            $names = [];
            foreach (["PhotoFile", "photofile_bigalbum", "BigAlbum", "photo_file", "photo_file_big_album", "big_album"] as $table) {
                try { $columns = array_keys(Model::rows($table)[0]); sort($columns); $names[$table] = array_values(array_diff($columns, str_contains($table, "_big") ? ["id"] : [])); } catch (\Throwable) {}
            }
            throw new \LogicException(json_encode($names));
        } }', before: $entities);
        self::assertStringContainsString($names, $report->toText());
    }

    /** Carbon has a class in two files, for two versions of an interface. */
    public function testFindsAClassInEitherOfTwoFilesThatAreIncluded(): void
    {
        $this->addFile('lazy/new.php', '<?php namespace App; if (!class_exists(Lazy::class, false)) { class Lazy { public string $name = "new"; } }');
        $this->addFile('lazy/old.php', '<?php namespace App; if (!class_exists(Lazy::class, false)) { class Lazy { public string $name = "old"; } }');
        $this->addFile('lib.php', '<?php namespace App; $isNew = PHP_VERSION_ID > 80000; require $isNew ? __DIR__ . "/lazy/new.php" : __DIR__ . "/lazy/old.php"; class Real extends Lazy {}');
        $report = $this->runCode("require_once __DIR__ . '/lib.php'; #[Scenario] class S { #[Process] public function p(Real \$one): void { Model::record('name', \$one->name); } #[AtEnd] public function ok(): bool { return Model::recorded('name') === ['new']; } }");
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testSaysWhichClassOfBindIsNotThere(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('#[Bind] gives App\Nobody for App\Counter, and no class with that name was found');
        $this->runCode('#[Scenario, Bind(Counter::class, Nobody::class)] class S { #[Process] public function p(Counter $one): void {} }', before: 'class Counter {}');
    }

    public function testRefusesAnAttributeThatMayChangeTheClass(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('Illuminate\Queue\Attributes\Unheard');
        $this->runCode(self::process('new Job();'), before: '#[\Illuminate\Queue\Attributes\Unheard] class Job {}');
    }

    public function testSaysWhichAttributesItDoesNotRead(): void
    {
        $report = $this->runCode(self::process('new Job();'), before: '#[\Vendor\Uploadable] #[Own] class Job {} #[\Attribute] class Own {}');
        self::assertSame('ok', $report->status);
        self::assertStringContainsString('#[Vendor\Uploadable] is not read', $report->toText());
        self::assertStringNotContainsString('Own]', $report->toText());
        $report = $this->runCode(self::process('new Job();'), before: '#[\Vendor\Uploadable] #[\Vendor\Audited] class Job {}');
        self::assertStringContainsString('#[Vendor\Audited], #[Vendor\Uploadable] are not read: whatever their packages do with them is not in the model.', $report->toText());
    }

    public function testAnAttributeMattersOnlyWhereItIsUsed(): void
    {
        $unused = '#[\Illuminate\Queue\Attributes\Unheard] class Unused {} class Job { #[\Illuminate\Queue\Attributes\Unheard] public function never(): void {} public function run(): void {} }';
        self::assertSame('ok', $this->runCode(self::process('(new Job())->run();'), before: $unused)->status);
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('Illuminate\Queue\Attributes\Unheard');
        $this->runCode(self::process('(new Job())->never();'), before: $unused);
    }

    public function testSaysWhereItsOwnAttributesAre(): void
    {
        foreach (['#[\TlaPhp\Attribute\Scenario] class S {}' => 'There is no attribute TlaPhp\Attribute\Scenario: write `use TlaPhp\Php\Attribute\Scenario;`', '#[Scenario] class S { #[\App\AtEnd] public function p(): void {} }' => 'There is no attribute App\AtEnd: write `use TlaPhp\Php\Attribute\AtEnd;`'] as $code => $message) {
            try {
                $this->runCode($code);
                self::fail('It was accepted');
            } catch (PhpSourceError $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    public function testAServiceThatCannotBeBuiltIsAnErrorForWhoUsesIt(): void
    {
        $classes = 'interface Mailer { public function send(): void; } class Sender { public function __construct(private Mailer $mailer, private string $url) {} public function send(): void {} }
            class Shop { public function __construct(private Mailer $mailer, private Sender $sender) {} public function buy(): void { Model::record("bought", 1); } public function tell(): void { $this->mailer->send(); } public function warn(): void { $this->sender->send(); } }';
        $scenario = static fn (string $call): string => "#[Scenario] class S { #[Process] public function p(Shop \$shop): void { \$shop->{$call}(); } }";
        $report = $this->runCode($scenario('buy'), before: $classes);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('App\Mailer, App\Sender could not be built. Nothing used them: that would be an error.', $report->toText());
        foreach (['tell' => 'App\Mailer is an interface: say what to use for it with #[Bind(App\Mailer::class, ...)]', 'warn' => 'Nothing says what $url of App\Sender is'] as $call => $message) {
            try {
                $this->runCode($scenario($call), before: $classes);
                self::fail('It was accepted');
            } catch (PhpSourceError $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    private const string COUNTER = <<<'PHP'
        #[Scenario(ISOLATION)] class S {
            public function setUp(\PDO $db): void { Model::table('n', ['v' => 'int']); $db->exec('INSERT INTO n (id, v) VALUES (1, 0)'); }
            #[Process(times: 2)] public function add(\PDO $db): void {
                $db->beginTransaction();
                $v = $db->query('SELECT v FROM n WHERE id = 1 LOCK')->fetchColumn();
                $db->exec('UPDATE n SET v = ' . ($v + 1) . ' WHERE id = 1');
                $db->commit();
            }
            #[AtEnd] public function two(\PDO $db): bool { return (int) $db->query('SELECT v FROM n')->fetchColumn() === 2; }
        }
        PHP;

    /** @return iterable<string, array{string, string, list<int|bool>}> the rows an update that changes nothing, one that does, and an upsert of both kinds count */
    public static function provideCounts(): iterable
    {
        $pdo = '$db->exec("UPDATE n SET v = 5 WHERE id = 1"), $db->exec("UPDATE n SET v = 6"), $db->exec("INSERT INTO n (id, v) VALUES (1, 6) ON DUPLICATE KEY UPDATE v = 6"), $db->exec("INSERT INTO n (id, v) VALUES (1, 6) ON DUPLICATE KEY UPDATE v = 7")';
        yield 'PDO' => ['$db = new \PDO("mysql:host=db");', $pdo, [0, 1, 0, 2]];
        yield 'PDO that counts what it finds' => ['$db = new \PDO("mysql:host=db", null, null, [\PDO::MYSQL_ATTR_FOUND_ROWS => true]);', $pdo, [1, 1, 1, 2]];
        yield 'Pdo\Mysql' => ['$db = new \Pdo\Mysql("mysql:host=db", null, null, [\Pdo\Mysql::ATTR_FOUND_ROWS => true]);', $pdo, [1, 1, 1, 2]];
        yield 'one of two connections' => ['$db = new \PDO("mysql:host=db"); $other = new \PDO("mysql:host=db", null, null, [\PDO::MYSQL_ATTR_FOUND_ROWS => true]);', '$other->exec("UPDATE n SET v = 5"), $db->exec("UPDATE n SET v = 5")', [1, 0]];
        yield 'CakePHP' => ['$db = \Cake\Datasource\ConnectionManager::get("default");', '$db->update("n", ["v" => 5])->rowCount(), $db->execute("UPDATE n SET v = 5")->rowCount(), $db->update("n", ["v" => 6])->rowCount()', [0, 0, 1]];
        foreach (['' => [0, 1, 0], '[\PDO::MYSQL_ATTR_FOUND_ROWS => true]' => [1, 1, 1]] as $options => $expected) {
            yield "Yii 2 {$options}" => ['$db = new \yii\db\Connection(["dsn" => "mysql:host=db", "attributes" => ' . ($options ?: '[]') . ']);', '$db->createCommand()->update("n", ["v" => 5])->execute(), $db->createCommand()->update("n", ["v" => 6])->execute(), $db->createCommand("UPDATE n SET v = 6")->execute()', $expected];
            yield "Laminas {$options}" => ['$db = new \Laminas\Db\Adapter\Adapter(["driver" => "Pdo_Mysql", "driver_options" => ' . ($options ?: '[]') . ']); $t = new \Laminas\Db\TableGateway\TableGateway("n", $db);', '$t->update(["v" => 5]), $t->update(["v" => 6]), $db->query("UPDATE n SET v = 6", [])->getAffectedRows()', $expected];
        }
        yield 'Laravel' => ['$t = \Illuminate\Support\Facades\DB::table("n");', '(clone $t)->update(["v" => 5]), (clone $t)->update(["v" => 6]), (clone $t)->upsert([["id" => 1, "v" => 6]], ["id"], ["v"]), (clone $t)->upsert([["id" => 1, "v" => 7], ["id" => 2, "v" => 1]], ["id"], ["v"]), (clone $t)->updateOrInsert(["id" => 1], ["v" => 7])', [0, 1, 0, 3, false]];
    }

    /** @param list<int|bool> $expected */
    #[DataProvider('provideCounts')]
    public function testCountsTheRowsAsTheConnectionDoes(string $connect, string $counts, array $expected): void
    {
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(\PDO $db): void { Model::table("n", ["v" => "int"]); $db->exec("INSERT INTO n (id, v) VALUES (1, 5)"); }
            #[Process] public function run(): void { ' . $connect . ' Model::record("counts", [' . $counts . ']); }
            #[AtEnd] public function same(): bool { return Model::recorded("counts") === [' . var_export($expected, true) . ']; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** @return iterable<string, array{string}> */
    public static function provideOthersInACycle(): iterable
    {
        yield 'two' => ['two'];
        yield 'three' => ['three'];
    }

    /** `one` waits for both others and both wait for it: when it is the victim, either of them may get the row. */
    #[DataProvider('provideOthersInACycle')]
    public function testTheLocksOfAVictimGoToAnyOfTheOthers(string $next): void
    {
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(\PDO $db): void { Model::table("n", ["v" => "int"]); $db->exec("INSERT INTO n (id, v) VALUES (1, 0), (2, 0)"); }
            private function lock(\PDO $db, string $who, string $first, string $second): void {
                $db->beginTransaction();
                $db->query($first);
                try { $db->query($second); } catch (\PDOException) { Model::record("order", "{$who} lost"); return; }
                Model::record("order", $who);
                $db->commit();
            }
            #[Process] public function one(\PDO $db): void { $this->lock($db, "one", "SELECT * FROM n WHERE id = 1 FOR UPDATE", "UPDATE n SET v = 1 WHERE id = 2"); }
            #[Process] public function two(\PDO $db): void { $this->lock($db, "two", "SELECT * FROM n WHERE id = 2 FOR SHARE", "UPDATE n SET v = 2 WHERE id = 1"); }
            #[Process] public function three(\PDO $db): void { $this->lock($db, "three", "SELECT * FROM n WHERE id = 2 FOR SHARE", "UPDATE n SET v = 3 WHERE id = 1"); }
            #[Invariant] public function never(): bool { return array_slice(Model::recorded("order"), 0, 2) !== ["one lost", "' . $next . '"]; }
        }');
        self::assertSame('violation', $report->status, $report->toText());
        $steps = array_slice($report->trace, -2);
        self::assertSame(['one', $next], array_column($steps, 'process'), $report->toText());
        self::assertStringContainsString('deadlock', (string) $steps[0]['result']);
    }

    public function testSaysWhichIsolationWasUsed(): void
    {
        $code = str_replace(['ISOLATION', 'LOCK'], ['', 'FOR UPDATE'], self::COUNTER);
        self::assertStringContainsString('Database: MySQL (nothing in the project names another: --database postgres does), repeatable read (its default; --isolation read-committed tries what many servers are set to).', $this->runCode($code)->toText());
        self::assertStringContainsString('), read committed (--isolation changes it).', $this->runCode($code, ['isolation' => 'read committed'])->toText());
        self::assertStringContainsString('Database: PostgreSQL, read committed (--isolation changes it).', $this->runCode($code, ['database' => 'postgres'])->toText());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideIsolation(): iterable
    {
        yield 'read committed loses an update' => ['read committed', '', 'violation'];
        yield 'repeatable read loses it too, as in MySQL' => ['repeatable read', '', 'violation'];
        yield 'a lock keeps it' => ['read committed', 'FOR UPDATE', 'ok'];
    }

    #[DataProvider('provideIsolation')]
    public function testIsolation(string $isolation, string $lock, string $status): void
    {
        $code = str_replace(['ISOLATION', 'LOCK'], ["isolation: '{$isolation}'", $lock], self::COUNTER);
        self::assertSame($status, $this->runCode($code)->status);
    }

    public function testSerializableNeverLosesAnUpdateInSilence(): void
    {
        // One of the two fails with a deadlock instead.
        $code = str_replace(['ISOLATION', 'LOCK', '=== 2'], ["isolation: 'serializable'", '', '=== 2 - count(Model::recorded("lost"))'], self::COUNTER);
        $code = str_replace(['$db->beginTransaction();', '$db->commit();'], ['try { $db->beginTransaction();', '$db->commit(); } catch (\PDOException $e) { Model::record("lost", $e->getCode()); }'], $code);
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('deadlock', $report->toText());
    }

    private const string JOB = <<<'PHP'
        class Pay implements \Illuminate\Contracts\Queue\ShouldQueue {
            use \Illuminate\Foundation\Queue\Queueable;
            public $tries = 3;
            public function handle(): void { Model::step('charge'); Model::record('charges', 1); Model::step('mark'); }
        }
        #[Scenario] class S {
            #[Process] public function send(): void { Pay::dispatch(); }
            #[Invariant] public function once(): bool { return count(Model::recorded('charges')) <= 1; }
            #[AtEnd] public function done(): bool { return Model::recorded('charges') !== []; }
        }
        PHP;

    public function testAQueueMayDeliverTwiceAndAWorkerMayDie(): void
    {
        self::assertSame('ok', $this->runCode(self::JOB)->status);
        self::assertSame('violation', $this->runCode(self::JOB, ['redeliveries' => 1])->status);
        $crash = $this->runCode(self::JOB, ['crashes' => 1]);
        self::assertSame('violation', $crash->status);
        self::assertStringContainsString('once()', (string) $crash->violated);
    }

    public function testEventually(): void
    {
        $code = <<<'PHP'
            #[Scenario] class S {
                #[Process] public function wait(): void { \Illuminate\Support\Facades\Cache::put('order', 'new'); if (Model::choose([true, false])) { \Illuminate\Support\Facades\Cache::put('order', 'paid'); } }
                #[Eventually] public function isPaid(): bool { return \Illuminate\Support\Facades\Cache::get('order') === 'paid'; }
            }
            PHP;
        $report = $this->runCode($code);
        self::assertSame(13, $report->exitCode, $report->toText());
        self::assertSame(0, $this->runCode(str_replace('[true, false]', '[true]', $code))->exitCode);
    }

    public function testAPhpErrorIsReportedWhereItHappens(): void
    {
        $report = $this->runCode(self::process('intdiv(1, 0);'));
        self::assertSame(14, $report->exitCode);
        self::assertStringContainsString('DivisionByZeroError', $report->toText());
        self::assertStringContainsString('S.php:7', $report->toText());
    }

    public function testASearchThatIsCutShortIsNotAPass(): void
    {
        file_put_contents("{$this->directory}/S.php", "<?php\nuse TlaPhp\\Php\\Attribute\\{Scenario, Process, Invariant};\n#[Scenario] class S { #[Process] public function p() { for (\$i = 0; \$i < 50; \$i++) { \\TlaPhp\\Php\\Model::record('n', \$i); \\TlaPhp\\Php\\Model::step('s'); } } #[Invariant] public function yes(): bool { return true; } }");
        foreach ((new ScenarioRunner("{$this->directory}/S.php", null, [], 10, null))->run() as $report) {
            self::assertInstanceOf(ScenarioReport::class, $report);
            self::assertSame(2, $report->exitCode, $report->toText());
        }
    }

    public function testNeedsAProcess(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->runCode('#[Scenario] class S { #[Invariant] public function yes(): bool { return true; } }');
    }

    /** What other processes wrote is there too, and a file that is gone is not. */
    public function testGlobSeesTheFilesOfAllProcesses(): void
    {
        $this->addFile('reports/given.txt', 'x');
        $this->addFile('reports/given.csv', 'x');
        $seen = 'glob(\TlaPhp\root() . "/reports/*.txt")';
        $code = '#[Scenario] class S { #[Process] public function a(\TlaPhp\Php\App $app) { file_put_contents(\TlaPhp\root() . "/reports/new.txt", "x"); }'
            . ' #[Process] public function b(\TlaPhp\Php\App $app) { Model::record("seen", count(' . $seen . ')); }'
            . ' #[AtEnd] public function ok(): bool { return array_map("basename", ' . $seen . ') === ["given.txt", "new.txt"] && Model::recorded("seen") %s; } }';
        self::assertSame('ok', $this->runCode(sprintf($code, '!== [3]'))->status);
        // Both orders are there.
        self::assertSame(12, $this->runCode(sprintf($code, '=== [2]'))->exitCode);
        self::assertSame(12, $this->runCode(sprintf($code, '=== [1]'))->exitCode);
        $directories = '#[Scenario] class S { #[Process] public function a(\TlaPhp\Php\App $app) { $r = \TlaPhp\root(); mkdir("$r/uploads"); mkdir("$r/uploads/one"); file_put_contents("$r/uploads/one/a.txt", "x"); unlink("$r/uploads/one/a.txt"); file_put_contents("$r/uploads/b.txt", "x");'
            . ' $r .= "/"; $show = fn ($p, $f = 0) => str_replace($r, "", implode(" ", glob($r . $p, $f)));'
            . ' Model::record("seen", [$show("uploads/*"), $show("uploads/*", GLOB_ONLYDIR), $show("uploads/*", GLOB_MARK), $show("uploads/*/*"), $show("uploads/b.txt"), $show("uploads/c.txt"), $show("none/*")]); } #[AtEnd] public function ok(): bool { return Model::recorded("seen")[0] === ["uploads/b.txt uploads/one", "uploads/one", "uploads/b.txt uploads/one/", "", "uploads/b.txt", "", ""]; } }';
        $report = $this->runCode($directories);
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** Of a file that the code itself wrote, and of one that comes with the project. */
    public function testACacheInCodeIsSharedByAllProcesses(): void
    {
        $write = '$r = \TlaPhp\root(); is_dir("$r/data/cache") || mkdir("$r/data/cache", 0777, true); $new = tempnam("$r/data/cache", "new"); file_put_contents($new, "<?php return [1, 2];"); rename($new, "$r/data/cache/report.php"); mkdir("$r/var/cache", 0777, true); file_put_contents("$r/var/cache/count", "3");';
        $read = '$r = \TlaPhp\root(); Model::record("seen", [is_file("$r/data/cache/report.php") ? include "$r/data/cache/report.php" : null, is_file("$r/var/cache/count") ? file_get_contents("$r/var/cache/count") : null, count(glob("$r/data/cache/new*"))]);';
        $report = $this->runCode("#[Scenario] class S { #[Process] public function a(\\TlaPhp\\Php\\App \$app) { {$write} } #[Process] public function b(\\TlaPhp\\Php\\App \$app) { {$read} }"
            . ' #[AtEnd] public function never(): bool { return Model::recorded("seen")[0] !== [[1, 2], "3", 0]; } }');
        self::assertSame('violation', $report->status, $report->toText());
        self::assertStringContainsString('S::never()', $report->toText());
    }

    /** A cache may keep in the time of its file until when it is good, as that of Yii 2 does. */
    public function testFilesHaveATime(): void
    {
        $this->addFile('data/given.txt', 'x');
        $code = '#[Scenario] class S { #[Process] public function a(\TlaPhp\Php\App $app) { $r = \TlaPhp\root(); $now = time(); file_put_contents("$r/data/a", "x"); $seen = [filemtime("$r/data/a") - $now];'
            . ' touch("$r/data/a", $now + 60); $seen[] = filemtime("$r/data/a") - $now; rename("$r/data/a", "$r/data/b"); $seen[] = filemtime("$r/data/b") - $now; $seen[] = file_get_contents("$r/data/b"); $seen[] = file_exists("$r/data/a");'
            . ' file_put_contents("$r/data/b", "y"); $seen[] = filemtime("$r/data/b") - $now; $seen[] = @filemtime("$r/data/a"); $seen[] = filemtime("$r/data/given.txt") <= $now;'
            . ' file_put_contents("/tmp/a", "z"); touch("/tmp/a", $now + 5); rename("/tmp/a", "$r/data/a"); $seen[] = filemtime("$r/data/a") - $now; touch("$r/data/c"); $seen[] = file_get_contents("$r/data/c"); Model::record("seen", $seen); }'
            . ' #[AtEnd] public function ok(): bool { return Model::recorded("seen")[0] === [0, 60, 60, "x", false, 0, false, true, 5, ""]; } }';
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testTextGoesToTheErrorsWithoutAStream(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function a(\TlaPhp\Php\App $app) { Model::record("wrote", file_put_contents("php://stderr", ["a", "bc"])); } #[AtEnd] public function ok(): bool { return Model::recorded("wrote") === [3]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** Two processes never make the same temporary file, and all of them see it at once. */
    public function testEachProcessHasItsOwnTemporaryFile(): void
    {
        $make = '$r = \TlaPhp\root(); $new = tempnam("$r/data", "new"); file_put_contents($new, "x"); Model::record("moved", rename($new, "$r/data/done"));';
        $report = $this->runCode("#[Scenario] class S { #[Process(times: 2)] public function a(\\TlaPhp\\Php\\App \$app) { {$make} } #[AtEnd] public function ok(): bool { return Model::recorded(\"moved\") === [true, true]; } }");
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testRealpathKnowsTheFilesOfAllProcesses(): void
    {
        $this->addFile('reports/given.txt', 'x');
        $code = '#[Scenario] class S { #[Process] public function a(\TlaPhp\Php\App $app) { $r = \TlaPhp\root(); mkdir("$r/cache"); file_put_contents("$r/cache/new", "x");'
            . ' $seen = [realpath("$r/cache/../cache/new") === "$r/cache/new", realpath("$r/cache/") === "$r/cache", realpath("$r/reports/given.txt") === "$r/reports/given.txt", (new \SplFileInfo("$r/cache/new"))->getRealPath() === "$r/cache/new"]; unlink("$r/cache/new");'
            . ' Model::record("seen", [...$seen, realpath("$r/cache/new")]); } #[AtEnd] public function ok(): bool { return Model::recorded("seen")[0] === [true, true, true, true, false]; } }';
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** The page with an error of Symfony shows the lines around it, also while a scenario is checked. */
    public function testShowsAFileInColours(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p() { Model::record("shown", highlight_file(__FILE__, true) === highlight_string(file_get_contents(__FILE__), true)); } #[AtEnd] public function ok(): bool { return Model::recorded("shown") === [true]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }
}
