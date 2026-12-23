<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/** A finite set stored as a sorted list. Build it with Values::makeSet. */
final class EnumSetValue extends SetValue
{
    /** @var array<string, true>|null keys of the elements, built on the first membership test */
    private ?array $members = null;
    private ?Family $family = null;

    /** @param list<Value> $sortedElements sorted in TLC's order, no duplicates */
    public function __construct(private readonly array $sortedElements)
    {
        if (count($sortedElements) > self::$maxSize) {
            self::checkSize(count($sortedElements));
        }
    }

    public function contains(Value $value): bool
    {
        if ($this->members === null) {
            $this->members = [];
            foreach ($this->sortedElements as $element) {
                $this->members[$element->getKey()] = true;
                if ($element->getFamily() !== Family::Model) {
                    $this->family ??= $element->getFamily();
                }
            }
        }
        if (isset($this->members[$value->getKey()])) {
            return true;
        }
        $family = $value->getFamily();
        if ($this->family !== null && $family !== $this->family) {
            if ($family !== Family::Model || ($value instanceof ModelValue && $value->type !== null)) {
                throw new TlaEvaluationError(
                    'Attempted to check if ' . Values::format($value) . " ({$family->value}) is in a set of {$this->family->value}s: "
                    . Values::format($this),
                );
            }
        } elseif ($family === Family::Function || $family === Family::Set) {
            // Not found, but `<<1>> \in {<<"a">>}` is an error, as `1 = "a"` is.
            foreach ($this->sortedElements as $element) {
                Values::equals($value, $element);
            }
        }
        return false;
    }

    public function isFinite(): bool
    {
        return true;
    }

    protected function enumerate(): array
    {
        return $this->sortedElements;
    }

    public function size(): int
    {
        return count($this->sortedElements);
    }
}
