<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `tla routes` and `tla new` by route: from an application, with nothing said about it, to the two requests that get in
 * each other's way. The applications are those that SymfonyAppTest, LaravelAppTest and FrameworkAppsTest install.
 */
final class RoutesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';
    private const string APPS = __DIR__ . '/../fixtures/apps';
    private const array FRAMEWORKS = ['slim', 'codeigniter', 'cakephp', 'laminas', 'mezzio', 'yii2', 'yii3'];
    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideRaces(): iterable
    {
        yield 'plain PHP' => ['plain-shop', 'ANY /redeem.php', 'ANY /redeem.php'];
        yield 'symfony' => ['symfony-shop', 'POST /slots/{id}/take', 'POST /slots/{id}/take'];
        yield 'api platform' => ['symfony-shop', 'POST /bookings', 'POST /bookings'];
        yield 'laravel' => ['laravel-shop', 'POST /api/products/{product}/take', '/api/products/7/take'];
        foreach (self::FRAMEWORKS as $name) {
            yield $name => ["built/{$name}", 'POST /products/{id}/take', 'POST /products/{id}/take'];
        }
    }

    /** Its own router says the routes, its own migrations or SQL the tables, and the first run who has to be logged in. */
    #[DataProvider('provideRaces')]
    public function testWritesAScenarioThatFindsTheRace(string $app, string $route, string $asked): void
    {
        $listed = $this->tla(['routes', '--json', '--all', '--project', $this->need($app)], 0);
        [$method, $path] = explode(' ', $route);
        // The router of Laminas has no method for most routes.
        $found = array_values(array_filter(json_decode($listed, true, 512, JSON_THROW_ON_ERROR)['routes'], static fn (array $one) => $one['path'] === $path && in_array($one['method'], [$method, 'ANY'], true)));
        self::assertCount(1, $found, $listed);
        self::assertNotNull($found[0]['class']);

        $file = $this->reserve();
        $said = $this->tla(['new', $asked, '--project', $this->need($app), '--output', $file], 0);
        self::assertMatchesRegularExpression('/^Sent once.* it answers 20[01]\b/m', $said);
        self::assertStringContainsString("They got in each other's way", $this->tla(['php', $file, '--project', $this->need($app)], 12));
    }

    public function testFindsNothingWrongWithTheRouteThatLocks(): void
    {
        $file = $this->reserve();
        $this->tla(['new', 'POST /products/{id}/take-safely', '--project', $this->need('built/slim'), '--output', $file], 0);
        $result = $this->tla(['php', $file, '--project', $this->need('built/slim')], 0);
        self::assertStringStartsWith('No error found in Scenarios\PostProductsTakeSafelyScenario.', $result);
    }

    public function testSaysWhatAnotherServerIsAsked(): void
    {
        $file = $this->reserve();
        $said = $this->tla(['new', 'POST /orders/{id}/rate', '--project', $this->need('symfony-shop'), '--output', $file], 0);
        self::assertStringContainsString('It asks another server', $said);
        self::assertStringContainsString('public function boot(App $app): void', (string) file_get_contents($file));
    }

    /** The policy of the route says no to a customer. */
    public function testMakesTheUserOneWhoMayDoIt(): void
    {
        $file = $this->reserve();
        $said = $this->tla(['new', 'PUT /api/products/{product}', '--project', $this->need('laravel-shop'), '--output', $file], 0);
        self::assertMatchesRegularExpression('/^Sent once, with somebody logged in, it answers 200\b/m', $said);
        self::assertStringContainsString("Rows::add(User::class, ['is_admin' => true, 'points' => 10]); // also: name, email, password, is_blocked", (string) file_get_contents($file));
    }

    /** Two requests that are both refused never get in each other's way, which says nothing about the application. */
    public function testWarnsOfRequestsThatAreAlwaysRefused(): void
    {
        $file = $this->reserve();
        file_put_contents($file, <<<'PHP'
            <?php
            use TlaPhp\Php\{App, Model};
            use TlaPhp\Php\Attribute\{Process, Scenario};
            #[Scenario] final class Refused
            {
                public function setUp(): void { Model::schema('schema.sql'); }
                #[Process(times: 2)] public function login(App $app): void { $app->post('/login.php', ['email' => 'nobody@example.com', 'password' => 'x']); }
            }
            PHP);
        $arguments = ['php', $file, '--project', $this->need('plain-shop')];
        self::assertStringStartsWith('WARNING: POST /login.php in login() answered 401 every time, so it never did its work.', $this->tla($arguments, 0));
        $report = json_decode($this->tla([...$arguments, '--json'], 0), true, 512, JSON_THROW_ON_ERROR);
        $report = $report['scenarios'][0] ?? $report[0] ?? $report;
        self::assertSame(401, $report['alwaysRefused']['login()']['status'] ?? null);
    }

    public function testNamesTheRoutesNearOneThatIsNotThere(): void
    {
        self::assertStringContainsString('There is no route GET /redeemed.php.', $this->tla(['new', 'GET /redeemed.php', '--project', $this->need('plain-shop')], 1));
    }

    private function need(string $app): string
    {
        $directory = self::APPS . "/{$app}";
        if ($app !== 'plain-shop' && !is_dir("{$directory}/vendor")) {
            self::markTestSkipped("{$app} is not installed: see scripts/make-framework-apps.php and the tests of each application");
        }
        return (string) realpath($directory);
    }

    private function reserve(): string
    {
        return $this->written[] = sys_get_temp_dir() . '/tla-route-' . bin2hex(random_bytes(6)) . '.php';
    }

    /** @param list<string> $arguments */
    private function tla(array $arguments, int $exitCode): string
    {
        $process = proc_open([PHP_BINARY, self::ROOT . '/bin/tla', ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['XDEBUG_MODE' => 'off'] + getenv());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        if ($exitCode === 1) {
            proc_close($process);
            $process = proc_open([PHP_BINARY, self::ROOT . '/bin/tla', ...$arguments], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['XDEBUG_MODE' => 'off'] + getenv());
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[2]);
        }
        self::assertSame($exitCode, proc_close($process), $output);
        return $output;
    }
}
