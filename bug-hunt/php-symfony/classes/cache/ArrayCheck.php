<?php
namespace Scratch;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use TlaPhp\Php\Attribute\{Invariant, Range, Values, Constraint};

/** ArrayAdapter as an LRU cache of 2 items, used through the PSR-6 methods. */
final class ArrayCheck
{
    private ArrayAdapter $pool;
    /** most recently used last: the keys that should be cached */
    private array $lru = [];
    private int $ops = 0;
    private bool $missedAHit = false;
    private bool $falseHit = false;

    public function __construct()
    {
        $this->pool = new ArrayAdapter(0, false, 0, 2);
    }

    public function put(#[Values('a', 'b', 'c')] string $key): void
    {
        $this->ops++;
        $item = $this->pool->getItem($key);
        $item->set($key);
        $this->pool->save($item);
        $this->lru = array_values(array_filter($this->lru, fn ($k) => $k !== $key));
        $this->lru[] = $key;
        if (count($this->lru) > 2) {
            array_shift($this->lru);
        }
    }

    public function read(#[Values('a', 'b', 'c')] string $key): void
    {
        $this->ops++;
        $hit = $this->pool->getItem($key)->isHit();
        $should = in_array($key, $this->lru, true);
        if ($hit && !$should) {
            $this->falseHit = true;
        }
        if (!$hit && $should) {
            $this->missedAHit = true;
        }
        if ($hit) {
            $this->lru = array_values(array_filter($this->lru, fn ($k) => $k !== $key));
            $this->lru[] = $key;
        }
    }

    public function drop(#[Values('a', 'b', 'c')] string $key): void
    {
        $this->ops++;
        $this->pool->deleteItem($key);
        $this->lru = array_values(array_filter($this->lru, fn ($k) => $k !== $key));
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->ops <= 6;
    }

    #[Invariant]
    public function neverMoreThanMaxItems(): bool
    {
        return count($this->pool->getValues()) <= 2;
    }

    #[Invariant]
    public function everythingKeptIsAHit(): bool
    {
        return !$this->missedAHit;
    }

    #[Invariant]
    public function nothingEvictedIsAHit(): bool
    {
        return !$this->falseHit;
    }
}
