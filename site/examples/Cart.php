<?php

use TlaPhp\Php\Attribute\Invariant;

final class Cart
{
    private int $lamps = 0;
    private int $discount = 0;

    public function addLamp(): void
    {
        if ($this->lamps < 2) {
            $this->lamps++;
        }
    }

    public function removeLamp(): void
    {
        if ($this->lamps > 0) {
            $this->lamps--;
        }
    }

    public function useCoupon(): void
    {
        if ($this->total() >= 10) {
            $this->discount = 10;
        }
    }

    public function total(): int
    {
        return $this->lamps * 20 - $this->discount;
    }

    #[Invariant]
    public function totalIsNeverNegative(): bool
    {
        return $this->total() >= 0;
    }
}
