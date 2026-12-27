<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\Report;

/** The result of running a scenario in every order. */
final readonly class ScenarioReport
{
    /** What --serial checks, in words. */
    private const string SERIAL = 'every order ends as if one process came after the other';

    /**
     * @param string $status ok, violation, error or incomplete
     * @param array{string, int}|null $place
     * @param list<array{process: string, file: ?string, line: ?int, what: string, result: ?string, changes: list<string>}> $trace
     * @param list<ScenarioProperty> $properties
     * @param array<string, int> $exceptions how many ways of ending with each uncaught exception there are
     * @param list<string> $notes
     * @param array<string, mixed> $settings
     * @param list<string> $neverFinished methods and jobs that ended with an exception in every order
     * @param array<string, array{int, string, ?string}> $alwaysRefused methods whose requests got only answers from 400 on, in every order: the status, the request and why
     * @param bool $nothingChanged whether no process changed anything, in any order
     * @param ?int $switches with how many switches from one process to another every order was tried, when there was no time for all
     * @param ?array{here: list<string>, there: list<string>} $differences what only this ending has, and what only the most similar one has where one process comes after the other
     * @param list<list<string>> $serialEndings what the processes change when one comes after the other, when they never end as they did here
     */
    public function __construct(
        public string $class,
        public string $file,
        public string $status,
        public int $exitCode,
        public ?string $problem,
        public ?array $place,
        public ?string $violated,
        public array $trace,
        public array $properties,
        public array $exceptions,
        public array $notes,
        public array $settings,
        public int $distinct,
        public int $generated,
        public int $depth,
        public int $endings,
        public array $neverFinished = [],
        public array $serialEndings = [],
        public array $alwaysRefused = [],
        public bool $nothingChanged = false,
        public ?int $switches = null,
        public ?array $differences = null,
    ) {
    }

    public function toText(): string
    {
        $lines = [];
        if ($this->problem === null) {
            foreach ($this->alwaysRefused as $method => [$status, $request, $why]) {
                $lines[] = "WARNING: {$request} in {$method} answered {$status} every time, so it never did its work. Nothing below says that it works." . ($why === null || $why === '' ? '' : "\n  It said: {$why}");
            }
            $lines[] = $this->alwaysRefused !== [] && $this->neverFinished === [] ? "No other error found in {$this->class}." : Report::getHeadline($this->class, $this->neverFinished, $this->nothingChanged);
            foreach ($this->properties as $property) {
                $lines[] = "  holds: {$property->getLabel($this->getShortName())}, line {$property->line}";
            }
            if ($this->settings['serial']) {
                $lines[] = '  holds: ' . self::SERIAL;
            } elseif ($this->properties === []) {
                $lines[] = '  It has no #[Invariant], #[AtEnd] or #[Eventually] method: only PHP errors were looked for.';
            }
        } else {
            $lines[] = $this->problem;
            if ($this->place !== null) {
                $lines[] = "  at {$this->shorten($this->place[0])}:{$this->place[1]}";
            }
        }
        if ($this->trace !== []) {
            $lines[] = '';
        }
        foreach ($this->trace as $index => $step) {
            $lines[] = sprintf('%3d. %s: %s', $index + 1, $step['process'], $step['what']) . ($step['result'] === null ? '' : " -> {$step['result']}");
            if ($step['file'] !== null) {
                $lines[] = "       at {$this->shorten($step['file'])}:{$step['line']}";
            }
            foreach ($step['changes'] as $change) {
                $lines[] = "       {$change}";
            }
        }
        if ($this->serialEndings !== []) {
            $lines[] = '';
            $lines[] = 'One after the other, they end ' . (count($this->serialEndings) === 1 ? 'like this:' : 'in ways such as these:');
            foreach ($this->serialEndings as $changes) {
                foreach ($changes === [] ? ['nothing changed'] : $changes as $index => $change) {
                    $lines[] = ($index === 0 ? '  - ' : '    ') . $change;
                }
            }
        }
        if ($this->exceptions !== []) {
            $lines[] = '';
            $lines[] = 'In one order or another, processes ended with these exceptions, which is not an error by itself:';
            foreach ($this->exceptions as $exception => $_) {
                $lines[] = "  {$exception}";
            }
        }
        if ($this->notes !== []) {
            $lines[] = '';
            $lines[] = 'Notes:';
            foreach ($this->notes as $note) {
                $lines[] = "  {$note}";
            }
        }
        $lines[] = '';
        $lines[] = "{$this->distinct} distinct states, {$this->generated} steps tried, depth {$this->depth}, {$this->endings} different endings.";
        return implode("\n", $lines) . "\n";
    }

    /** A path as one would type it from here. */
    private function shorten(string $file): string
    {
        $here = getcwd() . '/';
        return str_starts_with($file, $here) ? substr($file, strlen($here)) : $file;
    }

    private function getShortName(): string
    {
        $position = strrpos($this->class, '\\');
        return $position === false ? $this->class : substr($this->class, $position + 1);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'exitCode' => $this->exitCode,
            'scenario' => $this->class,
            'file' => $this->file,
            'problem' => $this->problem === null ? null : ['message' => $this->problem, 'file' => $this->place[0] ?? null, 'line' => $this->place[1] ?? null],
            'violated' => $this->violated,
            'neverFinished' => $this->neverFinished,
            'nothingChanged' => $this->nothingChanged,
            'triedWithSwitches' => $this->switches,
            'alwaysRefused' => array_map(static fn (array $answer) => ['status' => $answer[0], 'request' => $answer[1], 'why' => $answer[2]], $this->alwaysRefused),
            'serialEndings' => $this->serialEndings,
            'differences' => $this->differences,
            'trace' => $this->trace,
            'checked' => array_map(fn (ScenarioProperty $property) => ['name' => $property->getLabel($this->getShortName()), 'file' => $property->file, 'line' => $property->line], $this->properties),
            'serial' => $this->settings['serial'],
            'exceptions' => array_keys($this->exceptions),
            'notes' => $this->notes,
            'settings' => $this->settings,
            'states' => ['distinct' => $this->distinct, 'generated' => $this->generated, 'depth' => $this->depth, 'endings' => $this->endings],
        ];
    }
}
