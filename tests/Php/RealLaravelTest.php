<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/** What happened with Laravel itself, MySQL and Redis: see scripts/run-on-laravel.php. */
final class RealLaravelTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function scenarios(): iterable
    {
        $happened = [
            'SameMailOtherCase' => 0, 'CheckThenThrow' => 12, 'UnsignedWallet' => 0, 'NextNumber' => 12, 'NextNumberRetried' => 0, 'NextNumberRetriedInside' => 12,
            'StrictSum' => 12, 'LineOfDeleted' => 12, 'AddOnce' => 0, 'SwapSeats' => 12, 'ClaimSeat' => 0, 'CouponByLock' => 12, 'UpsertCounts' => 0, 'TooLong' => 12,
        ];
        foreach ($happened as $name => $exitCode) {
            yield $name => [$name, $exitCode];
        }
    }

    #[DataProvider('scenarios')]
    public function testSaysWhatHappens(string $name, int $exitCode): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $actual = (new Application($stdout, $stderr))->run(['php', __DIR__ . '/../fixtures/scenarios/fresh-laravel/scenarios/Fresh.php', '--class', $name]);
        self::assertSame($exitCode, $actual, stream_get_contents($stdout, offset: 0) . stream_get_contents($stderr, offset: 0));
    }
}
