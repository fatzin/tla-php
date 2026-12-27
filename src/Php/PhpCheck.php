<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Api\InvalidOptions;
use TlaPhp\Api\Problem;
use TlaPhp\Api\Report as ApiReport;
use TlaPhp\Api\Result;
use TlaPhp\Api\Step;
use TlaPhp\Api\Verdict;
use TlaPhp\Error\TlaError;
use TlaPhp\Php\Run\Budget;
use TlaPhp\Php\Run\Glob;
use TlaPhp\Php\Run\Objects\LooseFunctions;
use TlaPhp\Php\Run\Objects\ObjectChecker;
use TlaPhp\Php\Run\Objects\ObjectReport;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\ScenarioReport;

/**
 * What `tla php` and `Tla::checkPhp()` both do: runs the scenarios in a file or directory in every
 * order; a class without #[Scenario] is translated to TLA+ and checked, or its code is run.
 */
final class PhpCheck
{
    private const int MAX_STATES = 200_000;
    private const string WARNING = 'WARNING: ';

    /** Whether the results are of scenarios, of which there may be several. Known when run() gave the first one. */
    private bool $isOfScenarios = false;

    /**
     * @param array<string, string|int|bool> $settings of scenarios, over those of their attributes
     * @param list<string> $scenarioOptions the options given that only scenarios have, as the command line names them
     * @param list<string> $classOptions those that only classes have
     * @param (\Closure(string): void)|null $onProgress
     */
    public function __construct(
        private readonly string $path,
        private readonly ?string $class = null,
        private readonly ?string $project = null,
        private readonly array $settings = [],
        private readonly ?int $maxStates = null,
        private readonly ?int $maxSeconds = null,
        private readonly bool $findStuck = false,
        private readonly int $workers = 1,
        private readonly array $scenarioOptions = [],
        private readonly array $classOptions = [],
        private readonly ?\Closure $onProgress = null,
    ) {
        // Always, as another check may have run in this process.
        Budget::$seconds = $maxSeconds;
    }

    /** The directory of an application, or null when it is not one. */
    public static function findProject(string $directory): ?string
    {
        $path = realpath($directory);
        return $path === false || (!is_file("{$path}/composer.json") && Glob::any("{$path}/*.php", "{$path}/*/*.php") === []) ? null : $path;
    }

    /**
     * Each result, as soon as it is known.
     *
     * @return iterable<Result>
     * @throws InvalidOptions
     */
    public function run(): iterable
    {
        try {
            $scenarios = $this->findScenarios();
            if ($scenarios === null) {
                $report = $this->runClass(false);
                yield is_array($report) ? throw new \LogicException('Only a specification was made') : $this->describe($report);
                return;
            }
        } catch (TlaError $error) {
            yield $this->refuse($this->path, $error);
            return;
        }
        $this->isOfScenarios = true;
        foreach ($scenarios->run() as $name => $report) {
            yield $report instanceof TlaError ? $this->refuse((string) $name, $report) : $this->describe($report);
        }
    }

    /** @param list<Result> $results all of run() */
    public function collect(array $results): ApiReport
    {
        return new ApiReport($results, $this->isOfScenarios);
    }

    /**
     * The specification of a class. The code may fail before there is one, and then this is the result.
     *
     * @return Result|array{string, string, string, list<string>, list<string>} the name of the module, the module, its configuration, notes, and what is not in the model
     * @throws InvalidOptions
     * @throws TlaError
     */
    public function translate(): Result|array
    {
        if ($this->findScenarios() !== null) {
            throw new \LogicException('--write is only for classes');
        }
        $found = $this->runClass(true);
        return is_array($found) ? $found : $this->describe($found);
    }

    /** The scenarios to run, or null when there is a class to check. */
    private function findScenarios(): ?ScenarioRunner
    {
        $scenarios = new ScenarioRunner($this->path, $this->class, $this->settings, $this->maxStates ?? self::MAX_STATES, $this->onProgress, $this->project);
        if ($scenarios->hasScenarios() || is_dir($this->path)) {
            if ($this->classOptions !== []) {
                throw new InvalidOptions("{$this->classOptions[0]} is for classes that are translated to TLA+, not for scenarios.");
            }
            return $scenarios->hasScenarios() ? $scenarios : throw new InvalidOptions("There is no class with #[Scenario] in {$this->path}.");
        }
        return $this->scenarioOptions === [] ? null : throw new InvalidOptions("{$this->scenarioOptions[0]} is for scenarios, and there is no class with #[Scenario] in {$this->path}.");
    }

