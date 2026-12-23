<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Program;

/** The interpreter prints what PHP prints for the same program. */
final class InterpreterFidelityTest extends TestCase
{
    /** Programs with syntax that older versions of PHP do not have. */
    private const array NEEDS = ['hooks.php' => 80400, 'numbers.php' => 80400];

    /** @return iterable<string, array{string}> */
    public static function providePrograms(): iterable
    {
        foreach (glob(__DIR__ . '/../fixtures/php-run/*.php') ?: [] as $file) {
            yield basename($file) => [(string) realpath($file)];
        }
    }

    #[DataProvider('providePrograms')]
    public function testPrintsTheSame(string $file): void
    {
        if (PHP_VERSION_ID < (self::NEEDS[basename($file)] ?? 0)) {
            self::markTestSkipped('This PHP cannot run it to compare');
        }
        $namespace = preg_match('/^namespace (\w+)/m', (string) file_get_contents($file), $match) === 1 ? "{$match[1]}\\" : '';
        // The interpreter runs as with php.ini-production, which keeps arguments out of exceptions: that decides when objects are gone, and what UnhandledMatchError says.
        exec(escapeshellarg(PHP_BINARY) . ' -d zend.exception_ignore_args=1 -d display_errors=1 -d html_errors=0 -d error_reporting=8191 -r ' . escapeshellarg("require '{$file}'; {$namespace}main();") . ' 2>&1', $expected, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $expected));

        $program = new Program($file);
        $interpreter = new Interpreter($program, new Plain());
        $main = $program->findFunction("{$namespace}main");
        self::assertNotNull($main);
        $interpreter->guard(static fn () => $interpreter->call($main, []));
        self::assertSame($expected, explode("\n", rtrim($interpreter->output, "\n")));
    }
}
