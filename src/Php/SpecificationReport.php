<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Api\Problem;
use TlaPhp\Api\Report as ApiReport;
use TlaPhp\Api\Result;
use TlaPhp\Api\Step;
use TlaPhp\Api\Verdict;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\SpecificationCheck;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Span;

/** Checks a specification for `Tla::checkSpecification()`, with the outcome as an object. */
final class SpecificationReport
{
    public function __construct(private readonly SpecificationCheck $check)
    {
    }

    /** @param (\Closure(string): void)|null $onProgress */
    public function run(?\Closure $onProgress): ApiReport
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
            $result = $this->check->run($output, static function (string $line) use (&$lines): void {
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
        if ($exitCode === 0 && (!$isWhole || $this->check->simulation !== null || $this->check->model?->evaluator->isStopRequested === true)) {
            // TLC ends with 0 all the same.
            $verdict = Verdict::Incomplete;
            $problems = [new Problem('Not finished: not every state was looked at. No error was found in those that were, which proves nothing about the rest')];
        }
        $steps = $this->readSteps($read);
        $name = $this->check->model === null ? $this->check->file : $this->check->model->module->name;
        return new ApiReport([new Result($name, $verdict, $exitCode, $problems, $steps, $read->loopsTo, $warnings, [], $result->distinct, $result->generated, implode("\n", $lines) . "\n", [
            'status' => $verdict->value,
            'exitCode' => $exitCode,
            'specification' => $name,
            'file' => $this->check->file,
            'problems' => array_map(get_object_vars(...), $problems),
            'trace' => array_map(static fn (Step $step, array $state) => ['action' => $step->action, 'file' => $step->file, 'line' => $step->line, 'changes' => $step->changes, 'variables' => (object) $state], $steps, array_column($read->states, 1)),
            'backToStep' => $read->loopsTo,
            'warnings' => $warnings,
            'checked' => $checked,
            'seed' => $this->check->seed,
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
        $entry = $this->check->model?->root->entries[$name] ?? null;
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
                foreach ($this->check->model?->getLoader()->getModules() ?? [] as $one) {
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
        $config = $this->check->model?->config;
        if ($this->check->model === null || $config === null) {
            return [];
        }
        $hasStates = $config->specification !== null || $config->next !== null;
        return [
            ...($this->check->model->root->assumptions === [] ? [] : ['the assumptions']),
            ...($hasStates ? [
                ...array_map(static fn (string $name) => "the invariant {$name}", [...$config->invariants, ...$this->check->options->invariants]),
                ...array_map(static fn (string $name) => "the property {$name}", $config->properties),
                ...($config->postcondition === null ? [] : ["the postcondition {$config->postcondition}"]),
                ...($this->check->checkDeadlock ?? $config->checkDeadlock ?? true ? ['no deadlock'] : []),
            ] : []),
        ];
    }
}
