<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AsksPages.php';

/**
 * An application without a framework, with pages, sessions, mysqli and global variables, answers scenarios as it
 * answered the web server of PHP with MySQL: see scripts/run-on-plain-app.php.
 */
final class PlainAppTest extends TestCase
{
    use AsksPages;

    private const string APP = __DIR__ . '/../fixtures/apps/plain-shop';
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
        $this->checkAnswers(self::APP, self::APP, self::APP . '/answers.json', $name, ['users', 'products', 'coupons', 'redemptions']);
    }

    /** Two requests with one coupon: both read it before either writes. */
    public function testFindsTheRaceOfTwoRequests(): void
    {
        $scenario = <<<'PHP'
            #[Scenario] final class OneCoupon
            {
                public function setUp(): void
                {
                    Model::schema('schema.sql');
                    foreach (require \TlaPhp\root() . '/rows.php' as [$table, $row]) {
                        Model::insert($table, $row);
                    }
                }
                #[Process(times: 2)] public function redeem(App $app): void
                {
                    $app->as(['user_id' => USER])->submit('/redeem.php', ['code' => 'WELCOME']);
                }
                #[Invariant] public function isUsedOnce(): bool { return Model::rows('coupons')[0]['used'] <= 1; }
            }
            PHP;
        $text = $this->runScenario(self::APP, str_replace('USER', '1', $scenario));
        self::assertStringContainsString('Invariant violated: OneCoupon::isUsedOnce()', $text);
        self::assertStringContainsString('includes/Coupons.php', $text);
    }

    /** Without the reason, a table that is not there looks like a mistake of the scenario. */
    public function testSaysWhyTheMigrationsDidNotRun(): void
    {
        $said = $this->runScenario((string) realpath(__DIR__ . '/../fixtures/apps/broken-console'), <<<'PHP'
            #[Scenario] final class OneRow
            {
                public function setUp(): void { \TlaPhp\Php\Rows::add('products'); }
                #[Process] public function client(App $app): void { $app->get('/index.php'); }
            }
            PHP);
        self::assertStringContainsString('found no table products', $said);
        self::assertStringContainsString('The migrations did not all run: There is no module gii', $said);
    }
}
