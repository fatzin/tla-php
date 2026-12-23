<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;

/** A list that grows with every call and no #[Constraint]; a closure property makes the interpreter run it. */
final class Unbounded
{
    /** @var list<int> */
    private array $items = [];
    private ?\Closure $unused = null;

    public function add(): void
    {
        $this->items[] = 1;
    }

    #[Invariant]
    public function fine(): bool
    {
        return count($this->items) >= 0;
    }
}