    /**
     * @param bool $isTranslated whether only the specification is wanted
     * @return array{string, string, string, list<string>, list<string>}|Report|ObjectReport
     */
    private function runClass(bool $isTranslated): array|Report|ObjectReport
    {
        if ($this->class === null && LooseFunctions::find(new Program($this->path), $this->path) !== null) {
            return $this->runObjects(null, $isTranslated);
        }
        try {
            $translation = Translator::translate($this->path, $this->class);
        } catch (TranslationFailure|PhpSourceError $failure) {
            return $this->runObjects($failure, $isTranslated);
        }
        if ($isTranslated) {
            return [$translation->moduleName, $translation->module, $translation->config, $translation->notes, $translation->skipped];
        }
        if ($this->maxStates !== null) {
            throw new InvalidOptions("--max-states is for code that is run, and {$this->path} has an exact translation, whose states are all explored.");
        }
        return (new ClassChecker($translation, $this->findStuck, $this->workers, $this->onProgress, $this->maxSeconds))->run();
    }

    /**
     * Checks a class without an exact translation, or functions, by running the code in the interpreter.
     *
     * @return array{string, string, string, list<string>, list<string>}|ObjectReport
     */
    private function runObjects(TranslationFailure|PhpSourceError|null $failure, bool $isTranslated): array|ObjectReport
    {
        if ($failure !== null && $failure->getExitCode() !== 255) {
            throw $failure;
        }
        $first = $failure instanceof TranslationFailure ? $failure->errors[0] : $failure;
        return ObjectChecker::check(
            $this->path,
            $this->class,
            $this->findStuck,
            $this->maxStates ?? self::MAX_STATES,
            $first === null ? null : "line {$first->phpLine}: {$first->reason}",
            $this->onProgress,
            static fn (ObjectChecker $checker) => $isTranslated ? $checker->translate() : $checker->run(),
        );
    }

    // The results

    private function describe(Report|ObjectReport|ScenarioReport $report): Result
    {
        $data = $report->toArray();
        $warnings = self::findWarnings($data);
        $steps = $report instanceof ScenarioReport
            ? array_map(static fn (array $step) => new Step($step['process'], $step['what'], $step['result'], $step['file'], $step['line'], $step['changes']), $report->trace)
            : $report->getSteps();
        return new Result(
            $data['scenario'] ?? $data['class'],
            Verdict::of($data['exitCode'], $warnings),
            $data['exitCode'],
            $data['problem'] === null ? [] : [new Problem($data['problem']['message'], $data['problem']['file'], $data['problem']['line'])],
            $steps,
            $data['loop']['backToStep'] ?? null,
            $warnings,
            $data['notes'],
            $data['states']['distinct'],
            $data['states']['generated'],
            $report->toText(),
            $data,
        );
    }

    /**
     * Why it says less than it seems to that nothing was found.
     *
     * @param array<string, mixed> $data of `--json`
     * @return list<string>
     */
    private static function findWarnings(array $data): array
    {
        $warnings = [];
        foreach ($data['neverFinished'] as $method) {
            $warnings[] = "{$method} threw every time, and never did its work";
        }
        if (($data['nothingChanged'] ?? false) === true) {
            $warnings[] = Report::NOTHING_CHANGED;
        }
        foreach ($data['alwaysRefused'] ?? [] as $method => ['status' => $status, 'request' => $request]) {
            $warnings[] = "{$request} in {$method} answered {$status} every time, so it never did its work";
        }
        if ($data['checked'] === [] && ($data['serial'] ?? false) === false) {
            $warnings[] = 'There is no rule to check: only errors of PHP were looked for';
        }
        foreach ($data['exitCode'] === 0 ? $data['notChecked'] ?? [] : [] as $rule) {
            $warnings[] = "{$rule} was not checked";
        }
        foreach ($data['notes'] as $note) {
            $at = strpos($note, self::WARNING);
            if ($at !== false) {
                $warnings[] = substr($note, 0, $at) . substr($note, $at + strlen(self::WARNING));
            }
        }
        return $warnings;
    }

    /** The result for what cannot be checked. */
    public function refuse(string $name, TlaError $error): Result
    {
        $errors = match (true) {
            $error instanceof TranslationFailure => $error->errors,
            $error instanceof PhpSourceError => [$error],
            default => [],
        };
        $problems = $errors === [] ? [new Problem($error->getMessage())] : array_map(static fn (PhpSourceError $error) => new Problem($error->reason, $error->phpFile, $error->phpLine), $errors);
        $exitCode = $error->getExitCode();
        return new Result($name, Verdict::of($exitCode, []), $exitCode, $problems, [], null, [], [], 0, 0, ($this->isOfScenarios ? "{$name} was not run.\n" : '') . "{$error->getMessage()}\n", ($this->isOfScenarios ? ['scenario' => $name] : []) + [
            'status' => $exitCode === 150 ? 'syntax-error' : 'not-translated',
            'exitCode' => $exitCode,
            'errors' => array_map(static fn (Problem $problem) => ['message' => $problem->message, 'file' => $problem->file, 'line' => $problem->line], $problems),
        ]);
    }
}
