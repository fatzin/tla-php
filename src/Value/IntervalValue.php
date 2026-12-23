<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/** `low..high`. Empty when low > high. */
final class IntervalValue extends SetValue
{
    public function __construct(public readonly int $low, public readonly int $high)
    {
    }

    public function contains(Value $value): bool
    {
        if ($value instanceof IntValue) {
            return $value->value >= $this->low && $value->value <= $this->high;
        }
        if ($this->low > $this->high || ($value instanceof ModelValue && $value->type === null)) {
            return false;
        }
        throw new TlaEvaluationError('Attempted to check if the non-integer ' . Values::format($value) . " is in {$this->low}..{$this->high}");
    }

    public function isFinite(): bool
    {
        return true;
    }

    public function size(): int
    {
        return max(0, $this->high - $this->low + 1);
    }

    protected function enumerate(): array
    {
        $elements = [];
        for ($number = $this->low; $number <= $this->high; $number++) {
            $elements[] = IntValue::of($number);
        }
        return $elements;
    }
}
