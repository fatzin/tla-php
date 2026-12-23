<?php

declare(strict_types=1);

namespace TlaPhp\Value;

final class StringValue extends Value
{
    public function __construct(public readonly string $value)
    {
    }

    protected function computeKey(): string
    {
        return 's' . strlen($this->value) . ':' . $this->value;
    }

    public function getFamily(): Family
    {
        return Family::String;
    }
}
