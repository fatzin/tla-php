<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\ScenarioRunner;
use TlaPhp\Scripts\LaravelAnswers;

require_once __DIR__ . '/../../scripts/lib/LaravelAnswers.php';

/**
 * A whole application with Laravel, Eloquent, Blade, Sanctum and a queue answers scenarios as it answered PHP and
 * MySQL: see scripts/run-on-laravel-app.php. It is skipped where the packages of the application are not installed.
 */
final class LaravelAppTest extends TestCase
{
    private const string APP = __DIR__ . '/../fixtures/apps/laravel-shop';
    private string $file;

    protected function setUp(): void
    {
        if (!is_dir(self::APP . '/vendor')) {
            self::markTestSkipped('Run composer install --no-scripts in tests/fixtures/apps/laravel-shop');
        }
        $this->file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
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
                preg_match('/name="_token" value="([^"]+)"/', \$page->body, \$match);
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
                    foreach (['users', 'products', 'orders', 'lines', 'notifications', 'personal_access_tokens'] as \$table) {
                        \$rows[\$table] = array_map(fn (\$row) => array_map(fn (\$value) => \$value === null ? null : (string) \$value, \$row), Model::rows(\$table));
                    }
                    throw new \\LogicException('<<<' . json_encode(['answers' => Model::recorded('answers'), 'rows' => \$rows, 'mail' => Model::recorded('mail')]) . '>>>');
                }
            }
            PHP);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        self::assertCount(1, $results);
        $text = $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
        self::assertSame(1, preg_match('/<<<(.*)>>>/s', $text, $match), $text);
        $actual = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $actual['answers'] = array_map(LaravelAnswers::normalize(...), $actual['answers']);
        $actual['rows'] = LaravelAnswers::normalizeRows($actual['rows']);
        self::assertSame($known, $actual);
    }

    /** Rows between uses of a model: they are no requests, after which PHP would have forgotten the application. */
    public function testAddsRowsBetweenUsesOfAModel(): void
    {
        file_put_contents($this->file, <<<'PHP'
            <?php
            use App\Models\User;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};

            #[Scenario] final class RowsAndModels
            {
                public function setUp(): void
                {
                    foreach ([1, 2, 3] as $id) {
                        Rows::add(User::class);
                        User::find($id)->update(['points' => $id]);
                    }
                }
                #[Process] public function client(App $app): void
                {
                    $app->get('/');
                }
                #[AtEnd] public function hasAll(): bool
                {
                    return array_map(intval(...), array_column(Model::rows('users'), 'points')) === [1, 2, 3];
                }
            }
            PHP);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        self::assertStringStartsWith('No error found in RowsAndModels', $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText());
    }

    /** One that fails does not take the tables of the others, and Model::schema() can still say what is missing. */
    public function testAMigrationThatFailsLeavesTheOthers(): void
    {
        $failing = self::APP . '/database/migrations/2099_01_01_000000_fails.php';
        file_put_contents($failing, '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { throw new RuntimeException("needs the old server"); } };');
        file_put_contents($this->file, <<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};

            #[Scenario] final class AfterAFailure
            {
                public function setUp(): void { Rows::add('products'); }
                #[Process] public function client(App $app): void { $app->get('/'); }
                #[AtEnd] public function isThere(): bool { return count(Model::rows('products')) === 1; }
            }
            PHP);
        try {
            $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        } finally {
            unlink($failing);
        }
        $text = $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
        self::assertStringStartsWith('No error found in AfterAFailure', $text);
        self::assertStringContainsString('WARNING: the migration 2099_01_01_000000_fails did not run to its end, so a table, a column or a unique key may be missing: needs the old server', $text);
    }

    /** What #[Bind] gives is what the application gets too, not only a service that the scenario asks for: a fix that was never used would look right. */
    public function testGivesWhatTheScenarioBinds(): void
    {
        $scenario = <<<'PHP'
            <?php
            use App\Actions\PlaceOrder;
            use App\Models\{Order, Product, User};
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Bind, Process, Scenario};

            final class Forgetful extends PlaceOrder
            {
                public function __invoke(User $user, array $items): Order { return $user->orders()->create(['total' => 7]); }
            }
            final class Nobody {}
            #[Scenario, Bind(PlaceOrder::class, Forgetful::class)] final class WithAnother
            {
                public function setUp(): void
                {
                    Rows::add(User::class);
                    Rows::add(Product::class, ['slug' => 'pen', 'stock' => 5]);
                }
                #[Process] public function order(App $app): void { $app->as(1)->post('/api/orders', ['items' => ['pen' => 1]]); }
                #[AtEnd] public function isTheOther(): bool { return Model::rows('orders')[0]['total'] == 7 && Model::rows('products')[0]['stock'] == 5; }
            }
            PHP;
        $text = $this->run_($scenario);
        self::assertStringStartsWith('No error found in WithAnother', $text);
        self::assertStringContainsString('Forgetful is used instead of App\Actions\PlaceOrder, as #[Bind] says', $text);
        // One that nobody asked for changed nothing, and that is said.
        $text = $this->run_(str_replace(['Bind(PlaceOrder::class, Forgetful::class)', "['total'] == 7", "['stock'] == 5"], ['Bind(\App\Models\Line::class, Nobody::class)', "['total'] != 7", "['stock'] == 4"], $scenario));
        self::assertStringStartsWith('No error found in WithAnother', $text);
        self::assertStringContainsString('Nobody asked the application for App\Models\Line, so Nobody of #[Bind] was not used', $text);
    }

    /** once() finds the object that called it in a trace, and a class has the other names that its own file gives it. */
    public function testKnowsWhoCalledAndTheOtherNamesOfAClass(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use App\Names\Shop;
            use TlaPhp\Php\{App, Model};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            final class Memo
            {
                public function __construct(private int $number) {}
                public function get(): int { return once(fn () => $this->number); }
            }
            #[Scenario] final class OnceScenario
            {
                #[Process] public function p(App $app): void
                {
                    [$one, $two] = [new Memo(1), new Memo(2)];
                    Model::record('seen', [$one->get(), $two->get(), $one->get(), Shop::greet(new Shop()), new Shop() instanceof \App\OldNames\Named, class_exists(false)]);
                }
                #[AtEnd] public function shows(): bool { throw new \LogicException('seen ' . json_encode(Model::recorded('seen')[0])); }
            }
            PHP);
        self::assertStringContainsString('seen [1,2,1,"hello shop",true,false]', $text);
    }

    /** The driver of tests forgets the session: as() was a guest there, and nothing said so. */
    public function testSomebodyIsLoggedInWithSessionsThatForget(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use App\Models\User;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario] final class ForgetScenario
            {
                public function setUp(): void { Rows::add(User::class, ['name' => 'sessions: array']); }
                #[Process] public function p(App $app): void { Model::record('seen', $app->as(1)->get('/me')->body); }
                #[AtEnd] public function shows(): bool { throw new \LogicException('seen ' . Model::recorded('seen')[0]); }
            }
            PHP);
        self::assertStringContainsString('seen {"who":"email1"', $text);
        self::assertStringContainsString("The session driver 'array' keeps no login", $text);
    }

    /** Libraries look at the address of another server before they send it something. */
    public function testNamesOfOtherServersAreThere(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use TlaPhp\Php\App;
            use TlaPhp\Php\Attribute\{Process, Scenario};
            #[Scenario] final class NamesScenario
            {
                #[Process] public function p(App $app): void
                {
                    $app->get('/about');
                    throw new \LogicException(json_encode([
                        gethostbynamel('example.com') === [gethostbyname('example.com')], gethostbyname('localhost'), gethostbynamel('shop.invalid'),
                        array_column(dns_get_record('example.com', DNS_A + DNS_AAAA), 'type'), array_column(dns_get_record('example.com', DNS_MX), 'target'), checkdnsrr('example.com'), checkdnsrr('shop.invalid', 'A'),
                    ]));
                }
            }
            PHP);
        self::assertStringContainsString('[true,"127.0.0.1",false,["A"],["mail.example.com"],true,false]', $text);
        self::assertStringContainsString('A name in the DNS is taken to be there', $text);
    }

    /** A provider that waits until its service is needed must not put its own over what the scenario gives. */
    public function testGivesAServiceOfAProviderThatWaits(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use Illuminate\Contracts\Bus\Dispatcher;
            use TlaPhp\Php\{App, Model};
            use TlaPhp\Php\Attribute\{AtEnd, Bind, Process, Scenario};
            final class MyBus extends \Illuminate\Bus\Dispatcher {}
            #[Scenario, Bind(Dispatcher::class, MyBus::class)] final class WaitScenario
            {
                #[Process] public function p(App $app): void
                {
                    $app->service(\Illuminate\Bus\Dispatcher::class);
                    Model::record('seen', $app->service(Dispatcher::class)::class);
                }
                #[AtEnd] public function isTheOther(): bool { return Model::recorded('seen') === [MyBus::class]; }
            }
            PHP);
        self::assertStringStartsWith('No error found in WaitScenario', $text);
        self::assertStringContainsString('MyBus is used instead of Illuminate\Contracts\Bus\Dispatcher', $text);
    }

    /** A report without an error says what it did not try. */
    public function testSaysWhatWasNotTried(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use Illuminate\Support\Arr;
            use TlaPhp\Php\App;
            use TlaPhp\Php\Attribute\{Process, Scenario};
            #[Scenario] final class QuietScenario
            {
                #[Process] public function cron(App $app): void { $app->command('shop:report'); Arr::random(['a', 'b', 'c']); }
                #[Process] public function page(App $app): void { $app->get('/about'); }
            }
            PHP);
        self::assertStringStartsWith('No error found in QuietScenario', $text);
        self::assertStringContainsString('cron() changed nothing, in any order', $text);
        self::assertStringNotContainsString('page() changed nothing', $text);
        self::assertMatchesRegularExpression('/A random choice of \S+:7 gave one result/', $text);
    }

    /** The rows are the same in the end, so only the note tells that somebody saw an error. */
    public function testSaysWhichRequestFailsOnlyWhenTheyOverlap(): void
    {
        $text = $this->run_(<<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model};
            use TlaPhp\Php\Attribute\{Process, Scenario};
            #[Scenario] final class OverlapScenario
            {
                public function setUp(): void { Model::table('marks', ['name' => 'string'], [['name']]); }
                #[Process(times: 2)] public function mark(App $app): void { $app->post('/api/mark'); }
            }
            PHP);
        self::assertStringStartsWith('No error found in OverlapScenario', $text);
        self::assertStringContainsString('Only when they overlap, and never one after the other, a request fails: POST /api/mark: 500', $text);
    }

    /** Four statements of each request are about a session that nobody else has: they are done, and make no orders of their own. */
    public function testSessionsInTheDatabaseMakeNoMoreOrders(): void
    {
        $scenario = <<<'PHP'
            <?php
            use App\Models\User;
            use TlaPhp\Php\{App, Model, Rows};
            use TlaPhp\Php\Attribute\{AtEnd, Bind, Process, Scenario};
            #[Scenario, Bind('config.session.driver', 'DRIVER')] final class SessionScenario
            {
                public function setUp(): void
                {
                    Rows::add(User::class);
                    Model::table('sessions', ['id' => 'string', 'user_id' => '?int', 'ip_address' => '?string', 'user_agent' => '?string', 'payload' => 'text', 'last_activity' => 'int'], [['id']], null);
                }
                #[Process(times: 2)] public function p(App $app): void { Model::record('seen', $app->as(1)->get('/me')->status); }
                #[AtEnd] public function areStored(): bool { return Model::recorded('seen') === [200, 200] && count(Model::rows('sessions')) === ROWS; }
            }
            PHP;
        $text = $this->run_(str_replace(['DRIVER', 'ROWS'], ['database', '2'], $scenario));
        self::assertStringStartsWith('No error found in SessionScenario', $text);
        $text = $this->run_(str_replace(['DRIVER', 'ROWS'], ['database', '3'], $scenario));
        self::assertStringContainsString('sessions: + id', $text);
        self::assertStringNotContainsString('from sessions', $text);
    }

    /** @return iterable<string, array{string, bool}> what has to be true in the end, and whether it is */
    public static function provideFailures(): iterable
    {
        yield 'the client of Laravel' => ['Model::recorded("http")', 'ConnectionException'];
        yield 'Guzzle' => ['Model::recorded("guzzle")', 'ConnectException'];
        yield 'curl' => ['Model::recorded("curl")', '28: Operation timed out'];
        yield 'mail' => ['Model::recorded("mailer")', 'TransportException'];
    }

    /** The code of the application sees what it would see of a server that does not answer, though that did its work. */
    #[DataProvider('provideFailures')]
    public function testCallsToOtherSystemsFail(string $told, string $exception): void
    {
        $scenario = <<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model};
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            #[Scenario(failures: 1)] final class Failing
            {
                public function boot(App $app): void { $app->http(function ($method, $url) { Model::record('done', basename($url)); return ['ok' => true]; }); }
                #[Process] public function all(App $app): void
                {
                    $app->service('config');
                    try { \Illuminate\Support\Facades\Http::post('https://pay.test/http'); } catch (\Exception $e) { Model::record('http', $e::class); }
                    try { (new \GuzzleHttp\Client())->post('https://pay.test/guzzle'); } catch (\Exception $e) { Model::record('guzzle', $e::class); }
                    $curl = curl_init('https://pay.test/curl');
                    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                    if (curl_exec($curl) === false) { Model::record('curl', curl_errno($curl) . ': ' . curl_error($curl)); }
                    try { $app->service('mailer')->raw('Hi', fn ($mail) => $mail->to('a@example.com')->subject('Hi')); } catch (\Exception $e) { Model::record('mailer', $e::class); }
                }
                #[AtEnd] public function isKnown(): bool { return %s; }
            }
            PHP;
        $kind = trim(substr($told, strpos($told, '"')), '")');
        $done = $kind === 'mailer' ? '(Model::recorded("mail") !== [])' : "in_array('{$kind}', Model::recorded('done'), true)";
        $text = $this->run_(sprintf($scenario, "{$told} === [] || !{$done}"));
        self::assertStringStartsWith('Not true when everything has finished: Failing::isKnown()', $text);
        self::assertStringContainsString('-> fails: it gets there and is done, and the answer is lost', $text);
        self::assertStringContainsString($exception, $text);
        self::assertStringStartsWith('Not true when everything has finished: Failing::isKnown()', $text = $this->run_(sprintf($scenario, $done)));
        self::assertStringContainsString('-> fails: it never gets there', $text);
    }

    private function run_(string $scenario): string
    {
        file_put_contents($this->file, $scenario);
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 5_000, null, self::APP))->run(), false);
        return $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
    }
}
