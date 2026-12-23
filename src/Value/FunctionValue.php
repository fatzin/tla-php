<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/**
 * A finite function that is neither a tuple nor a record. Build it with
 * Values::makeFunction, which picks the canonical form.
 */
final class FunctionValue extends FunctionLike
{
    /**
     * @param list<Value> $domain sorted in TLC's order, no duplicates
     * @param list<Value> $values
     * @param array<string, int>|null $index position of each element of the domain by its key, built when first needed
     */
    public function __construct(public readonly array $domain, public readonly array $values, private ?array $index = null)
    {
    }

    /** The function with another value for one element of its domain. */
    public function with(Value $arg, Value $value): self
    {
        $values = $this->values;
        $values[$this->getIndex()[$arg->getKey()]] = $value;
        return new self($this->domain, $values, $this->index);
    }

    /** @return array<string, int> */
    private function getIndex(): array
    {
        if ($this->index === null) {
            $this->index = [];
            foreach ($this->domain as $position => $element) {
                $this->index[$element->getKey()] = $position;
            }
        }
        return $this->index;
    }

    public function apply(Value $arg): ?Value
    {
        $position = $this->getIndex()[$arg->getKey()] ?? null;
        return $position === null ? null : $this->values[$position];
    }

    public function getDomain(): SetValue
    {
        return new EnumSetValue($this->domain);
    }

    public function getPairs(): array
    {
        return [$this->domain, $this->values];
    }
}
