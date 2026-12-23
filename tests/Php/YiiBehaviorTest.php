<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/**
 * Yii 2.0.56 and Yii 3 (db 2.1, active-record 1.1, mutex 1.1, cache 3.2), statement by statement: every scenario of
 * tests/fixtures/scenarios/{yii2,yii3}/behavior/Checks.php is made of checks that also ran on the real framework (MySQL 8.4) and answered the same;
 * the validators of Yii 2 are those of its source, and a rule or an option that is not modelled is refused by name.
 */
final class YiiBehaviorTest extends TestCase
{
    private static function run_(string $framework, string $file, string $class): ScenarioReport
    {
        foreach ((new ScenarioRunner(__DIR__ . "/../fixtures/scenarios/{$framework}/{$file}", $class, [], 20_000, null))->run() as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        }
        self::fail("There is no scenario {$class} in {$file}");
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideBehavior(): iterable
    {
        foreach (['yii2', 'yii3'] as $framework) {
            foreach (glob(__DIR__ . "/../fixtures/scenarios/{$framework}/behavior/*.php") ?: [] as $file) {
                preg_match_all('/^final class (\w+) extends /m', (string) file_get_contents($file), $found);
                foreach ($found[1] as $class) {
                    yield "{$framework} {$class}" => [$framework, 'behavior/' . basename($file), $class];
                }
            }
        }
    }

    #[DataProvider('provideBehavior')]
    public function testAnswersAsTheFrameworkDoes(string $framework, string $file, string $class): void
    {
        $report = self::run_($framework, $file, $class);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame(0, $report->exitCode);
        self::assertNotSame([], $report->properties);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideRefusals(): iterable
    {
        yield 'a rule' => ['RefusedUrl', "The rule 'url' is not modelled"];
        yield 'another rule' => ['RefusedDate', "The rule 'date' is not modelled"];
        yield 'an option of a rule' => ['RefusedEncoding', "The option 'encoding' of the rule 'string' is not modelled"];
    }

    #[DataProvider('provideRefusals')]
    public function testRefusesWhatIsNotModelledByItsName(string $class, string $message): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage($message);
        self::run_('yii2', 'refused/RefusedRules.php', $class);
    }
}
