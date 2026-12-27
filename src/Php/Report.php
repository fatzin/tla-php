<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Api\Step;
use TlaPhp\Check\CheckResult;
use TlaPhp\Value\Value;

/** The result of checking a class, in terms of its PHP. */
final readonly class Report
{
    /** Why it says little that nothing was found. */
    public const string NOTHING_CHANGED = 'nothing changed in anything that was tried, so only the state at the start was looked at';

    /**
     * @param string $status ok, violation, stuck, incomplete or error
     * @param string|null $problem one sentence on what went wrong
     * @param array{string, int}|null $place the file and line the problem is about
     * @param list<array{?Call, array<string, Value>}> $steps each call and the properties after it
     * @param Call|null $failedCall the call the checker could not follow, after the last step
     * @param Call|null $loopCall the call that goes back to step `$loopsTo` for ever
     * @param list<string> $notChecked
     * @param list<Check> $alsoViolated the other invariants that do not hold in the last state
     * @param list<string> $neverFinished methods that threw in every call
     * @param list<string> $moreNotes what the search showed, after those of the translation
     * @param bool $nothingChanged whether no method that could change the object ever did
     */
    public function __construct(
        public Translation $translation,
        public CheckResult $result,
        public string $status,
        public ?string $problem,
        public ?array $place,
        public ?Check $violated,
        public array $steps,
        public ?Call $failedCall,
        public ?int $loopsTo,
        public ?Call $loopCall,
        public array $notChecked,
        public array $alsoViolated = [],
        public array $neverFinished = [],
        public array $moreNotes = [],
        public bool $nothingChanged = false,
    ) {
    }

    public function toText(): string
    {
        $class = $this->translation->class;
        $lines = [];
        if ($this->problem === null) {
            $held = array_filter($this->translation->checks, fn (Check $check) => !in_array($check->label, $this->notChecked, true));
            $lines[] = self::getHeadline($class->name, $this->neverFinished, $this->nothingChanged);
            foreach ($held as $check) {
                $lines[] = "  holds: {$check->label}, line {$check->line}";
            }
        } else {
            $lines[] = $this->problem;
            if ($this->place !== null) {
                $lines[] = "  at {$this->place[0]}:{$this->place[1]}";
            }
            foreach ($this->alsoViolated as $check) {
                $lines[] = "  also violated there: {$check->label}, line {$check->line}";
            }
        }
        if ($this->steps !== []) {
            $lines[] = '';
        }
        foreach ($this->steps as $index => [$call, $state]) {
            $lines[] = $this->formatCall($index + 1, $call);
            array_push($lines, ...$this->formatState($state));
        }
        $next = count($this->steps) + 1;
        if ($this->failedCall !== null) {
            $lines[] = $this->formatCall($next, $this->failedCall) . '  <- the problem is in this call';
        }
        if ($this->loopCall !== null) {
            $lines[] = $this->formatCall($next, $this->loopCall);
            $lines[] = "       back to step {$this->loopsTo}, and so on for ever";
        } elseif ($this->loopsTo !== null) {
            $lines[] = sprintf('%3d. no other call is made', $next);
        }
        foreach (['Not checked:' => $this->notChecked, 'Not in the model:' => $this->translation->skipped, 'Notes:' => [...$this->translation->notes, ...$this->moreNotes]] as $title => $items) {
            if ($items !== []) {
                $lines[] = '';
                $lines[] = $title;
                foreach ($items as $item) {
                    $lines[] = "  {$item}";
                }
            }
        }
        $lines[] = '';
        $lines[] = "{$this->result->distinct} distinct states, {$this->result->generated} calls and initial states tried, depth {$this->result->depth}"
            . ($this->translation->isBounded ? '; states outside the #[Constraint] were not explored further' : '') . '.';
        return implode("\n", $lines) . "\n";
    }

    /**
     * What a search without an error says first.
     *
     * @param list<string> $neverFinished
     */
    public static function getHeadline(string $class, array $neverFinished, bool $nothingChanged = false): string
    {
        return match (true) {
            $neverFinished !== [] => 'WARNING: ' . implode(', ', $neverFinished) . ' threw every time, and never did its work. Nothing below says that it works.' . "\nNo other error found in {$class}.",
            $nothingChanged => 'WARNING: ' . self::NOTHING_CHANGED . ". Nothing below says that it works.\nNo other error found in {$class}.",
            default => "No error found in {$class}.",
        };
    }

    /** What to say of a method that could change its object, and did not in any call. */
    public static function describeIdle(string $method, string $file, int $line): string
    {
        return "{$method} never changed anything, in any state that was reached, though " . basename($file) . ":{$line} would. What it does then was not looked at";
    }

    private function formatCall(int $number, ?Call $call): string
    {
        if ($call === null) {
            return sprintf('%3d. new %s()', $number, $this->translation->class->shortName);
        }
        $result = $call->getResult();
        return sprintf('%3d. %s%s  (line %d)', $number, $call->toCode(), $result === '' ? '' : " {$result}", $call->method->getLine());
    }

    /**
     * @param array<string, Value> $state
     * @return list<string>
     */
    private function formatState(array $state): array
    {
        $items = [];
        foreach ($state as $variable => $value) {
            $property = $this->translation->properties[$variable];
            $items[] = "\${$property->name} = " . PhpValue::toCode($value, $property->type);
        }
        $line = implode(', ', $items);
        return array_map(static fn (string $item) => "       {$item}", strlen($line) <= 90 ? [$line] : $items);
    }

    /** @return list<Step> the calls, and then the one that failed or that goes back */
    public function getSteps(): array
    {
        $steps = [];
        $before = [];
        foreach ($this->steps as [$call, $state]) {
            $after = [];
            foreach ($state as $variable => $value) {
                $property = $this->translation->properties[$variable];
                $after["\${$property->name}"] = PhpValue::toCode($value, $property->type);
            }
            $steps[] = $this->toStep($call, Step::compare($before, $after));
            $before = $after;
        }
        foreach (array_filter([$this->failedCall, $this->loopCall]) as $call) {
            $steps[] = $this->toStep($call, []);
        }
        return $steps;
    }

    /** @param list<string> $changes */
    private function toStep(?Call $call, array $changes): Step
    {
        $class = $this->translation->class;
        return $call === null
            ? new Step(null, "new {$class->shortName}()", null, $class->file, $class->line, $changes)
            : new Step(null, $call->toCode(), $call->getResult() ?: null, $call->method->class->file, $call->method->getLine(), $changes);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $describe = static fn (Check $check) => ['name' => $check->label, 'file' => $check->file, 'line' => $check->line];
        $trace = [];
        foreach ($this->steps as [$call, $state]) {
            $properties = [];
            foreach ($state as $variable => $value) {
                $property = $this->translation->properties[$variable];
                $properties[$property->name] = PhpValue::toJson($value, $property->type);
            }
            $trace[] = ['call' => $call?->toArray(), 'properties' => (object) $properties];
        }
        $class = $this->translation->class;
        $problem = null;
        if ($this->problem !== null) {
            $problem = ['message' => $this->problem, 'file' => $this->place[0] ?? null, 'line' => $this->place[1] ?? null];
        }
        return [
            'status' => $this->status,
            'exitCode' => $this->result->exitCode,
            'class' => $class->name,
            'file' => $class->file,
            'problem' => $problem,
            'violated' => $this->violated === null ? null : $describe($this->violated),
            'alsoViolated' => array_map($describe, $this->alsoViolated),
            'neverFinished' => $this->neverFinished,
            'nothingChanged' => $this->nothingChanged,
            'trace' => $trace,
            'failedCall' => $this->failedCall?->toArray(),
            'loop' => $this->loopsTo === null ? null : ['backToStep' => $this->loopsTo, 'call' => $this->loopCall?->toArray()],
            'checked' => array_values(array_map($describe, array_filter($this->translation->checks, fn (Check $check) => !in_array($check->label, $this->notChecked, true)))),
            'notChecked' => $this->notChecked,
            'notInModel' => $this->translation->skipped,
            'notes' => [...$this->translation->notes, ...$this->moreNotes],
            'isBounded' => $this->translation->isBounded,
            'states' => ['distinct' => $this->result->distinct, 'generated' => $this->result->generated, 'depth' => $this->result->depth],
        ];
    }
}
