<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Support;

use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Check\Simulation;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;
use TlaPhp\Syntax\Extents;

/** Checks a specification written in the test. */
trait ChecksSpecifications
{
    /**
     * @param array<string, string> $modules other modules, by name
     * @return array{CheckResult, string} the result and what was printed
     */
    private static function check(string $source, string $config = '', ?Simulation $simulation = null, array $modules = [], int $seed = 1, CheckOptions $options = new CheckOptions(), int $workers = 1): array
    {
        $directory = sys_get_temp_dir() . '/tla-php-test-' . bin2hex(random_bytes(6));
        mkdir($directory);
        preg_match('/MODULE\s+(\w+)/', $source, $match);
        $name = $match[1];
        foreach ([$name => $source] + $modules as $module => $text) {
            file_put_contents("{$directory}/{$module}.tla", $text);
        }
        file_put_contents("{$directory}/{$name}.cfg", $config);
        $lines = [];
        $output = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        try {
            $model = Model::load("{$directory}/{$name}.tla", null, $output, $options->coverage === null && $options->dump === null && $options->traceFiles === [] ? null : new Extents());
            $model->evaluator->randomness = new Randomness($seed);
            $result = (new ModelChecker($model, $output, null, $workers, $simulation, $options))->run();
        } finally {
            array_map(unlink(...), glob("{$directory}/*") ?: []);
            rmdir($directory);
        }
        return [$result, implode("\n", $lines)];
    }

    /** @param array{int, int, int, int} $expected exit code, generated, distinct, depth */
    private static function assertCounts(array $expected, CheckResult $result): void
    {
        self::assertSame($expected, [$result->exitCode, $result->generated, $result->distinct, $result->depth]);
    }

    /**
     * The value of each expression, printed.
     *
     * @param list<string> $expressions
     * @return list<string>
     */
    private static function valuesOf(array $expressions, string $extends, string $definitions = ''): array
    {
        $source = "---- MODULE Values ----\nEXTENDS TLC, {$extends}\n{$definitions}\n";
        foreach ($expressions as $expression) {
            $source .= "ASSUME PrintT({$expression})\n";
        }
        [, $output] = self::check("{$source}====\n");
        return array_slice(explode("\n", $output), 0, count($expressions));
    }
}
