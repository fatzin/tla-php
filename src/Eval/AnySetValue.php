<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Value\SetValue;
use TlaPhp\Value\Value;

/** `Any` from the TLC module: a set that contains every value. */
final class AnySetValue extends SetValue
{
    public function contains(Value $value): bool
    {
        return true;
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
        return '~Any';
    }
}
