<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/**
 * CodeIgniter 4.7.7, statement by statement: every scenario of tests/fixtures/scenarios/codeigniter/behavior was also run on the real framework
 * (its MySQLi driver on MySQL 8.4) and answered the same.
 */
final class CodeIgniterBehaviorTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/scenarios/codeigniter';

    private static function run_(string $file, string $class): ScenarioReport
    {
        foreach ((new ScenarioRunner(self::FIXTURES . "/{$file}", $class, [], 20_000, null))->run() as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        }
        self::fail("There is no scenario {$class} in {$file}");
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideBehavior(): iterable
    {
        foreach (glob(self::FIXTURES . '/behavior/*.php') ?: [] as $file) {
            preg_match_all('/^final class (\w+) extends /m', (string) file_get_contents($file), $found);
            foreach ($found[1] as $class) {
                yield basename($file, '.php') . " {$class}" => ['behavior/' . basename($file), $class];
            }
        }
    }

    #[DataProvider('provideBehavior')]
    public function testAnswersAsTheFrameworkDoes(string $file, string $class): void
    {
        $report = self::run_($file, $class);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame(0, $report->exitCode);
        self::assertNotSame([], $report->properties);
    }

    /** is_unique answers false in the second request, and this code reads only the exception of the key: both are welcomed. */
    public function testFindsTheRegistrationThatIgnoresTheAnswerOfInsert(): void
    {
        $report = self::run_('scenarios/RegisterScenario.php', 'RegisterScenario');
        self::assertSame('violation', $report->status, $report->toText());
        self::assertSame(12, $report->exitCode);
        self::assertStringContainsString('everyoneIsAnswered', (string) $report->violated);
        self::assertNotSame([], preg_grep('~Registrar\.php$~', array_filter(array_column($report->trace, 'file'))), $report->toText());
    }

    public function testPassesTheRegistrationThatLooksAtTheAnswer(): void
    {
        $report = self::run_('scenarios/RegisterScenario.php', 'RegisterCheckedScenario');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame(0, $report->exitCode);
        self::assertNotSame([], $report->properties);
    }
}
