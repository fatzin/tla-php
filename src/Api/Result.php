<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * What was found out about one scenario, one class or one specification.
 *
 * @api
 */
final readonly class Result implements \JsonSerializable
{
    /**
     * @internal
     * @param list<Problem> $problems
     * @param list<Step> $steps
     * @param list<string> $warnings
     * @param list<string> $notes
     * @param array<string, mixed> $data
     */
    public function __construct(
        /** The class with the scenario, the class, or the module. The file when it could not be read. */
        public string $name,
        public Verdict $verdict,
        /** That of the command line, where 0 also stands for `Verdict::Warned`. */
        public int $exitCode,
        /** @var list<Problem> what is wrong: one for what was found, one for each thing that cannot be checked, and none for a success */
        public array $problems,
        /** @var list<Step> the counterexample, from the start to the step that breaks something */
        public array $steps,
        /** The step, counted from 1, where a run that never ends goes back to after the last one. It is the last one when nothing else happens. */
        public ?int $backToStep,
        /** @var list<string> why finding nothing says less than it seems to. Anything here makes `Verdict::Warned` out of a success */
        public array $warnings,
        /** @var list<string> what was assumed */
        public array $notes,
        /** How many different states were found. */
        public int $states,
        /** How many steps were tried from them. */
        public int $tried,
        /** The report for people, as the command line prints it. */
        public string $text,
        private array $data,
    ) {
    }

    /** @return array<string, mixed> with all that `--json` says of it, and the same keys */
    public function toArray(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
