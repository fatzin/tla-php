<?php

declare(strict_types=1);

namespace TlaPhp\PHPUnit;

use PHPUnit\Framework\Assert;
use TlaPhp\Cli\Application;

/**
 * For a test case of PHPUnit: checks a scenario, a class or a file of functions as
 * `tla php` does. The code is interpreted, so none of it is loaded into the tests.
 */
trait ChecksEveryOrder
{
    /**
     * Fails with the report, and its steps, when `tla php` does not end with 0.
     *
     * @param string $file a PHP file, or a directory with scenarios
     * @param string ...$options those of `tla php`, such as `'--crashes', '1'`
     */
    protected static function assertHoldsInEveryOrder(string $file, string ...$options): void
    {
        [$exitCode, $report] = self::runTlaPhp($file, ...$options);
        Assert::assertSame(0, $exitCode, $report);
    }

    /**
     * @return array{int, string} the exit code and the report
     */
    protected static function runTlaPhp(string $file, string ...$options): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        if ($output === false || $errors === false) {
            throw new \RuntimeException('Cannot open php://memory');
        }
        // The command raises the limit for itself.
        $limit = (string) ini_get('memory_limit');
        try {
            $exitCode = (new Application($output, $errors))->run(['php', $file, ...array_values($options)]);
        } finally {
            @ini_set('memory_limit', $limit);
        }
        $report = stream_get_contents($output, offset: 0) . ($exitCode === 0 ? '' : stream_get_contents($errors, offset: 0));
        return [$exitCode, $report];
    }
}
