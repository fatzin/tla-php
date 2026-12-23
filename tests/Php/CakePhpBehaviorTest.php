<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\ScenarioRunner;

/**
 * What CakePHP 5.4 does, statement by statement: every file of cakephp/behavior/checks/ has assertions that were run
 * on the real framework (cake/fixture-run.php of the comparison) and pass there. A failure here is a stand-in that has
 * gone wrong, never an expectation to change.
 */
final class CakePhpBehaviorTest extends TestCase
{
    private const string BEHAVIOR = __DIR__ . '/../fixtures/scenarios/cakephp/behavior/checks';

    /** @return iterable<string, array{string, string}> */
    public static function provideChecks(): iterable
    {
        foreach (glob(self::BEHAVIOR . '/*.php') ?: [] as $file) {
            yield basename($file, '.php') => [$file, basename($file, '.php')];
        }
    }

    #[DataProvider('provideChecks')]
    public function testAgreesWithTheRealFramework(string $file, string $class): void
    {
        foreach ((new ScenarioRunner($file, $class, [], 20_000, null))->run() as $report) {
            if ($report instanceof \Throwable) {
                throw $report;
            }
            self::assertSame('ok', $report->status, $report->toText());
            self::assertSame(0, $report->exitCode);
            self::assertNotSame([], $report->properties);

            return;
        }
        self::fail("There is no scenario {$class}");
    }
}
