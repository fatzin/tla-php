<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/** A TLC integer. TLC integers are 32-bit: leaving that range is an overflow error. */
final class IntValue extends Value
{
    public const int MIN = -2147483648;
    public const int MAX = 2147483647;

    /** @var array<int, IntValue> */
    private static array $small = [];

    private function __construct(public readonly int $value)
    {
    }

    public static function of(int $value, string $operation = ''): self
    {
        if ($value < self::MIN || $value > self::MAX) {
            throw new TlaEvaluationError('Overflow' . ($operation === '' ? '' : " in {$operation}") . '. TLC integers are 32-bit.');
        }
        if ($value >= -16 && $value <= 256) {
            return self::$small[$value] ??= new self($value);
        }
        return new self($value);
    }

    protected function computeKey(): string
    {
        return "i{$this->value};";
    }

    public function getFamily(): Family
    {
        return Family::Int;
    }
}
