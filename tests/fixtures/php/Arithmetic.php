<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Values;

/** Integer arithmetic where PHP and TLA+ differ, evaluation order, and effects inside conditions. */
final class Arithmetic
{
    public function __construct(
        /** @var int<-7, 7> */
        private int $a,
        #[Values(0)] private int $b = 0,
        private bool $flag = false,
    ) {
        $this->b = $a % 3;
    }

    /**
     * @param int<-3, 3> $by
     * @throws \DivisionByZeroError
     */
    public function divide(int $by): int
    {
        $rest = $this->a % $by;
        $this->a = intdiv($this->a, $by);
        $this->b = $rest;
        return $this->a <=> $rest;
    }

    public function clamp(): void
    {
        $this->b = max(-2, min(2, $this->b, abs($this->a)));
        $this->a = -$this->a;
        $this->a = $this->a > 5 ? 5 : $this->a;
    }

    public function shuffle(bool $first): bool
    {
        // The second call only happens when the first one returns true.
        if ($this->bump($first) && !$this->bump($this->flag) || $this->b === 0) {
            $this->flag = ($this->flag xor $first);
        } elseif ($this->a > 0) {
            return false;
        }
        $this->a = $this->b + $this->next() * $this->b;
        return $this->flag;
    }

    /** @param 2|5|-4 $steps */
    public function loop(int $steps): int
    {
        $sum = 0;
        $i = $steps;
        while (true) {
            if ($i === 0) {
                break;
            }
            $i += $i > 0 ? -1 : 1;
            if ($i % 2 !== 0) {
                continue;
            }
            $sum += $i;
        }
        $this->b = $sum % 4;
        return $sum ** 2;
    }

    private function bump(bool $up): bool
    {
        $old = $this->b;
        $this->b = ($this->b + ($up ? 1 : 2)) % 3;
        return $old >= 0;
    }

    private function next(): int
    {
        $this->b = ($this->b + 1) % 4;
        return $this->b - 1;
    }

    #[Invariant]
    public function isSmall(): bool
    {
        return $this->a >= -12 && $this->a <= 12 && $this->b > -4 && $this->b < 4;
    }
}
