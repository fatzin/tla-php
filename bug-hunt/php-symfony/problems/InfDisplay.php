<?php
// A float property that holds INF is printed as nothing in the trace: "$limit = ".
use TlaPhp\Php\Attribute\Invariant;

final class InfDisplay
{
    private float $limit = INF;
    private int $n = 0;

    public function bump(): void
    {
        $this->n = 1;
    }

    #[Invariant]
    public function small(): bool
    {
        return $this->n === 0;
    }
}
