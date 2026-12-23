<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What a generator is doing. Its body runs in a fiber of its own. */
final class GeneratorRun
{
    public ?\Fiber $fiber = null;
    public mixed $key = null;
    public mixed $value = null;
    public mixed $sent = null;
    public mixed $result = null;
    /** What the yield where it stopped has to throw. */
    public ?\Throwable $toThrow = null;
    public int $nextKey = 0;
    public bool $isDone = false;
    /** Whether its body runs now, or waits in a fiber that is suspended. */
    public bool $isRunning = false;
    /** Whether it went past its first yield. */
    public bool $hasAdvanced = false;
    /** Whether an exception ended it. */
    public bool $hasFailed = false;
    /** Whether the program dropped it, and only its `finally` blocks have to run. */
    public bool $isClosing = false;
    /** Whether what the generator of its `yield from` returned waits for it. */
    public bool $hasResult = false;
    /** The generator it is in a `yield from` of. */
    public ?GeneratorObj $inner = null;

    /**
     * @param \Closure(self): void $body
     * @param Scope $scope the one its body runs in
     * @param string $name the function that made it
     */
    public function __construct(public readonly \Closure $body, public readonly Scope $scope, public readonly string $name, public readonly bool $byRef = false) {}

    /** Gives it a value of its own, where it may have had a reference. */
    public function setValue(mixed $value): void
    {
        unset($this->value);
        $this->value = $value;
    }
}
