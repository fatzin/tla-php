<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** A function that register_tick_function() took. */
final class Ticker
{
    /** It is not called again while it runs. */
    public bool $isRunning = false;

    /** @param list<mixed> $arguments */
    public function __construct(public readonly Lambda $callback, public readonly array $arguments)
    {
    }
}
