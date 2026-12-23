<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

/** Code where PHP only warns and goes on with null; the model stops there instead. */
final class Warnings
{
    /** @var list<int> */
    private array $scores = [1];
    /** @var array<string, int> */
    private array $stock = ['apple' => 1];
    private int $last = 0;

    /** @param int<0, 2> $index */
    public function read(int $index): void
    {
        $this->last = $this->scores[$index] ?? $this->scores[0];
        $this->last = $this->scores[$index];
    }

    /** @param 'apple'|'pear' $fruit */
    public function take(string $fruit): int
    {
        if ($this->last > 0 && $this->stock[$fruit] > 0) {
            $this->stock[$fruit]--;
        }
        return count($this->stock);
    }

    /** @param 'apple'|'pear' $fruit */
    public function forget(string $fruit): void
    {
        unset($this->stock[$fruit]);
    }

    public function drop(): void
    {
        array_pop($this->scores);
    }

    public function safe(): int
    {
        return ($this->stock['apple'] ?? 0) + ($this->scores[0] ?? 0);
    }
}
