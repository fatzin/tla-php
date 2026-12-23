<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/**
 * `UNION S`, kept lazy when a member of S is infinite, so that membership can
 * be tested without enumerating, as TLC's UnionValue does.
 */
final class UnionSetValue extends SetValue
{
    public function __construct(public readonly SetValue $sets)
    {
    }

    public function contains(Value $value): bool
    {
        foreach ($this->sets->iterate() as $set) {
            if ($this->toSet($set)->contains($value)) {
                return true;
            }
        }
        return false;
    }

    public function isFinite(): bool
    {
        if (!$this->sets->isFinite()) {
            return false;
        }
        foreach ($this->sets->iterate() as $set) {
            if (!$this->toSet($set)->isFinite()) {
                return false;
            }
        }
        return true;
    }

    protected function enumerate(): array
    {
        if ($this->sets->size() === 1) {
            foreach ($this->sets->iterate() as $set) {
                return $this->toSet($set)->getElements();
            }
        }
        $elements = [];
        foreach ($this->sets->iterate() as $set) {
            array_push($elements, ...$this->toSet($set)->getElements());
        }
        return Values::makeSet($elements)->getElements();
    }

    protected function computeKey(): string
    {
        return $this->isFinite() ? parent::computeKey() : '~UNION' . $this->sets->getKey();
    }

    private function toSet(Value $value): SetValue
    {
        return $value instanceof SetValue
            ? $value
            : throw new TlaEvaluationError('Attempted to compute UNION of a set containing the non-set ' . Values::format($value));
    }
}
