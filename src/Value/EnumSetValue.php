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
    /** Whether there is a typed model value among the elements, which only model values can be compared with. */
    private bool $hasTyped = false;
    /** @var array<string, true>|null the shapes of the elements */
    private ?array $shapes = null;

    /** @param list<Value> $sortedElements sorted in TLC's order, no duplicates */
    public function __construct(private readonly array $sortedElements)
    {
        if (count($sortedElements) > self::$maxSize) {
            self::checkSize(count($sortedElements));
        }
    }

    /** The set with one more element. */
    public function with(Value $value): self
    {
        $elements = $this->sortedElements;
        // It goes before the first element that is not smaller.
        $low = 0;
        $high = count($elements);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            $order = Values::compare($elements[$middle], $value);
            if ($order === 0) {
                return $this;
            }
            if ($order < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        array_splice($elements, $low, 0, [$value]);
        return new self($elements);
    }

    public function contains(Value $value): bool
    {
        if ($this->members === null) {
            $this->members = [];
            foreach ($this->sortedElements as $element) {
                $this->members[$element->getKey()] = true;
                if ($element->getFamily() !== Family::Model) {
                    $this->family ??= $element->getFamily();
                } elseif ($element instanceof ModelValue && $element->type !== null) {
                    $this->hasTyped = true;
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
        } elseif (($family === Family::Function || $family === Family::Set || $this->hasTyped) && !$this->isComparable($value)) {
            // Not found, but `<<1>> \in {<<"a">>}` is an error, as `1 = "a"` is. So is `1 \in {q_1}`, of a typed model value.
            foreach ($this->sortedElements as $element) {
                Values::equals($value, $element);
            }
        }
        return false;
    }

    /** Whether comparing the value with the elements cannot be an error. */
    private function isComparable(Value $value): bool
    {
        if ($this->shapes === null) {
            $this->shapes = [];
            foreach ($this->sortedElements as $element) {
                $this->shapes[$element->getShape()] = true;
            }
        }
        $shape = $value->getShape();
        foreach ($this->shapes as $other => $_) {
            if (!Shape::areComparable($shape, (string) $other)) {
                return false;
            }
        }
        return true;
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
