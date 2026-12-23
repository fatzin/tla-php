<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Scripts\PlainAnswers;

require_once __DIR__ . '/AsksPages.php';

/**
 * The skeleton of each framework, with a small shop in it, answers scenarios as it answered the web server of PHP with
 * MySQL. See scripts/make-framework-apps.php, which installs them, and scripts/run-on-plain-app.php.
 */
final class FrameworkAppsTest extends TestCase
{
    use AsksPages;

    private const string APPS = __DIR__ . '/../fixtures/apps';
    private const array NAMES = ['slim', 'codeigniter', 'cakephp', 'laminas', 'mezzio', 'yii2', 'yii3'];

    /** @return iterable<string, array{string, string}> */
    public static function provideCases(): iterable
    {
        foreach (self::NAMES as $app) {
            foreach (array_keys(PlainAnswers::readCases(self::APPS . '/frameworks', $app)) as $name) {
                yield "{$app} {$name}" => [$app, $name];
            }
        }
    }

    #[DataProvider('provideCases')]
    public function testAnswersAsPhpDoes(string $app, string $name): void
    {
        $this->needApp($app);
        $this->checkAnswers(self::APPS . "/built/{$app}", self::APPS . '/frameworks', self::APPS . "/frameworks/{$app}/answers.json", $name, PlainAnswers::TABLES);
    }

    /** @return iterable<string, array{string}> */
    public static function provideApps(): iterable
    {
        foreach (self::NAMES as $app) {
            yield $app => [$app];
        }
    }

    /** Two clients take the last one: what they read is old when they write. */
    #[DataProvider('provideApps')]
    public function testFindsTheRaceOfTwoRequests(string $app): void
    {
        $this->needApp($app);
        $this->checkRace($app, "submit('/products/2/take', [])", "submit('/products/2/take-safely', [])", "count(Model::rows('sales')) === 1");
    }

    /**
     * The request with the mistake, the one without it, and what has to be true in the end.
     *
     * - cancel: whoever deletes an order puts back what was in it, and both saw that it was there.
     * - edit: both are told that theirs was saved, and one of them is lost.
     * - register: the rule finds no such address for both, and the index answers one of them with an error 500.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideOtherRaces(): iterable
    {
        $body = "'{\"version\":1,\"state\":\"paid\"}', ['Content-Type' => 'application/json', 'Accept' => 'application/json']";
        $user = "['name' => 'Eve', 'email' => 'eve@example.test', 'password' => 'long enough']";
        $races = [
            'cancel' => ["request('DELETE', '/orders/1')", "request('POST', '/orders/1/cancel')", "Model::rows('products')[0]['stock'] === 5"],
            'edit' => ["request('PUT', '/orders/1', {$body})", "request('PATCH', '/orders/1/state', {$body})", 'count(array_filter(App::answers(), fn ($status) => $status === 200)) === 1'],
            'register' => ["submit('/register', {$user})", "submit('/register-safely', {$user})", "max(App::answers()) < 500 && count(Model::rows('users')) === 3"],
        ];
        // Each application has all of the routes, and each race takes some seconds.
        $some = [
            'slim' => ['cancel'], 'codeigniter' => ['cancel', 'register'], 'cakephp' => ['cancel', 'edit', 'register'], 'laminas' => ['register'],
            'mezzio' => ['edit', 'register'], 'yii2' => ['edit'], 'yii3' => ['cancel', 'edit'],
        ];
        foreach (getenv('TLA_PHP_ALL_RACES') === false ? $some : array_fill_keys(self::NAMES, array_keys($races)) as $app => $names) {
            foreach ($names as $name) {
                yield "{$app} {$name}" => [$app, ...$races[$name]];
            }
        }
    }

    #[DataProvider('provideOtherRaces')]
    public function testFindsAnotherRace(string $app, string $wrong, string $right, string $property): void
    {
        $this->needApp($app);
        $this->checkRace($app, $wrong, $right, $property);
    }

    private function checkRace(string $app, string $wrong, string $right, string $property): void
    {
        $directory = realpath(self::APPS . '/frameworks');
        $said = $this->runScenarios(self::APPS . "/built/{$app}", <<<PHP
            trait Shop
            {
                public function setUp(): void
                {
                    Model::schema('{$directory}/schema.sql');
                    foreach (require '{$directory}/rows.php' as [\$table, \$row]) {
                        Model::insert(\$table, \$row);
                    }
                }
                #[AtEnd] public function isTrue(): bool { return {$property}; }
            }
            #[Scenario] final class Wrong { use Shop; #[Process(times: 2)] public function send(App \$app): void { \$app->{$wrong}; } }
            #[Scenario] final class Right { use Shop; #[Process(times: 2)] public function send(App \$app): void { \$app->{$right}; } }
            PHP);
        self::assertStringContainsString('Not true when everything has finished: Wrong::isTrue()', $said['Wrong']);
        self::assertStringContainsString('No error found in Right', $said['Right']);
    }

    private function needApp(string $app): void
    {
        if (!is_dir(self::APPS . "/built/{$app}/vendor")) {
            self::markTestSkipped("php scripts/make-framework-apps.php {$app} installs this application");
        }
    }
}
