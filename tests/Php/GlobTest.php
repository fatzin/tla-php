<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\Glob;

final class GlobTest extends TestCase
{
    public function testGivesWhatFitsOnePatternAfterTheOther(): void
    {
        self::assertSame([__DIR__ . '/ReplayTest.php', __DIR__ . '/DiskTest.php'], Glob::any(__DIR__ . '/Repl*Test.php', __DIR__ . '/nothing*', __DIR__ . '/Disk*Test.php'));
        self::assertSame([], Glob::any());
    }

    /** PHP on Alpine Linux and in WebAssembly does not have the constant, and stops where it is used. */
    public function testNobodyElseUsesTheBraces(): void
    {
        $users = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains((string) file_get_contents($file->getPathname()), 'GLOB_BRACE')) {
                $users[] = $file->getFilename();
            }
        }
        self::assertSame(['Glob.php'], $users);
    }
}
