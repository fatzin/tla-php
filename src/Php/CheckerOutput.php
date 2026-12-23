<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * Collects what the model checker reports, line by line, and finds the parts
 * of it: the errors, the trace, and how a behavior that never ends goes on.
 */
final class CheckerOutput
{
    /** @var list<string> */
    public array $errors = [];
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<array{string, array<string, string>}> the label and the variables of each state, as TLA+ text */
    public array $states = [];
    /** Whether temporal properties were checked: the search has to end first. */
    public bool $checkedTemporal = false;
    /** The state a behavior goes back to for ever, counted from 1; the last one when it stops there. */
    public ?int $loopsTo = null;
    /** The label of the step that goes back, or null when nothing more happens. */
    public ?string $loopLabel = null;

    /** @param (\Closure(string): void)|null $onProgress receives the checker's progress lines */
    public function __construct(private readonly ?\Closure $onProgress = null)
    {
    }

    public function add(string $text): void
    {
        if (str_starts_with($text, 'Progress(')) {
            if ($this->onProgress !== null) {
                ($this->onProgress)($text);
            }
        } elseif (str_starts_with($text, 'Error: ')) {
            $error = substr($text, 7);
            if (preg_match('/^(The behavior up to this point is:|The following behavior)/', $error) === 1) {
                return;
            }
            // An initial state that violates something is part of the message.
            if (preg_match('/^(.* by the initial state):\n(.*)$/s', $error, $match) === 1) {
                $error = $match[1];
                $this->states[] = ['<Initial predicate>', self::readState($match[2])];
            }
            $this->errors[] = $error;
        } elseif (str_starts_with($text, 'Warning: ')) {
            $this->warnings[] = substr($text, 9);
        } elseif (preg_match('/^State (\d+): (.*)$/', $text, $match) === 1) {
            if ($match[2] === 'Stuttering') {
                $this->loopsTo = (int) $match[1] - 1;
            } else {
                $this->states[] = [$match[2], []];
            }
        } elseif (preg_match('/^Back to state (\d+): (.*)$/', $text, $match) === 1) {
            $this->loopsTo = (int) $match[1];
            $this->loopLabel = $match[2];
        } elseif (str_starts_with($text, 'Checking temporal properties')) {
            $this->checkedTemporal = true;
        } elseif ($this->states !== [] && end($this->states)[1] === []) {
            $this->states[array_key_last($this->states)][1] = self::readState($text);
        }
    }

    /** @return array<string, string> */
    private static function readState(string $text): array
    {
        $state = [];
        foreach (explode("\n", trim($text)) as $line) {
            if (preg_match('/^(?:\/\\\\ )?(\w+) = (.*)$/', $line, $match) === 1) {
                $state[$match[1]] = $match[2];
            }
        }
        return $state;
    }
}
