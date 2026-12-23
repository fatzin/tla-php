<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** `SUBSET S`, enumerated only when needed. */
final class PowerSetValue extends SetValue
{
    public function __construct(public readonly SetValue $base)
    {
    }

    public function contains(Value $value): bool
    {
        if (!$value instanceof SetValue) {
            return Values::failMembership($value, $this);
        }
        foreach ($value->getElements() as $element) {
            if (!$this->base->contains($element)) {
                return false;
            }
        }
        return true;
    }

    public function isFinite(): bool
    {
        return $this->base->isFinite();
    }

    public function size(): int
    {
        return $this->toSize(2 ** $this->base->size());
    }

    protected function enumerate(): array
    {
        $subsets = [];
        foreach ($this->iterate() as $subset) {
            $subsets[] = $subset;
        }
        return $subsets;
    }

    /** Smaller subsets first, and those of one size by their elements: the order of sets in Values::compare. */
    public function iterate(): iterable
    {
        $base = $this->base->getElements();
        $last = count($base) - 1;
        for ($size = 0; $size <= $last + 1; $size++) {
            $chosen = $size === 0 ? [] : range(0, $size - 1);
            $subset = array_slice($base, 0, $size);
            while (true) {
                yield new EnumSetValue($subset);
                // The rightmost position that can still move, and those after it right behind.
                for ($at = $size - 1; $at >= 0 && $chosen[$at] === $last - ($size - 1 - $at); $at--);
                if ($at < 0) {
                    break;
                }
                for ($next = $chosen[$at] + 1; $at < $size; $at++, $next++) {
                    $chosen[$at] = $next;
                    $subset[$at] = $base[$next];
                }
            }
        }
    }

    protected function computeKey(): string
    {
        return $this->isFinite() ? parent::computeKey() : '~SUBSET' . $this->base->getKey();
    }
}
