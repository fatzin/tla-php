<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** A function: a tuple, a record, a finite function, or a lazily computed one. */
abstract class FunctionLike extends Value
{
    /** The value at `arg`, or null when `arg` is not in the domain. */
    abstract public function apply(Value $arg): ?Value;

    abstract public function getDomain(): SetValue;

    /**
     * The domain in TLC's order and the matching values.
     *
     * @return array{list<Value>, list<Value>}
     */
    abstract public function getPairs(): array;

    public function getFamily(): Family
    {
        return Family::Function;
    }

    protected function computeKey(): string
    {
        [$domain, $values] = $this->getPairs();
        $key = '(';
        foreach ($domain as $index => $element) {
            $key .= $element->getKey() . $values[$index]->getKey();
        }
        return $key . ')';
    }
}
