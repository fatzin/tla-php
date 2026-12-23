<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Compares arrays whose elements are of different types, which TLA+ refuses
 * to compare unless one of them is a model value.
 */
final class MixedTypes
{
    /** @var list<int|null> */
    private array $scores = [];
    /** @var list<list<OrderStatus|null>> */
    private array $grid = [[null]];
    /** @var list<bool>|null */
    private ?array $flags = null;
    private bool $isSame = false;
    private bool $isKnown = false;
    private int $which = 0;

    public function score(#[Range(0, 1)] ?int $first): void
    {
        $this->scores = [$first, 1];
        $this->isSame = $this->scores === [null, 1];
        $this->isKnown = in_array($this->scores, [[0, 1], [null, 3], []], true);
    }

    public function place(bool $isPaid): void
    {
        $this->grid = [[$isPaid ? OrderStatus::Paid : null], [OrderStatus::Paid]];
        $this->isSame = $this->grid === [[null], [OrderStatus::Paid]];
        $this->isKnown = $this->grid[0] !== $this->grid[1];
    }

    public function flag(?bool $value): void
    {
        $this->flags = $value === null ? null : [$value];
        $this->isSame = $this->flags === [true];
        $this->isKnown = $this->flags !== null && $this->flags !== [];
    }

    public function choose(): int
    {
        $this->which = match ($this->scores) {
            [null] => 1,
            [null, 1] => 2,
            [0, 1] => 3,
            [] => 4,
            default => 5,
        };
        return $this->which;
    }

    #[Invariant]
    public function isKnownChoice(): bool
    {
        return $this->which !== 1;
    }
}
