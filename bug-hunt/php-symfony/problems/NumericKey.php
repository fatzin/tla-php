<?php
// In PHP a string key such as '1' is stored as the integer 1. is_int($key) is true for it, and ['1' => 1] === [1 => 1].
use TlaPhp\Php\Attribute\Invariant;

final class NumericKey
{
    private array $places = [];
    private bool $put = false;

    public function put(): void
    {
        $this->places['1'] = 1;
        $this->put = true;
    }

    #[Invariant]
    public function keysAreInts(): bool
    {
        foreach ($this->places as $key => $_) {
            if (!is_int($key)) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function sameAsIntKey(): bool
    {
        return !$this->put || $this->places === [1 => 1];
    }
}
