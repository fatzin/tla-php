<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\{Invariant, Values, Range};

final class T1
{
    /** @var array<string, int> */
    private array $places = [];
    private bool $broken = false;

    /**
     * @param 'a'|'b' $place
     * @param int<1, 2> $nbToken
     */
    public function mark(string $place, int $nbToken): void
    {
        if ($nbToken < 1) {
            throw new \InvalidArgumentException('x');
        }
        $this->places[$place] = ($this->places[$place] ?? 0) + $nbToken;
    }

    #[Invariant]
    public function ok(): bool
    {
        return !$this->broken;
    }
}
