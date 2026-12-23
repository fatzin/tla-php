<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;
use TlaPhp\Php\Attribute\Values;

/** Maps, lists, nested arrays and loops over them. */
final class Inventory
{
    private const int LIMIT = 2;

    /** @var array<string, int> */
    private array $stock = [];
    /** @var array<string, list<int>> */
    private array $history = ['apple' => []];
    /** @var array<int, bool> */
    private array $shelves = [3 => true, -1 => false];

    public function add(#[Values('apple', 'pear')] string $item, #[Range(-1, 2)] int $count): int
    {
        $this->stock[$item] = ($this->stock[$item] ?? 0) + $count;
        if ($this->stock[$item] < 0 || $this->stock[$item] > self::LIMIT) {
            unset($this->stock[$item]);
            throw new \RangeException('Reset');
        }
        if (count($this->history[$item] ?? []) < 1) {
            $this->history[$item][] = $count;
        }
        return $this->total();
    }

    public function removeEverywhere(#[Range(0, 1)] int $count): void
    {
        foreach ($this->stock as $item => $amount) {
            if ($amount <= $count) {
                unset($this->stock[$item]);
                continue;
            }
            $this->stock[$item] -= $count;
        }
    }

    public function rewrite(): void
    {
        foreach ($this->history as $item => $counts) {
            $this->history[$item] = array_map(fn (int $count): int => $count * $count % 3, $counts);
        }
        $this->shelves[3] = !$this->shelves[3];
    }

    public function forget(#[Values('apple', 'pear')] string $item): bool
    {
        if (!isset($this->history[$item])) {
            return false;
        }
        unset($this->history[$item], $this->shelves[-1]);
        return true;
    }

    /** @return array<string, int> */
    public function scarce(): array
    {
        return array_filter($this->stock, fn ($amount) => $amount < 2);
    }

    private function total(): int
    {
        $total = 0;
        foreach ($this->stock as $amount) {
            $total += $amount;
        }
        return $total;
    }

    #[Invariant]
    public function totalsAgree(): bool
    {
        return $this->total() === array_sum($this->stock);
    }

    #[Invariant]
    public function isWithinLimits(): bool
    {
        foreach ($this->stock as $item => $amount) {
            if ($amount < 0 || $amount > self::LIMIT || !array_key_exists($item, $this->stock)) {
                return false;
            }
        }
        return count($this->stock) <= 2;
    }
}
