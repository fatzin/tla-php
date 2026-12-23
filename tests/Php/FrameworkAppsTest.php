<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
            foreach (array_keys(require self::APPS . '/frameworks/cases.php') as $name) {
                yield "{$app} {$name}" => [$app, $name];
            }
        }
    }

    #[DataProvider('provideCases')]
    public function testAnswersAsPhpDoes(string $app, string $name): void
    {
        $this->needApp($app);
        $this->checkAnswers(self::APPS . "/built/{$app}", self::APPS . '/frameworks', self::APPS . "/frameworks/{$app}/answers.json", $name, ['products', 'sales']);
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
        self::assertStringContainsString('Not true when everything has finished: Last::isSoldOnce()', $this->race($app, 'take'));
        self::assertStringContainsString('No error found in Last', $this->race($app, 'take-safely'));
    }

    private function race(string $app, string $action): string
    {
        $directory = realpath(self::APPS . '/frameworks');
        return $this->runScenario(self::APPS . "/built/{$app}", <<<PHP
            #[Scenario] final class Last
            {
                public function setUp(): void
                {
                    Model::schema('{$directory}/schema.sql');
                    foreach (require '{$directory}/rows.php' as [\$table, \$row]) {
                        Model::insert(\$table, \$row);
                    }
                }
                #[Process(times: 2)] public function take(App \$app): void { \$app->submit('/products/2/{$action}', []); }
                #[AtEnd] public function isSoldOnce(): bool { return count(Model::rows('sales')) === 1; }
            }
            PHP);
    }

    private function needApp(string $app): void
    {
        if (!is_dir(self::APPS . "/built/{$app}/vendor")) {
            self::markTestSkipped("php scripts/make-framework-apps.php {$app} installs this application");
        }
    }
}
