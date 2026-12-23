<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/** An ordinary shop of Laravel, with factories, batches, Redis and files: which of its scenarios have a bug, and which do not. */
final class LaravelShopTest extends TestCase
{
    /** @return iterable<string, array{string, string, int}> */
    public static function provideScenarios(): iterable
    {
        $found = [
            'Shop' => ['OversellWithFactories' => 12, 'LockedWithFactories' => 0],
            'Batches' => ['ImportBatch' => 0, 'ImportBatchFails' => 0],
            'RedisRaces' => ['SeatBySetLookup' => 12, 'SeatBySetAdd' => 0, 'VisitsReadAndWrite' => 12, 'VisitsByIncrement' => 0, 'ListConsumed' => 0, 'ListCapped' => 12, 'WindowLimit' => 12, 'TransactionCounts' => 0],
            'Pages' => ['LoginAndEdit' => 0, 'AvatarLeavesAFile' => 12],
            'StorageRaces' => ['AppendLosesALine' => 12, 'OneFileEach' => 0, 'CheckThenPut' => 12],
        ];
        foreach ($found as $file => $scenarios) {
            foreach ($scenarios as $name => $exitCode) {
                yield "{$file}/{$name}" => [$file, $name, $exitCode];
            }
        }
    }

    #[DataProvider('provideScenarios')]
    public function testFindsWhatIsWrongAndNothingElse(string $file, string $name, int $exitCode): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $actual = (new Application($stdout, $stderr))->run(['php', __DIR__ . "/../fixtures/scenarios/laravel-shop/scenarios/{$file}.php", '--class', $name]);
        self::assertSame($exitCode, $actual, stream_get_contents($stdout, offset: 0) . stream_get_contents($stderr, offset: 0));
    }

    public function testSaysThatFakerMakesUpItsValues(): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        (new Application($stdout, $stderr))->run(['php', __DIR__ . '/../fixtures/scenarios/laravel-shop/scenarios/Shop.php', '--class', 'LockedWithFactories']);
        self::assertStringContainsString('Faker makes up its values here from tokens', (string) stream_get_contents($stdout, offset: 0));
    }
}
