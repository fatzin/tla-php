<?php
// Every public method throws a PHP Error; the report still says "No error found" and the exit code is 0.
use TlaPhp\Php\Attribute\Invariant;

final class ErrorEveryCall
{
    private int $n = 0;

    public function bump(): void
    {
        $this->n += intdiv(1, 0);
    }

    #[Invariant]
    public function nonNegative(): bool
    {
        return $this->n >= 0;
    }
}
