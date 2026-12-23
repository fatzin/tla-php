<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/**
 * Two small applications written without looking at how `tla php` works, with the
 * right answer for each scenario decided before it was run.
 */
final class ReviewScenariosTest extends TestCase
{
    /** @return iterable<string, array{string, string, int}> */
    public static function scenarios(): iterable
    {
        $expected = [
            'laravel' => [
                'Naive' => 12, 'InTransaction' => 12, 'Locked' => 0, 'LockedAfterRead' => 12, 'Conditional' => 0, 'Optimistic' => 0,
                'Transfers' => 0, 'Leads' => 12, 'Users' => 0, 'Likes' => 12, 'LikesAtomic' => 0, 'OnCall' => 12, 'OnCallSerializable' => 0,
                'Stale' => 12,
            ],
            'symfony' => [
                'Plain' => 12, 'Locked' => 0, 'Versioned' => 0, 'Inside' => 12, 'After' => 0, 'AfterCrash' => 12, 'Twice' => 12, 'TwiceSafely' => 0,
            ],
        ];
        foreach ($expected as $framework => $scenarios) {
            foreach ($scenarios as $name => $exitCode) {
                yield "{$framework} {$name}" => [$framework, $name, $exitCode];
            }
        }
    }

    #[DataProvider('scenarios')]
    public function testGivesTheRightAnswer(string $framework, string $name, int $exitCode): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $actual = (new Application($stdout, $stderr))->run(['php', __DIR__ . "/../fixtures/scenarios/review-{$framework}/scenarios/All.php", '--class', $name]);
        self::assertSame($exitCode, $actual, stream_get_contents($stdout, offset: 0) . stream_get_contents($stderr, offset: 0));
    }
}
