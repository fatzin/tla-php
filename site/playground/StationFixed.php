<?php

use TlaPhp\Php\Attribute\Invariant;

final class Station
{
    private int $bikes = 2;
    private int $reserved = 0;

    public function reserve(): void
    {
        if ($this->bikes > $this->reserved) {
            $this->reserved++;
        }
    }

    public function pickUp(): void
    {
        if ($this->reserved > 0) {
            $this->reserved--;
            $this->bikes--;
        }
    }

    public function rent(): void
    {
        if ($this->bikes > $this->reserved) { // leaves the reserved ones
            $this->bikes--;
        }
    }

    public function giveBack(): void
    {
        if ($this->bikes < 2) {
            $this->bikes++;
        }
    }

    #[Invariant]
    public function everyReservationHasABike(): bool
    {
        return $this->bikes >= $this->reserved;
    }
}
