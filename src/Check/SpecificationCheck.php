<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Api\Problem;
use TlaPhp\Api\Report;
use TlaPhp\Api\Result;
use TlaPhp\Api\Step;
use TlaPhp\Api\Verdict;
use TlaPhp\Cli\Application;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;
use TlaPhp\Php\CheckerOutput;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Span;

/** What `tla check` and `Tla::checkSpecification()` both do: reads a specification and searches its states. */
final class SpecificationCheck
{
    private ?Model $model = null;

    public function __construct(
        private readonly string $file,
        private readonly ?string $config,
        private readonly ?bool $checkDeadlock,
        private readonly int $workers,
        private readonly ?Simulation $simulation,
        private readonly int $seed,
        private readonly CheckOptions $options,
    ) {
    }

    /**
     * @param \Closure(string): void $output receives each line of the report
     * @param \Closure(string): void $print receives what the specification prints
     * @param (\Closure(Model): void)|null $onRead called instead of printing the first line, when the modules were read
     * @throws TlaError when the specification or its configuration cannot be used
     */
    public function run(\Closure $output, \Closure $print, ?\Closure $onRead = null): CheckResult
    {
        $needsExtents = $this->options->coverage !== null || $this->options->dump !== null || $this->options->traceFiles !== [] || $this->options->isTool;
        $this->model = Model::load($this->file, $this->config, $print, $needsExtents ? new Extents() : null);
        $this->model->evaluator->randomness = new Randomness($this->seed);
        $onRead === null
            ? $output('TLA-PHP ' . Application::VERSION . ', checking ' . $this->model->module->name . " with seed {$this->seed} (a TLC-compatible model checker)")
            : $onRead($this->model);
        return (new ModelChecker($this->model, $output, $this->checkDeadlock, $this->workers, $this->simulation, $this->options))->run();
    }

    /**
     * The same, with the outcome as an object.
     *
     * @param (\Closure(string): void)|null $onProgress
     */
    public function report(?\Closure $onProgress): Report
    {
        $lines = [];
        $read = new CheckerOutput($onProgress);
        $isWhole = false;
        $output = static function (string $line) use (&$lines, &$isWhole, $read): void {
            $lines[] = $line;
            $isWhole = $isWhole || str_starts_with($line, 'Model checking completed.');
            $read->add($line);
        };
        try {
            $result = $this->run($output, static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $exitCode = $result->exitCode;
            $problems = array_map($this->locate(...), $read->errors);
        } catch (TlaError $error) {
            $result = new CheckResult($error->getExitCode(), 0, 0, 0, 0);
            $exitCode = $error->getExitCode();
            $problems = [$this->locate($error->getMessage())];
            $lines[] = $error->getMessage();
        }
        $checked = $this->describeRules();
        $warnings = $read->warnings;
        if ($exitCode === 0 && $checked === []) {
            $warnings[] = 'There is no rule to check: no invariant, no property, no assumption, no postcondition, and deadlocks are allowed';
        }
        $verdict = Verdict::of($exitCode, $warnings);
        if ($exitCode === 0 && (!$isWhole || $this->simulation !== null || $this->model?->evaluator->isStopRequested === true)) {
            // TLC ends with 0 all the same.
            $verdict = Verdict::Incomplete;
            $problems = [new Problem('Not finished: not every state was looked at. No error was found in those that were, which proves nothing about the rest')];
        }
        $steps = $this->readSteps($read);
        $name = $this->model === null ? $this->file : $this->model->module->name;
        return new Report([new Result($name, $verdict, $exitCode, $problems, $steps, $read->loopsTo, $warnings, [], $result->distinct, $result->generated, implode("\n", $lines) . "\n", [
            'status' => $verdict->value,
            'exitCode' => $exitCode,
            'specification' => $name,
            'file' => $this->file,
            'problems' => array_map(get_object_vars(...), $problems),
            'trace' => array_map(static fn (Step $step, array $state) => ['action' => $step->action, 'file' => $step->file, 'line' => $step->line, 'changes' => $step->changes, 'variables' => (object) $state], $steps, array_column($read->states, 1)),
            'backToStep' => $read->loopsTo,
            'warnings' => $warnings,
            'checked' => $checked,
            'seed' => $this->seed,
            'states' => ['distinct' => $result->distinct, 'generated' => $result->generated, 'depth' => $result->depth],
        ])], false);
    }

    /** Takes the place out of a message that starts with it, or finds where the rule that it names is defined. */
    private function locate(string $message): Problem
    {
        if (preg_match('/^(\S.*?\.(?:tla|cfg)):(\d+)(?::\d+)?: (.*)$/s', $message, $match) === 1) {
            return new Problem($match[3], $match[1], (int) $match[2]);
        }
        $span = preg_match('/^(?:Invariant|Property|Action property|Temporal property) (\w+) (?:is|was) violated/', $message, $match) === 1 ? $this->findDefinition($match[1]) : null;
        return new Problem($message, $span?->file, $span?->line);
    }

    private function findDefinition(string $name): ?Span
    {
        $entry = $this->model?->root->entries[$name] ?? null;
        return $entry instanceof DefinedOperator ? $entry->definition->span : null;
    }

    /** @return list<Step> */
    private function readSteps(CheckerOutput $read): array
    {
        $steps = [];
        $before = [];
        foreach ($read->states as [$label, $state]) {
            $action = trim($label, '<>');
            $file = $line = null;
            // <Inc(1) line 9, col 5 of module Counter>
            if (preg_match('/^(.*) line (\d+), col \d+ of module (.+)$/s', $action, $match) === 1) {
                [, $action, $line, $module] = $match;
                foreach ($this->model?->getLoader()->getModules() ?? [] as $one) {
                    $file ??= Extents::moduleOf($one->span) === $module ? $one->span->file : null;
                }
            }
            $steps[] = new Step(null, $action, null, $file, $file === null ? null : (int) $line, Step::compare($before, $state));
            $before = $state;
        }
        return $steps;
    }

    /** @return list<string> what an error would have been found by */
    private function describeRules(): array
    {
        $config = $this->model?->config;
        if ($this->model === null || $config === null) {
            return [];
        }
        $hasStates = $config->specification !== null || $config->next !== null;
        return [
            ...($this->model->root->assumptions === [] ? [] : ['the assumptions']),
            ...($hasStates ? [
                ...array_map(static fn (string $name) => "the invariant {$name}", [...$config->invariants, ...$this->options->invariants]),
                ...array_map(static fn (string $name) => "the property {$name}", $config->properties),
                ...($config->postcondition === null ? [] : ["the postcondition {$config->postcondition}"]),
                ...($this->checkDeadlock ?? $config->checkDeadlock ?? true ? ['no deadlock'] : []),
            ] : []),
        ];
    }
}
