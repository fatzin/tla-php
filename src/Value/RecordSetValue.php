<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** `[a : S, b : T]`, enumerated only when needed. */
final class RecordSetValue extends SetValue
{
    /** @var array<string, SetValue> */
    public readonly array $fields;

    /** @param array<string, SetValue> $fields */
    public function __construct(array $fields)
    {
        ksort($fields, SORT_STRING);
        $this->fields = $fields;
    }

    public function contains(Value $value): bool
    {
        if (!$value instanceof FunctionLike) {
            return Values::failMembership($value, $this);
        }
        $value = Values::canonical($value);
        if (!$value instanceof RecordValue || array_keys($value->fields) !== array_keys($this->fields)) {
            return false;
        }
        foreach ($this->fields as $name => $set) {
            if (!$set->contains($value->fields[$name])) {
                return false;
            }
        }
        return true;
    }

    public function isFinite(): bool
    {
        foreach ($this->fields as $set) {
            if (!$set->isFinite()) {
                return false;
            }
        }
        return true;
    }

    public function size(): int
    {
        $size = 1;
        foreach ($this->fields as $set) {
            $size *= $set->size();
        }
        return $this->toSize($size);
    }

    /** Lexicographic over the sorted field names, which is TLC's order. */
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
        $names = array_map('strval', array_keys($this->fields));
        foreach (Values::product(array_map(fn (SetValue $set) => $set->getElements(), array_values($this->fields))) as $values) {
            yield new RecordValue(array_combine($names, $values));
        }
    }

    protected function enumerate(): array
    {
        return iterator_to_array($this->stream(), false);
    }

    protected function computeKey(): string
    {
        if ($this->isFinite()) {
            return parent::computeKey();
        }
        $key = '~[';
        foreach ($this->fields as $name => $set) {
            $key .= "{$name}:" . $set->getKey();
        }
        return $key . ']';
    }
}
