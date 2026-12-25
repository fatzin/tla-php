<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * A process in the middle of an operation. Its log is enough to run it again from the start, but the first answer it
 * gets finds it here, and goes on from there: a long process would otherwise be run once for each of its steps.
 */
final class Paused
{
    /** How many are kept. The states are gone through in the order they were found, so the oldest are needed first. */
    public const int MOST = 256;
    /** How many when little memory is left: running again takes memory too, so that the last ones are kept even then. */
    public const int FEW = 8;

    /**
     * @param \Fiber<null, null, void, null>|null $fiber
     * @param array<string, mixed> $process what the interpreter knows of it
     */
    public function __construct(public ?\Fiber $fiber, public readonly Replay $replay, public array $process)
    {
    }

    public function end(): void
    {
        $this->fiber = null;
        $this->process = [];
    }
}
