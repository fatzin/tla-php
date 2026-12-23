<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use TlaPhp\Php\Run\Bridge;
use TlaPhp\Php\Run\Interpreter;

/**
 * Runs the same call once for each way its choices can go: what
 * Model::choose() and small random numbers give, and what the collaborators
 * that only have an interface answer.
 */
final class Choices implements Bridge
{
    private const int MAX_RUNS = 10_000;

    /** @var list<int> the index taken at each choice, in the order the call makes them */
    private array $path = [];
    /** @var list<int> how many ways each choice has */
    private array $sizes = [];
    private int $at = 0;
    /** @var list<string> */
    private array $taken = [];
    /** Whether something is being asked that must have a single answer. */
    private bool $isClosed = false;

    public function __construct(private readonly Bridge $world)
    {
    }

    /**
     * Calls `$do` until it has gone every way.
     *
     * @param \Closure(): bool $do gives false to stop early
     */
    public function runEach(\Closure $do, Interpreter $interpreter): void
    {
        $this->path = [];
        for ($runs = 1; ; $runs++) {
            [$this->at, $this->sizes, $this->taken] = [0, [], []];
            if (!$do()) {
                return;
            }
            // The next way: the last choice that has another value takes it, and those after it start again.
            $this->path = array_slice($this->path, 0, $this->at);
            while ($this->path !== [] && $this->path[count($this->path) - 1] + 1 >= $this->sizes[count($this->path) - 1]) {
                array_pop($this->path);
            }
            if ($this->path === []) {
                return;
            }
            $this->path[count($this->path) - 1]++;
            if ($runs >= self::MAX_RUNS) {
                throw $interpreter->unsupported('One call can go more than ' . self::MAX_RUNS . ' ways; choose among fewer values');
            }
        }
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function close(\Closure $do): mixed
    {
        $this->isClosed = true;
        try {
            return $do();
        } finally {
            $this->isClosed = false;
        }
    }

    /**
     * @param non-empty-list<mixed> $values
     * @param list<string>|null $labels what each one means, for people
     */
    public function pick(array $values, ?array $labels, Interpreter $interpreter): mixed
    {
        if ($this->isClosed) {
            throw $interpreter->unsupported('What is checked in a state, or passed to a call, cannot depend on a choice, which may go another way each time');
        }
        $index = $this->path[$this->at] ??= 0;
        $this->sizes[$this->at++] = count($values);
        if (count($values) > 1) {
            $this->taken[] = $labels[$index] ?? 'chooses ' . Memory::show($values[$index], $interpreter);
        }
        return $values[$index];
    }

    /** @return list<string> what the current run chose */
    public function getTaken(): array
    {
        return $this->taken;
    }

    public function call(string $operation, array $arguments, Interpreter $interpreter): mixed
    {
        if ($operation === 'choose' && is_array($arguments[0] ?? null) && $arguments[0] !== []) {
            $labels = $arguments[1] ?? null;
            return $this->pick(array_values($arguments[0]), is_array($labels) ? array_values(array_map(strval(...), $labels)) : null, $interpreter);
        }
        return $this->world->call($operation, $arguments, $interpreter);
    }
}
