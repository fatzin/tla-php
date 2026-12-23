<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

/** Conditions that change the object while they are evaluated. */
final class Conditions
{
    private int $turns = 0;
    private int $wins = 0;
    private int $losses = 0;
    private bool $isLucky = false;

    private function turn(int $stake): bool
    {
        $this->turns = ($this->turns + 1) % 3;
        if ($stake > 2) {
            throw new \DomainException('Too much');
        }
        return $this->isLucky;
    }

    private function toggle(): bool
    {
        $this->isLucky = !$this->isLucky;
        return $this->isLucky;
    }

    private function remember(int $stake): bool
    {
        $this->wins = $stake;
        return $this->isLucky;
    }

    /** @param int<0, 3> $stake */
    public function rememberOr(int $stake): void
    {
        if ($this->remember($stake) || $stake === 1) {
            $this->losses = 1;
        }
    }

    /** @param int<0, 3> $stake */
    public function rememberAnd(int $stake): void
    {
        if ($this->remember($stake) && $stake === 1) {
            $this->losses = 0;
        }
    }

    /** @param int<0, 3> $stake */
    public function either(int $stake): void
    {
        if ($this->turn($stake) || $stake === 1) {
            $this->wins = 1;
        }
    }

    /** @param int<0, 3> $stake */
    public function both(int $stake): void
    {
        if ($this->turn($stake) && $stake === 1) {
            $this->wins = 0;
        } else {
            $this->losses = 1;
        }
    }

    /** @param int<0, 3> $stake */
    public function flipOr(int $stake): void
    {
        if ($this->toggle() || $stake === 1) {
            $this->wins = 1;
        }
    }

    /** @param int<0, 3> $stake */
    public function flipAnd(int $stake): void
    {
        if ($this->toggle() && $stake !== 1) {
            $this->wins = 0;
        } elseif ($stake > 1) {
            $this->losses = 1;
        }
    }

    /** @param int<0, 3> $stake */
    public function chain(int $stake): int
    {
        if ($stake === 0 && $this->toggle() || $this->turn($stake)) {
            $this->wins = 2;
        } elseif (!$this->turn($stake) || $this->toggle() && $this->turns === 0) {
            $this->losses = 0;
            return 1;
        } else {
            $this->losses = 2;
        }
        return $this->wins;
    }

    /** @param int<0, 3> $stake */
    public function value(int $stake): int
    {
        $isWon = $this->turn($stake) || $this->toggle();
        $score = $isWon && $this->toggle() ? $this->turns : $stake;
        return match (true) {
            $this->toggle() && $isWon => $score,
            $this->turn($score) => $this->turns,
            default => -1,
        };
    }

    public function loop(): int
    {
        $count = 0;
        while ($count < 4 && ($this->turn($count) || $this->toggle())) {
            $count++;
        }
        return $count;
    }
}
