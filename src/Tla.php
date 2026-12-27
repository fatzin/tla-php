<?php

declare(strict_types=1);

namespace TlaPhp;

use TlaPhp\Api\InvalidOptions;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Api\Report;
use TlaPhp\Api\SpecificationOptions;
use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\Simulation;
use TlaPhp\Check\SpecificationCheck;
use TlaPhp\Php\PhpCheck;
use TlaPhp\Php\SpecificationReport;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\SetValue;

/**
 * TLA-PHP for other programs: what the command line does, with the report as an object. It prints nothing, never ends
 * the program, and leaves its settings as they were. See docs/api.md.
 *
 * @api
 */
final class Tla
{
    private function __construct()
    {
    }

    /**
     * Checks a class or a file of functions, or runs the scenarios in a file or a directory, as `tla php` does.
     *
     * What is wrong with the code is in the report, also when it cannot be read.
     *
     * @param (\Closure(string): void)|null $onProgress receives a line now and then while a search is long
     * @throws InvalidOptions when an option cannot be used for what is there
     */
    public static function checkPhp(string $path, PhpOptions $options = new PhpOptions(), ?\Closure $onProgress = null): Report
    {
        $project = $options->project === null ? null : PhpCheck::findProject($options->project)
            ?? throw new InvalidOptions("project needs the directory of an application, the one with its composer.json or with its pages, not '{$options->project}'.");
        $settings = array_filter([
            'isolation' => $options->isolation === null ? null : str_replace('-', ' ', $options->isolation),
            'database' => $options->database,
            'crashes' => $options->crashes,
            'redeliveries' => $options->redeliveries,
            'failures' => $options->failures,
            'serial' => $options->serial ?: null,
        ], static fn (mixed $value) => $value !== null);
        $scenarioOptions = array_map(static fn (string $name) => "--{$name}", [...array_keys($settings), ...($project === null ? [] : ['project'])]);
        $classOptions = [...($options->stuck ? ['--stuck'] : []), ...($options->workers === null ? [] : ['--workers'])];
        return Host::run($options->memory, $onProgress, static function (?\Closure $onProgress) use ($path, $options, $project, $settings, $scenarioOptions, $classOptions): Report {
            $check = new PhpCheck($path, $options->class, $project, $settings, $options->maxStates, $options->maxSeconds, $options->stuck, self::countWorkers($options->workers ?? 1), $scenarioOptions, $classOptions, $onProgress);
            return $check->collect(iterator_to_array($check->run(), false));
        });
    }

    /**
     * Checks a specification in TLA+, as `tla check` does.
     *
     * @param (\Closure(string): void)|null $onProgress receives a line now and then while a search is long
     */
    public static function checkSpecification(string $path, SpecificationOptions $options = new SpecificationOptions(), ?\Closure $onProgress = null): Report
    {
        return Host::run($options->memory, $onProgress, static fn (?\Closure $onProgress) => (new SpecificationReport(new SpecificationCheck(
            $path,
            $options->config,
            $options->deadlock,
            self::countWorkers($options->workers),
            $options->simulate === null ? null : new Simulation($options->simulate, $options->depth),
            $options->seed ?? random_int(0, IntValue::MAX),
            new CheckOptions(maxDepth: $options->maxDepth, checksLiveness: $options->liveness, maxSetSize: $options->maxSetSize ?? SetValue::MAX_SIZE, invariants: $options->invariants),
        )))->run($onProgress));
    }

    /** A worker that cannot stop at once would run what the program does when it ends. The result is the same with one. */
    private static function countWorkers(int $workers): int
    {
        return function_exists('posix_kill') ? $workers : 1;
    }
}
