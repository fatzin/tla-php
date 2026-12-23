<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;
use TlaPhp\Php\Attribute\Values;

/** Lists: every way to add, take, replace and scan, and local copies. */
final class JobQueue
{
    /** @var list<int> */
    private array $jobs = [];
    /** @var list<int|null> */
    private array $done = [];
    private ?int $current = null;

    public function push(#[Range(1, 3)] int $job, bool $first): int
    {
        if (count($this->jobs) >= 3) {
            throw new \OverflowException();
        }
        if ($first) {
            array_unshift($this->jobs, $job);
        } else {
            $this->jobs[] = $job;
        }
        return $this->jobs[0];
    }

    public function start(): ?int
    {
        $this->current ??= array_shift($this->jobs);
        return $this->current;
    }

    /** @throws \TypeError when there is no job */
    public function finish(): void
    {
        // Changes the state, then fails when there is no job: the change stays.
        $this->done = array_slice([$this->current, ...$this->done], 0, 2);
        $this->store($this->current);
        $this->current = null;
    }

    private function store(int $job): void
    {
        if ($job === 3) {
            $this->done[0] = null;
        }
    }

    public function takeLast(): ?int
    {
        $copy = $this->jobs;
        $last = array_pop($copy);
        if ($last === null || $last !== $this->jobs[count($this->jobs) - 1]) {
            return -1;
        }
        $this->jobs = $copy;
        return $last;
    }

    public function swapEnds(): void
    {
        if ($this->jobs === []) {
            return;
        }
        $last = count($this->jobs) - 1;
        $kept = $this->jobs[0];
        $this->jobs[0] = $this->jobs[$last];
        $this->jobs[$last] = $kept;
    }

    public function drop(#[Values(1, 3)] int $job): int
    {
        $before = count($this->jobs);
        $this->jobs = array_values(array_filter($this->jobs, fn (int $other) => $other !== $job));
        return $before - count($this->jobs);
    }

    /** The position of the first job that is not smaller, or -1. */
    public function find(#[Range(1, 3)] int $job): int
    {
        foreach ($this->jobs as $position => $other) {
            if ($other < $job) {
                continue;
            }
            return $position;
        }
        return -1;
    }

    public function sort(): void
    {
        for ($i = 1; $i < count($this->jobs); $i++) {
            $job = $this->jobs[$i];
            $j = $i - 1;
            while ($j >= 0 && $this->jobs[$j] > $job) {
                $this->jobs[$j + 1] = $this->jobs[$j];
                $j--;
            }
            $this->jobs[$j + 1] = $job;
        }
    }

    public function dedupe(): void
    {
        $seen = [];
        $kept = [];
        foreach ($this->jobs as $job) {
            if (isset($seen[$job])) {
                break;
            }
            $seen[$job] = true;
            $kept[] = $job;
        }
        $this->jobs = $kept;
    }

    #[Invariant]
    public function isBounded(): bool
    {
        return count($this->jobs) <= 3 && count($this->done) <= 2;
    }
}
