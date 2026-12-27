<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use TlaPhp\Api\Step;
use TlaPhp\Php\Report;

/**
 * The result of checking a class by running its code, in the same words and
 * JSON shape as the report of a class that was translated.
 */
final readonly class ObjectReport
{
    /**
     * @param string $status ok, violation, stuck, error or incomplete
     * @param array{string, int}|null $place
     * @param array{name: string, file: string, line: int}|null $violated
     * @param list<array{call: ?array<string, mixed>, code: string, result: string, state: array<string, array{string, mixed}>}> $steps
     * @param array{call: ?array<string, mixed>, code: string, result: string}|null $failedCall
     * @param array{call: ?array<string, mixed>, code: string, result: string}|null $loopCall
     * @param list<array{name: string, file: string, line: int}> $checked
     * @param list<string> $notChecked
     * @param list<string> $skipped
     * @param list<string> $notes
     * @param list<array{name: string, file: string, line: int}> $alsoViolated the other invariants that do not hold in the last state
     * @param list<string> $neverFinished methods that threw in every call
     * @param bool $nothingChanged whether no method that could change the object ever did
     */
    public function __construct(
        public string $class,
        public string $file,
        public string $status,
        public int $exitCode,
        public ?string $problem,
        public ?array $place,
        public ?array $violated,
        public array $steps,
        public ?array $failedCall,
        public ?int $loopsTo,
        public ?array $loopCall,
        public array $checked,
        public array $notChecked,
        public array $skipped,
        public array $notes,
        public bool $isBounded,
        public int $distinct,
        public int $generated,
        public int $depth,
        public array $alsoViolated = [],
        public array $neverFinished = [],
        public bool $nothingChanged = false,
    ) {
    }

    public function toText(): string
    {
        $lines = [];
        if ($this->problem === null) {
            $lines[] = Report::getHeadline($this->class, $this->neverFinished, $this->nothingChanged);
            foreach ($this->checked as $check) {
                $lines[] = "  holds: {$check['name']}, line {$check['line']}";
            }
        } else {
            $lines[] = $this->problem;
            if ($this->place !== null) {
                $lines[] = "  at {$this->place[0]}:{$this->place[1]}";
            }
            foreach ($this->alsoViolated as $check) {
                $lines[] = "  also violated there: {$check['name']}, line {$check['line']}";
            }
        }
        if ($this->steps !== []) {
            $lines[] = '';
        }
        foreach ($this->steps as $index => $step) {
            $lines[] = self::format($index + 1, $step);
            $items = [];
            foreach ($step['state'] as $name => [$text]) {
                $items[] = "\${$name} = {$text}";
            }
            $line = implode(', ', $items);
            array_push($lines, ...array_map(static fn (string $item) => "       {$item}", $line === '' ? [] : (strlen($line) <= 90 ? [$line] : $items)));
        }
        $next = count($this->steps) + 1;
        if ($this->failedCall !== null) {
            $lines[] = self::format($next, $this->failedCall) . '  <- the problem is in this call';
        }
        if ($this->loopCall !== null) {
            $lines[] = self::format($next, $this->loopCall);
            $lines[] = "       back to step {$this->loopsTo}, and so on for ever";
        } elseif ($this->loopsTo !== null) {
            $lines[] = sprintf('%3d. no other call is made', $next);
        }
        foreach (['Not checked:' => $this->notChecked, 'Not in the model:' => $this->skipped, 'Notes:' => $this->notes] as $title => $items) {
            if ($items !== []) {
                array_push($lines, '', $title, ...array_map(static fn (string $item) => "  {$item}", $items));
            }
        }
        $lines[] = '';
        $lines[] = "{$this->distinct} distinct states, {$this->generated} calls and initial states tried, depth {$this->depth}"
            . ($this->isBounded ? '; states outside the #[Constraint] were not explored further' : '') . '.';
        return implode("\n", $lines) . "\n";
    }

    /** @param array{call: ?array<string, mixed>, code: string, result: string} $call */
    private static function format(int $number, array $call): string
    {
        return sprintf('%3d. %s%s  (line %d)', $number, $call['code'], $call['result'] === '' ? '' : " {$call['result']}", $call['call']['line'] ?? 0);
    }

    /** @return list<Step> the calls, and then the one that failed or that goes back */
    public function getSteps(): array
    {
        $steps = [];
        $before = [];
        foreach ([...$this->steps, ...array_filter([$this->failedCall, $this->loopCall])] as $call) {
            $after = $before;
            if (isset($call['state'])) {
                $after = [];
                foreach ($call['state'] as $name => [$text]) {
                    $after["\${$name}"] = $text;
                }
            }
            $steps[] = new Step(null, $call['code'], $call['result'] ?: null, $call['call']['file'] ?? null, $call['call']['line'] ?? null, Step::compare($before, $after));
            $before = $after;
        }
        return $steps;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'exitCode' => $this->exitCode,
            'class' => $this->class,
            'file' => $this->file,
            'engine' => 'interpreter',
            'problem' => $this->problem === null ? null : ['message' => $this->problem, 'file' => $this->place[0] ?? null, 'line' => $this->place[1] ?? null],
            'violated' => $this->violated,
            'alsoViolated' => $this->alsoViolated,
            'neverFinished' => $this->neverFinished,
            'nothingChanged' => $this->nothingChanged,
            'trace' => array_map(static fn (array $step) => ['call' => $step['call'], 'properties' => (object) array_map(static fn (array $value) => $value[1], $step['state'])], $this->steps),
            'failedCall' => $this->failedCall['call'] ?? null,
            'loop' => $this->loopsTo === null ? null : ['backToStep' => $this->loopsTo, 'call' => $this->loopCall['call'] ?? null],
            'checked' => $this->checked,
            'notChecked' => $this->notChecked,
            'notInModel' => $this->skipped,
            'notes' => $this->notes,
            'isBounded' => $this->isBounded,
            'states' => ['distinct' => $this->distinct, 'generated' => $this->generated, 'depth' => $this->depth],
        ];
    }
}
