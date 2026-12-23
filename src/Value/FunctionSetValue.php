<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** `[S -> T]`, enumerated only when needed. */
final class FunctionSetValue extends SetValue
{
    public function __construct(public readonly SetValue $domain, public readonly SetValue $range)
    {
    }

    public function contains(Value $value): bool
    {
        if (!$value instanceof FunctionLike) {
            return Values::failMembership($value, $this);
        }
        [$domain, $values] = $value->getPairs();
        $expected = $this->domain->getElements();
        if (count($domain) !== count($expected)) {
            return false;
        }
        foreach ($domain as $index => $element) {
            if ($element->getKey() !== $expected[$index]->getKey()) {
                return false;
            }
        }
        foreach ($values as $element) {
            if (!$this->range->contains($element)) {
                return false;
            }
        }
        return true;
    }

    public function isFinite(): bool
    {
        return $this->domain->isFinite() && ($this->range->isFinite() || $this->domain->size() === 0);
    }

    public function size(): int
    {
        return $this->toSize($this->range->size() ** $this->domain->size());
    }

    /** Lexicographic over the sorted domain, which is TLC's order. */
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
        $domain = $this->domain->getElements();
        foreach (Values::product(array_fill(0, count($domain), $this->range->getElements())) as $values) {
            yield Values::makeFunction($domain, $values, isSorted: true);
        }
    }

    protected function enumerate(): array
    {
        return iterator_to_array($this->stream(), false);
    }

    protected function computeKey(): string
    {
        return $this->isFinite() ? parent::computeKey() : '~[' . $this->domain->getKey() . '->' . $this->range->getKey() . ']';
    }
}
