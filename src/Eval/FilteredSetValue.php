<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Value\SetValue;
use TlaPhp\Value\Value;

/** `{x \in S : P}` over an infinite S: membership only. */
final class FilteredSetValue extends SetValue
{
    /** @param \Closure(Value): bool $predicate */
    public function __construct(public readonly SetValue $base, private readonly \Closure $predicate)
    {
    }

    public function contains(Value $value): bool
    {
        return $this->base->contains($value) && ($this->predicate)($value);
    }

    public function isFinite(): bool
    {
        return $this->base->isFinite();
    }

    protected function enumerate(): array
    {
        return array_values(array_filter($this->base->getElements(), fn (Value $element) => ($this->predicate)($element)));
    }

    protected function computeKey(): string
    {
        return $this->isFinite() ? parent::computeKey() : '~filter' . spl_object_id($this);
    }
}
