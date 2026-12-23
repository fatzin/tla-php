<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** A function whose domain is a nonempty set of strings. Fields are kept sorted. */
final class RecordValue extends FunctionLike
{
    /** @var array<string, Value> */
    public readonly array $fields;

    /** @param array<string, Value> $fields */
    public function __construct(array $fields, bool $isSorted = false)
    {
        if (!$isSorted) {
            ksort($fields, SORT_STRING);
        }
        $this->fields = $fields;
    }

    /** The record with another value for one of its fields. */
    public function with(string $field, Value $value): self
    {
        $fields = $this->fields;
        $fields[$field] = $value;
        return new self($fields, isSorted: true);
    }

    public function apply(Value $arg): ?Value
    {
        return $arg instanceof StringValue ? ($this->fields[$arg->value] ?? null) : null;
    }

    public function getDomain(): SetValue
    {
        return Values::makeSet(array_map(fn ($name) => new StringValue((string) $name), array_keys($this->fields)));
    }

    public function getPairs(): array
    {
        $domain = array_map(fn ($name) => new StringValue((string) $name), array_keys($this->fields));
        return [$domain, array_values($this->fields)];
    }

    protected function computeKey(): string
    {
        $key = '[';
        foreach ($this->fields as $name => $value) {
            $key .= strlen((string) $name) . ':' . $name . $value->getKey();
        }
        return $key . ']';
    }
}
