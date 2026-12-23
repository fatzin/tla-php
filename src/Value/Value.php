<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/**
 * A TLC value.
 *
 * Every value has one canonical form: a function whose domain is 1..n is always
 * a TupleValue, one whose domain is a nonempty set of strings is always a
 * RecordValue. So two values are equal exactly when their keys are equal.
 */
abstract class Value implements \Stringable
{
    private ?string $key = null;
    private ?string $shape = null;

    /** A canonical encoding: equal values have equal keys. Used for hashing and fingerprints. */
    public function getKey(): string
    {
        return $this->key ??= $this->computeKey();
    }

    /** The kinds of values it is made of; see Shape. */
    public function getShape(): string
    {
        return $this->shape ??= Shape::of($this);
    }

    abstract protected function computeKey(): string;

    abstract public function getFamily(): Family;

    public function __toString(): string
    {
        return Values::format($this);
    }
}
