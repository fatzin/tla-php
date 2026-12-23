<?php

declare(strict_types=1);

namespace TlaPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\CommandName;

/** The commands that `tla` tells the reader to run can be run as they are. */
final class CommandNameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function provideCalls(): iterable
    {
        yield 'in this repository' => ['bin/tla', 'php bin/tla'];
        yield 'from another directory' => ['/home/me/tla-php/bin/tla', 'php /home/me/tla-php/bin/tla'];
        yield 'installed for every project' => ['/opt/bin/tla', 'tla'];
        yield 'in a directory with a space' => ['/my code/tla', "php '/my code/tla'"];
    }

    #[DataProvider('provideCalls')]
    public function testIsHowItWasCalled(string $script, string $expected): void
    {
        self::assertSame($expected, CommandName::find($script, ['/usr/bin', '/opt/bin']));
    }

    public function testIsTheOneOfComposerInAProject(): void
    {
        $directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir("{$directory}/vendor/bin", 0777, true);
        touch($file = "{$directory}/vendor/bin/tla");
        chmod($file, 0755);
        try {
            self::assertSame($file, CommandName::find($file, []));
        } finally {
            unlink($file);
            rmdir("{$directory}/vendor/bin");
            rmdir("{$directory}/vendor");
            rmdir($directory);
        }
    }

    public function testTheCommandThatIsShownRuns(): void
    {
        $run = static fn (string $arguments) => (string) shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && XDEBUG_MODE=off ' . escapeshellarg(PHP_BINARY) . " {$arguments}");
        $shown = $run('bin/tla routes --project tests/fixtures/apps/plain-shop');
        self::assertSame(1, preg_match("~^     php (bin/tla new 'ANY /redeem\\.php' --project .*)$~m", $shown, $match), $shown);
        self::assertStringContainsString('#[Scenario', $run("{$match[1]} --stdout"));
    }
}
