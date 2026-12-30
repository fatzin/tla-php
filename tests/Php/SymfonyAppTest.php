<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\ScenarioRunner;
use TlaPhp\Scripts\SymfonyAnswers;

require_once __DIR__ . '/../../scripts/lib/SymfonyAnswers.php';

/**
 * A whole application with Symfony, API Platform, Doctrine, Twig and Messenger answers scenarios as it answered PHP and
 * MySQL: see scripts/run-on-symfony.php. It is skipped where the packages of the application are not installed.
 */
final class SymfonyAppTest extends TestCase
{
    private const string APP = __DIR__ . '/../fixtures/apps/symfony-shop';
    private string $file;

    protected function setUp(): void
    {
        if (!is_dir(self::APP . '/vendor') || !is_dir(self::APP . '/var/cache/prod')) {
            self::markTestSkipped('Run composer install --no-scripts and php warm.php in tests/fixtures/apps/symfony-shop');
        }
        $isPostgres = $this->name() === 'testRunsOnPostgres';
        if ($isPostgres !== str_starts_with((string) getenv('SHOP_DATABASE'), 'postgresql:')) {
            self::markTestSkipped($isPostgres ? 'Build the application with SHOP_DATABASE=postgresql://app:app@db/app?serverVersion=16, and run this with it' : 'The application is built for PostgreSQL');
        }
        $this->file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
        }
    }

    /** What an editor shows of App, Answer and Output is what a scenario gets. */
    public function testHasTheMethodsThatAreDocumented(): void
    {
        $stub = (string) file_get_contents(__DIR__ . '/../../stubs/app.php');
        foreach (['App', 'Answer', 'Output'] as $class) {
            preg_match("/^final class {$class}\\b.*?^}/ms", $stub, $text);
            preg_match_all('/public (?:static )?function (\w*[a-z])\(([^{;]*?)\)(?:: [\w?|]+)? *\{?/', str_replace("\n    {", ' {', $text[0]), $methods, PREG_SET_ORDER);
            $modelled = array_diff(array_column($methods, 1), ['__construct']);
            $documented = array_diff(array_map(static fn (\ReflectionMethod $method) => $method->name, (new \ReflectionClass("TlaPhp\\Php\\{$class}"))->getMethods(\ReflectionMethod::IS_PUBLIC)), ['__construct']);
            sort($modelled);
            sort($documented);
            self::assertSame($documented, $modelled);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideCases(): iterable
    {
        foreach (array_keys(require self::APP . '/cases.php') as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('provideCases')]
    public function testAnswersAsPhpDoes(string $name): void
    {
        $case = (require self::APP . '/cases.php')[$name];
        $rows = var_export(require self::APP . '/rows.php', true);
        $known = json_decode((string) file_get_contents(self::APP . '/answers.json'), true, 512, JSON_THROW_ON_ERROR)[$name];
        file_put_contents($this->file, <<<PHP
            <?php
            use TlaPhp\\Php\\{Answer, App, Model, Output};
            use TlaPhp\\Php\\Attribute\\{AtEnd, Process, Scenario};

            function token(Answer \$page): string
            {
                preg_match('/name="(?:_csrf_token|form\\[_token\\])"[^>]*value="([^"]+)"/', \$page->body, \$match);
                return \$match[1] ?? '';
            }
            function say(Answer|Output \$answer): Answer|Output
            {
                Model::record('answers', \$answer instanceof Output ? [\$answer->code, \$answer->text, []] : [\$answer->status, \$answer->body, \$answer->headers]);
                return \$answer;
            }
            #[Scenario] final class OneCase
            {
                public function boot(App \$app): void
                {
                    \$app->http(function (string \$method, string \$url, array \$options) {
                        parse_str((string) parse_url(\$url, PHP_URL_QUERY), \$query);
                        return match (\$query['of'] ?? '') {
                            'down' => new Answer(500, '{}'),
                            'nothing' => new Answer(404, '{}'),
                            'text' => 'hello',
                            default => ['rate' => '1.5k'],
                        };
                    });
                }
                public function setUp(): void
                {
                    foreach ({$rows} as [\$table, \$row]) {
                        Model::insert(\$table, \$row);
                    }
                }
                #[Process] public function client(App \$app): void
                {
                    {$case}
                }
                #[AtEnd] public function isKnown(): bool
                {
                    \$rows = [];
                    foreach (['users', 'Slot', 'Booking', 'Purchase'] as \$table) {
                        \$rows[\$table] = array_map(fn (\$row) => array_map('strval', \$row), Model::rows(\$table));
                    }
                    throw new \\LogicException('<<<' . json_encode(['answers' => Model::recorded('answers'), 'rows' => \$rows]) . '>>>');
                }
            }
            PHP);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        self::assertCount(1, $results);
        $text = $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
        self::assertSame(1, preg_match('/<<<(.*)>>>/s', $text, $match), $text);
        $actual = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $actual['answers'] = array_map(SymfonyAnswers::normalize(...), $actual['answers']);
        self::assertSame($known, $actual);
    }

    /** Built with SHOP_DATABASE=postgresql://..., the same application has PostgreSQL, whose transactions end with their first error. */
    #[Group('postgres')]
    public function testRunsOnPostgres(): void
    {
        file_put_contents($this->file, <<<'PHP'
            <?php
            use App\Entity\{Slot, User};
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};

            #[Scenario(database: 'postgres')] final class OneSeat
            {
                public function setUp(): void
                {
                    Rows::add(User::class, ['email' => 'ana']);
                    Rows::add(Slot::class, ['capacity' => 1]);
                }
                #[Process(times: 2)] public function take(App $app): void { $app->as('ana')->post('/slots/1/take'); }
                #[AtEnd] public function onlyOneGotIt(): bool
                {
                    return count(array_filter(App::answers(), fn ($status) => $status === 201)) <= 1;
                }
            }
            PHP);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, [], 5_000, null, self::APP))->run(), false);
        $text = $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
        self::assertStringStartsWith('Not true when everything has finished: OneSeat::onlyOneGotIt()', $text);
        self::assertStringContainsString('Database: PostgreSQL', $text);
    }

    /**
     * A template is compiled by the first run of a process only. When it runs again from its start, which it does without the memory
     * to keep it where it stopped, its random values have to be the same, or the token of a form is not the one in the session.
     */
    public function testAFileInTheCacheOfTheSystemDoesNotChangeTheRandomValues(): void
    {
        $values = [];
        foreach (['', 'tempnam($directory, "a"); $names = [tempnam($directory, "a"), tempnam($directory, "a")]; if ($names[0] === $names[1]) { throw new \LogicException("the same name"); }'] as $code) {
            file_put_contents($this->file, '<?php
                use TlaPhp\Php\{App, Model};
                use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
                #[Scenario] final class RandomScenario
                {
                    #[Process] public function p(App $app): void { $directory = ' . var_export(self::APP . '/var/cache/prod', true) . "; {$code}" . ' Model::record("value", bin2hex(random_bytes(8))); }
                    #[AtEnd] public function shows(): bool { throw new \LogicException("value " . Model::recorded("value")[0]); }
                }');
            $result = iterator_to_array((new ScenarioRunner($this->file, null, [], 5_000, null, self::APP))->run(), false)[0];
            $text = $result instanceof \Throwable ? $result->getMessage() : $result->toText();
            self::assertSame(1, preg_match('/value [0-9a-f]{16}/', $text, $match), $text);
            $values[] = $match[0];
        }
        self::assertSame($values[0], $values[1]);
    }

    /** The container is compiled, and makes its services itself: what #[Bind] gives stands in where it does, or the scenario is refused. */
    public function testGivesWhatTheScenarioBinds(): void
    {
        $scenario = <<<'PHP'
            <?php
            use App\Entity\{Slot, User};
            use App\State\BookingProcessor;
            use ApiPlatform\Metadata\Operation;
            use ApiPlatform\State\ProcessorInterface;
            use Doctrine\ORM\EntityManagerInterface;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Bind, Process, Scenario};

            final class Generous implements ProcessorInterface
            {
                public function __construct(private ProcessorInterface $persist, private EntityManagerInterface $em) {}
                public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
                {
                    $this->em->find(Slot::class, 1)->taken += 5;
                    $data->owner = $this->em->find(User::class, 1);
                    return $this->persist->process($data, $operation, $uriVariables, $context);
                }
            }
            #[Scenario, Bind(BookingProcessor::class, Generous::class)] final class WithAnother
            {
                public function setUp(): void
                {
                    Rows::add(User::class, ['email' => 'ana']);
                    Rows::add(Slot::class, ['capacity' => 9, 'taken' => 0]);
                }
                #[Process] public function book(App $app): void
                {
                    $app->as('ana')->request('POST', '/bookings', '{"slotId":1}', ['Content-Type' => 'application/json', 'Accept' => 'application/json']);
                }
                #[AtEnd] public function isTheOther(): bool { return Model::rows('Slot')[0]['taken'] === 5; }
            }
            PHP;
        $text = $this->run_($scenario);
        self::assertStringStartsWith('No error found in WithAnother', $text);
        self::assertStringContainsString('Generous is used instead of App\State\BookingProcessor, as #[Bind] says', $text);
        foreach ([
            'private EntityManagerInterface $em' => 'private EntityManagerInterface $manager',
            'Bind(BookingProcessor::class, Generous::class)' => 'Bind(\App\Entity\Slot::class, Generous::class)',
        ] as $from => $to) {
            $text = $this->run_(str_replace([$from, $from === 'private EntityManagerInterface $em' ? '$this->em->' : $from], [$to, $from === 'private EntityManagerInterface $em' ? '$this->manager->' : $to], $scenario));
            self::assertStringContainsString('#[Bind', $text);
            self::assertStringNotContainsString('No error found', $text);
        }
    }

    /** Code that goes on after the last value of a batch misses rows with an ENUM: MySQL sorts it by its place in the list, and compares it as a text. */
    public function testKnowsTheOrderOfAnEnumOfDoctrine(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use App\Entity\Shirt;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};

            #[Scenario] final class Batches
            {
                public function setUp(): void
                {
                    foreach (['Extra, large (XL)', 'small', 'medium'] as $i => $size) {
                        Rows::add(Shirt::class, ['id' => $i + 1, 'size' => $size]);
                    }
                    Rows::add(Shirt::class, ['id' => 9]);
                }
                #[Process] public function read(App $app): void
                {
                    $em = $app->service('doctrine')->getManager();
                    $sizes = fn (string $dql) => array_column($em->createQuery($dql)->getArrayResult(), 'size');
                    Model::record('sorted', implode('|', $sizes('SELECT s.size FROM App\Entity\Shirt s WHERE s.id < 9 ORDER BY s.size')));
                    Model::record('after', implode('|', $sizes("SELECT s.size FROM App\Entity\Shirt s WHERE s.id < 9 AND s.size > 'small'")));
                }
                #[AtEnd] public function isLikeMySql(): bool
                {
                    return Model::recorded('sorted') === ['small|medium|Extra, large (XL)'] && Model::recorded('after') === [''];
                }
            }
            PHP);
        self::assertStringStartsWith('No error found in Batches', $text);
    }

    /** An entity with InheritanceType has rows in the tables of its parents, or a column that says which class it is. */
    public function testFillsInTheRowsOfEntitiesThatInherit(): void
    {
        $scenario = <<<'PHP'
            <?php
            use App\Entity\{Cat, Credit, Document, Dog, Invoice, Pet};
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario] final class Family
            {
                private array $ids;
                public function setUp(): void
                {
                    $this->ids = [Rows::add(Document::class, ['title' => 'a']), Rows::add(Invoice::class, ['title' => 'b', 'total' => 5]), ...Rows::addMany(2, Credit::class, ['amount' => 7]), Rows::add(Invoice::class, ['id' => 40]),
                        Rows::add('Invoice', ['total' => 6]), Rows::add(Dog::class), Rows::add('Pet')];
                }
                #[Process] public function look(App $app): void
                {
                    $manager = $app->service('doctrine')->getManager();
                    foreach ([Document::class, Pet::class] as $class) {
                        foreach ($manager->getRepository($class)->findBy([], ['id' => 'ASC']) as $one) {
                            Model::record('seen', [$one::class, ...array_map(fn ($value) => is_object($value) ? $value->id : $value, array_values(get_object_vars($one)))]);
                        }
                    }
                }
                #[AtEnd] public function isRight(): bool
                {
                    return $this->ids === [1, 2, 3, 4, 40, 41, 2, 3]
                        && Model::recorded('seen') === [[Document::class, 1, 1, 'a'], [Invoice::class, 2, 1, 'b', 5, 1], [Credit::class, 3, 1, 'title', 3, 1, 7], [Credit::class, 4, 1, 'title', 3, 1, 7], [Invoice::class, 40, 1, 'title', 3, 1], [Invoice::class, 41, 1, 'title', 6, 1],
                            [Cat::class, 1, 'name', 9], [Dog::class, 2, 'name', true], [Cat::class, 3, 'name', 9]]
                        && array_column(Model::rows('order'), 'kind') === ['document', 'invoice', 'credit', 'credit', 'invoice', 'invoice']
                        && array_column(Model::rows('Invoice'), 'id') === [2, 3, 4, 40, 41] && array_column(Model::rows('Credit'), 'given_back', 'id') === [3 => 7, 4 => 7];
                }
            }
            PHP;
        self::assertStringStartsWith('No error found in Family', $this->run_($scenario));
        self::assertStringContainsString('Rows::add() got App\Entity\Pet, of which there are no rows: give one of App\Entity\Cat, App\Entity\Dog', $this->run_(str_replace("Rows::add('Pet')", 'Rows::add(Pet::class)', $scenario)));
    }

    /** In an application where nothing but the firewall uses its map, the container has no service for it. */
    public function testLogsInWithoutTheServiceOfTheFirewalls(): void
    {
        [$file] = glob(self::APP . '/var/cache/prod/Container*/App_KernelProdContainer.php') ?: [];
        [$text, $time] = [(string) file_get_contents($file), filemtime($file)];
        $hidden = str_replace(["security.firewall.map'", 'getSecurity_Firewall_MapService'], ["inlined'", 'getInlinedService'], $text);
        self::assertNotSame($text, $hidden);
        file_put_contents($file, $hidden);
        try {
            $said = $this->run_(<<<'PHP'
                <?php
                use App\Entity\{Slot, User};
                use TlaPhp\Php\{App, Rows};
                use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
                #[Scenario] final class LogsIn
                {
                    public function setUp(): void { Rows::add(User::class, ['email' => 'ana']); Rows::add(Slot::class, ['capacity' => 1]); }
                    #[Process] public function take(App $app): void { $app->as('ana')->post('/slots/1/take'); }
                    #[AtEnd] public function gotIt(): bool { return array_values(App::answers()) === [201]; }
                }
                PHP);
        } finally {
            file_put_contents($file, $text);
            touch($file, (int) $time);
        }
        self::assertStringStartsWith('No error found in LogsIn', $said);
    }

    /** What the code of packages asks for on the way: objects that Doctrine marks and resets, the version of a package, the size of a terminal, and the name of the database. */
    #[RequiresPhp('>= 8.4.0')]
    public function testKnowsWhatPackagesAskPhpFor(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use App\Entity\Slot;
            use Composer\InstalledVersions;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario] final class AskScenario
            {
                public function setUp(): void { Rows::add(Slot::class, ['capacity' => 7]); }
                #[Process] public function ask(App $app): void
                {
                    $manager = $app->service('doctrine')->getManager();
                    $slot = $manager->find(Slot::class, 1);
                    $class = new ReflectionClass(Slot::class);
                    $made = 0;
                    $class->resetAsLazyGhost($slot, function (Slot $slot) use (&$made): void { $made++; });
                    $wasLazy = $class->isUninitializedLazyObject($slot);
                    $class->initializeLazyObject($slot);
                    $marked = $class->newLazyGhost(function () use (&$made): void { $made += 10; });
                    $class->markLazyObjectAsInitialized($marked);
                    $connection = $manager->getConnection();
                    Model::record('seen', [$wasLazy, $class->isUninitializedLazyObject($slot), $class->isUninitializedLazyObject($marked), $made,
                        InstalledVersions::isInstalled('symfony/console'), InstalledVersions::isInstalled('no/such'), @proc_open(['stty', '-a'], [], $pipes),
                        $connection->fetchOne("SELECT CONCAT(HEX('az'), HEX(255), UNHEX('6F6B'), ' database()')"), $connection->fetchOne('SELECT DATABASE()') === $connection->getDatabase()]);
                }
                #[AtEnd] public function shows(): bool { throw new \LogicException('seen ' . json_encode(Model::recorded('seen')[0])); }
            }
            PHP);
        self::assertStringContainsString('seen [true,false,false,1,true,false,false,"617AFFok database()",true]', $text);
    }

    /** Who ends last is written with its own answer, and not with that of the process after it. */
    public function testEachStepHasItsOwnAnswer(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario] final class LabelScenario
            {
                public function setUp(): void { Rows::add(\App\Entity\Slot::class, ['capacity' => 7]); }
                #[Process] public function one(App $app): void { $app->with(['Authorization' => 'Bearer ana'])->post('/slots/1/take'); Model::record('end', 'one'); }
                #[Process] public function two(App $app): void { $app->with(['Authorization' => 'Bearer ana'])->post('/slots/9/take'); Model::record('end', 'two'); }
                #[AtEnd] public function no(): bool { return Model::recorded('end') !== ['two', 'one']; }
            }
            PHP);
        self::assertSame(1, substr_count($text, '/slots/1/take: 401'), $text);
        self::assertSame(1, substr_count($text, '/slots/9/take: 401'), $text);
    }

    /** The code of the application sees what it would see of a server that does not answer, though that did its work. */
    public function testCallsToOtherSystemsFail(): void
    {
        $scenario = <<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario(failures: 1)] final class Failing
            {
                public function boot(App $app): void { $app->http(function () { Model::record('done'); return ['rate' => 2]; }); }
                public function setUp(): void { Rows::add(\App\Entity\Purchase::class); }
                #[Process] public function rate(App $app): void { $answer = $app->post('/orders/1/rate'); Model::record('said', $answer->status); }
                #[AtEnd] public function isKnown(): bool { return %s; }
            }
            PHP;
        $text = $this->run_(sprintf($scenario, "Model::recorded('done') === [] || Model::recorded('said') === [200]"));
        self::assertStringStartsWith('Not true when everything has finished: Failing::isKnown()', $text);
        self::assertStringContainsString('-> fails: it gets there and is done, and the answer is lost', $text);
        self::assertStringContainsString('said: + 502', $text);
        self::assertStringContainsString('-> fails: it never gets there', $this->run_(sprintf($scenario, "Model::recorded('done') !== []")));
    }

    private function run_(string $scenario): string
    {
        file_put_contents($this->file, $scenario);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        return $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
    }
}
