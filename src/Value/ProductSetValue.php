<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** `S \X T \X U`, enumerated only when needed. */
final class ProductSetValue extends SetValue
{
    /** @param list<SetValue> $sets */
    public function __construct(public readonly array $sets)
    {
    }

    public function contains(Value $value): bool
    {
        if (!$value instanceof FunctionLike) {
            return Values::failMembership($value, $this);
        }
        $value = Values::canonical($value);
        if (!$value instanceof TupleValue || count($value->elements) !== count($this->sets)) {
            return false;
        }
        foreach ($this->sets as $index => $set) {
            if (!$set->contains($value->elements[$index])) {
                return false;
            }
        }
        return true;
    }

    public function isFinite(): bool
    {
        foreach ($this->sets as $set) {
            if (!$set->isFinite()) {
                return false;
            }
        }
        return true;
    }

    public function size(): int
    {
        $size = 1;
        foreach ($this->sets as $set) {
            $size *= $set->size();
        }
        return $this->toSize($size);
    }

    /** Lexicographic, which is TLC's order for tuples. */
    public function iterate(): iterable
    {
        if (!$this->isFinite()) {
            return parent::iterate();
        }
        return $this->stream();
    }

    /** @return \Generator<Value> */
    private function stream(): \Generator
    {
        foreach (Values::product(array_map(fn (SetValue $set) => $set->getElements(), $this->sets)) as $elements) {
            yield new TupleValue($elements);
        }
    }

    protected function enumerate(): array
    {
        return iterator_to_array($this->stream(), false);
    }

    protected function computeKey(): string
    {
        return $this->isFinite()
            ? parent::computeKey()
            : '~X' . implode('', array_map(fn (SetValue $set) => $set->getKey(), $this->sets));
    }
}
