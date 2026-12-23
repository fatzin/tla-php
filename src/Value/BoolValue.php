<?php

declare(strict_types=1);

namespace TlaPhp\Value;

final class BoolValue extends Value
{
    private static ?self $true = null;
    private static ?self $false = null;

    private function __construct(public readonly bool $value)
    {
    }

    public static function of(bool $value): self
    {
        return $value ? (self::$true ??= new self(true)) : (self::$false ??= new self(false));
    }

    protected function computeKey(): string
    {
        return $this->value ? 'T' : 'F';
    }

    public function getFamily(): Family
    {
        return Family::Bool;
    }
}
