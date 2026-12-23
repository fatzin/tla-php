<?php
// A public method that throws for a state the documentation says must work: nothing is reported, by design
// ("a call that throws keeps the changes ..."). There is no attribute for "must not throw".
use TlaPhp\Php\Attribute\{Constraint, Invariant, Range};

final class MissedThrow
{
    private int $tokens = 0;

    /** Takes one token if there is one. @throws never */
    public function take(): void
    {
        if ($this->tokens < 1) {
            throw new \InvalidArgumentException('no token'); // wrong: the doc says it never throws
        }
        $this->tokens--;
    }

    public function give(#[Range(1, 2)] int $n): void
    {
        $this->tokens += $n;
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->tokens <= 3;
    }

    #[Invariant]
    public function nonNegative(): bool
    {
        return $this->tokens >= 0;
    }
}
