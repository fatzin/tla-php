<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\TestCase;
use TlaPhp\Php\ProjectTests;

/** `tla tests`: from the feature tests of a project to two of the same request that get in each other's way. */
final class ProjectTestsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';
    private const string APP = __DIR__ . '/../fixtures/apps/laravel-shop';

    /** The test takes the last cup, once. Two of the same request both get it. */
    public function testFindsTheRaceThatATestOfTheProjectDoesNotSee(): void
    {
        $said = $this->tla(['--filter', 'ShopTest'], 0);

        self::assertStringContainsString('3 tests that may send a request that changes something.', $said);
        self::assertMatchesRegularExpression('~^LOOK     POST /api/products/1/take  tests/Feature/ShopTest\.php:28\n         in this order only: POST /api/products/1/take: 200\n         only one after the other: POST /api/products/1/take: 409 sold out$~m', $said);
        self::assertStringContainsString("They got in each other's way", $said);
        // The second request of a test comes after the first one and what the test asserts of it.
        self::assertStringContainsString("ok       POST /api/orders  tests/Feature/ShopTest.php:40\n", $said);
        self::assertStringContainsString("ok       POST /api/orders/1/pay  tests/Feature/ShopTest.php:40\n", $said);
        self::assertStringContainsString('1 to look at, 2 where the order makes no difference', $said);
    }

    /** What the application refuses is no result, so each test with such a request is tried, up to three times. */
    public function testSaysWhenTheApplicationRefuses(): void
    {
        $said = $this->tla([self::APP . '/tests/Feature/PriceTest.php'], 0);

        self::assertStringContainsString("refused  PUT /api/products/1  tests/Feature/PriceTest.php:11\n         answered 401 every time: Unauthenticated.\n", $said);
    }

    public function testGivesTheResultAsJson(): void
    {
        $result = json_decode($this->tla(['--json', '--filter', 'last_one'], 0), true, 512, JSON_THROW_ON_ERROR);

        self::assertCount(1, $result['requests']);
        [$request] = $result['requests'];
        self::assertSame(['POST /api/products/1/take', 'look', 'violation'], [$request['request'], $request['status'], $request['report']['status']]);
        self::assertSame(['here' => ['POST /api/products/1/take: 200'], 'there' => ['POST /api/products/1/take: 409 sold out']], $request['report']['differences']);
    }

    /** With no time for every order, it says with how many switches from one to the other all of them were tried. */
    public function testSaysHowFarItCame(): void
    {
        $said = $this->tla(['--filter', 'an_order_is_paid', '--max-states', '60'], 0);

        self::assertMatchesRegularExpression('/^partly   POST .*\n         no error in \d+ states, (?:which are not even one after the other|and in no order with )/m', $said);
        self::assertStringContainsString('--max-states and --max-seconds try more', $said);
    }

    public function testReadsTheTestsThatSendRequests(): void
    {
        $root = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir("{$root}/tests/Feature", 0o777, true);
        $files = [
            'composer.json' => '{"autoload-dev": {"psr-4": {"Tests\\\\": "tests/"}}}',
            'phpunit.xml' => '<phpunit><php><env name="MAIL_MAILER" value="array"/><env name="DB_CONNECTION" value="sqlite"/><server name="CACHE_STORE" value="array"/></php></phpunit>',
            'tests/Feature/OneTest.php' => <<<'PHP'
                <?php
                namespace Tests\Feature;
                class OneTest extends \Tests\TestCase
                {
                    public function test_reads() { $this->getJson('/a'); }
                    public function test_writes() { $this->postJson('/a'); }
                    /** @test */
                    public function it_deletes() { $this->delete('/a'); }
                    public function helper() { $this->post('/a'); }
                }
                PHP,
            'tests/Feature/PestTest.php' => "<?php\nit('writes', function () { \$this->post('/a'); });\n",
        ];
        foreach ($files as $name => $text) {
            file_put_contents("{$root}/{$name}", $text);
        }
        try {
            $tests = new ProjectTests($root);
            $tests->find(null);

            self::assertSame(['test_writes', 'it_deletes'], array_column($tests->sending, 'method'));
            self::assertSame(3, $tests->count);
            self::assertCount(1, $tests->pest);
            // The models of the database and the cache stay what .env says, which is what production has.
            self::assertSame(['MAIL_MAILER' => 'array'], array_intersect_key($tests->readEnvironment(), ['MAIL_MAILER' => 1, 'DB_CONNECTION' => 1, 'CACHE_STORE' => 1]));
        } finally {
            foreach (array_keys($files) as $name) {
                unlink("{$root}/{$name}");
            }
            rmdir("{$root}/tests/Feature");
            rmdir("{$root}/tests");
            rmdir($root);
        }
    }

    /** @param list<string> $arguments */
    private function tla(array $arguments, int $expected): string
    {
        if (!is_dir(self::APP . '/vendor/phpunit')) {
            self::markTestSkipped('Run composer install --no-scripts in tests/fixtures/apps/laravel-shop');
        }
        $process = proc_open([PHP_BINARY, self::ROOT . '/bin/tla', 'tests', '--project', self::APP, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::APP, ['XDEBUG_MODE' => 'off'] + getenv());
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame($expected, proc_close($process), $said . $errors);
        return $said;
    }
}
