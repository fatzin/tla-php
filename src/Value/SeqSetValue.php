<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** `Seq(S)`: every finite sequence of elements of S. Infinite unless S is empty. */
final class SeqSetValue extends SetValue
{
    public function __construct(public readonly SetValue $base)
    {
    }

    public function contains(Value $value): bool
    {
        if (!$value instanceof FunctionLike) {
            return Values::failMembership($value, $this);
        }
        $value = Values::canonical($value);
        if (!$value instanceof TupleValue) {
            return false;
        }
        foreach ($value->elements as $element) {
            if (!$this->base->contains($element)) {
                return false;
            }
        }
        return true;
    }

    public function isFinite(): bool
    {
        return $this->base->isFinite() && $this->base->size() === 0;
    }

    protected function enumerate(): array
    {
        return [new TupleValue([])];
    }

    protected function computeKey(): string
    {
        return $this->isFinite() ? parent::computeKey() : '~Seq' . $this->base->getKey();
    }
}
