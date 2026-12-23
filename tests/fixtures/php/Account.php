<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/** An account with a credit limit. The bug: withdraw() forgets the money that is on hold. */
final class Account
{
    private int $balance = 0;
    private int $held = 0;

    public function __construct(#[Range(0, 1)] private readonly int $limit)
    {
    }

    /** @param int<1, 3> $amount */
    public function deposit(int $amount): void
    {
        if ($this->balance + $amount > 4) {
            throw new \OverflowException("Too much: {$amount}");
        }
        $this->balance += $amount;
    }

    /** @param int<1, 3> $amount */
    public function hold(int $amount): bool
    {
        if ($amount > $this->available()) {
            return false;
        }
        $this->held += $amount;
        return true;
    }

    /** @param int<1, 3> $amount */
    public function withdraw(int $amount): void
    {
        if ($amount > $this->balance + $this->limit) {
            throw new \DomainException('Not enough money');
        }
        $this->balance -= $amount;
    }

    public function release(): void
    {
        $this->held = 0;
    }

    public function available(): int
    {
        return $this->balance + $this->limit - $this->held;
    }

    #[Invariant]
    public function holdsAreCovered(): bool
    {
        return $this->held >= 0 && $this->available() >= 0;
    }
}
