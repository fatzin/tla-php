<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * How a scenario starts that is one test of the project: the test runs up to one of the requests that it makes, and that
 * request is sent twice at the same time.
 */
final class Arrangement
{
    /** The request that was taken, such as `POST /orders`; null when the test made no other. */
    public ?string $request = null;
    /** Why the test did not get that far. */
    public ?string $problem = null;
    /** Whether the test ran to its end, without another request that was wanted. */
    public bool $isOver = false;
    /** What was chosen where the test asked for a random value. */
    private int $choices = 0;

    /**
     * @param string $class the test, and the method of it
     * @param array{string, int} $place where that is
     * @param \Closure(string): bool $isWanted asked for each request that may change something, in their order
     */
    public function __construct(public readonly string $class, public readonly string $method, public readonly array $place, private readonly \Closure $isWanted, public readonly int $times = 2)
    {
    }

    public function takes(string $request): bool
    {
        if ($this->request !== null || !($this->isWanted)($request)) {
            return false;
        }
        $this->request = $request;
        return true;
    }

    /** One of so many values: another one each time, for whoever asks until it is new. */
    public function choose(int $count): int
    {
        return crc32('choice ' . ++$this->choices) % $count;
    }
}
