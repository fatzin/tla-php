<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/** `Nat`, `Int` or `STRING`. */
final class InfiniteSetValue extends SetValue
{
    public function __construct(public readonly string $name)
    {
    }

    public function contains(Value $value): bool
    {
        if ($value instanceof ModelValue && $value->type === null) {
            return false;
        }
        return match ($this->name) {
            'Nat' => $value instanceof IntValue ? $value->value >= 0 : $this->fail($value),
            'Int' => $value instanceof IntValue ? true : $this->fail($value),
            'STRING' => $value instanceof StringValue ? true : $this->fail($value),
        };
    }

    private function fail(Value $value): never
    {
        throw new TlaEvaluationError('Attempted to check if ' . Values::format($value) . " is in {$this->name}");
    }

    public function isFinite(): bool
    {
        return false;
    }

    protected function enumerate(): array
    {
        return [];
    }

    protected function computeKey(): string
    {
        return "~{$this->name}";
    }
}
