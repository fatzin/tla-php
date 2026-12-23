<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** A function with domain 1..n, including the empty function `<<>>`. */
final class TupleValue extends FunctionLike
{
    /** @param list<Value> $elements */
    public function __construct(public readonly array $elements)
    {
    }

    public function apply(Value $arg): ?Value
    {
        if (!$arg instanceof IntValue) {
            return null;
        }
        return $this->elements[$arg->value - 1] ?? null;
    }

    public function getDomain(): SetValue
    {
        return new IntervalValue(1, count($this->elements));
    }

    public function getPairs(): array
    {
        $domain = [];
        foreach ($this->elements as $index => $_element) {
            $domain[] = IntValue::of($index + 1);
        }
        return [$domain, $this->elements];
    }

    protected function computeKey(): string
    {
        $key = '<';
        foreach ($this->elements as $element) {
            $key .= $element->getKey();
        }
        return $key . '>';
    }
}
