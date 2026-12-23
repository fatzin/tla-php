<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Randomness;

/** A set. Some sets are lazy (SUBSET S, [S -> T], Nat) and are enumerated only when needed. */
abstract class SetValue extends Value
{
    /** TLC's limit, without -maxSetSize. */
    public const int MAX_SIZE = 1000000;
    /** The most elements of a set that may be enumerated. */
    public static int $maxSize = self::MAX_SIZE;

    abstract public function contains(Value $value): bool;

    abstract public function isFinite(): bool;

    /**
     * The elements in TLC's order.
     *
     * @return list<Value>
     */
    abstract protected function enumerate(): array;

    /** @var list<Value>|null */
    private ?array $elements = null;

    /** @return list<Value> */
    public function getElements(): array
    {
        if (!$this->isFinite()) {
            throw new TlaEvaluationError('TLC cannot enumerate the infinite set ' . Values::format($this));
        }
        return $this->elements ??= $this->enumerateWithinLimit();
    }

    /** @return list<Value> */
    private function enumerateWithinLimit(): array
    {
        if ($this instanceof PowerSetValue || $this instanceof FunctionSetValue || $this instanceof RecordSetValue || $this instanceof ProductSetValue) {
            self::checkSize(Randomness::estimateSize($this));
        }
        $elements = $this->enumerate();
        if (count($elements) > self::$maxSize && !$this instanceof IntervalValue) {
            self::checkSize(count($elements));
        }
        return $elements;
    }

    /** A number of elements, which TLC keeps in 32 bits. */
    protected function toSize(int|float $size): int
    {
        return is_int($size) ? $size : throw new TlaEvaluationError("Overflow when computing the number of elements in:\n" . Values::format($this));
    }

    protected static function checkSize(int|float $size): void
    {
        if ($size > self::$maxSize) {
            throw new TlaEvaluationError('Attempted to construct a set with too many elements (>' . self::$maxSize . ').');
        }
    }

    /**
     * The elements in TLC's order, one at a time. Lazy sets such as `[S -> T]`
     * stream their elements instead of building the whole list.
     *
     * @return iterable<Value>
     */
    public function iterate(): iterable
    {
        return $this->getElements();
    }

    public function size(): int
    {
        return count($this->getElements());
    }

    public function getFamily(): Family
    {
        return Family::Set;
    }

    protected function computeKey(): string
    {
        if (!$this->isFinite()) {
            // An infinite set is known by how it is written, such as [S -> Int].
            return '~' . Values::format($this);
        }
        $key = '{';
        foreach ($this->getElements() as $element) {
            $key .= $element->getKey();
        }
        return $key . '}';
    }

    /** The same set as an enumerated set. */
    public function toEnum(): EnumSetValue
    {
        return $this instanceof EnumSetValue ? $this : new EnumSetValue($this->getElements());
    }
}
