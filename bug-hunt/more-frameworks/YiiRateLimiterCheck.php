<?php

namespace Checks;

use TlaPhp\Php\Attribute\{Invariant, Range};
use Yiisoft\Yii\RateLimiter\Counter;
use Yiisoft\Yii\RateLimiter\Storage\StorageInterface;
use Yiisoft\Yii\RateLimiter\Time\TimerInterface;

final class OneStorage implements StorageInterface
{
    public ?float $value = null;
    public function saveIfNotExists(string $key, float $value, int $ttl): bool { $this->value = $value; return true; }
    public function saveCompareAndSwap(string $key, float $oldValue, float $newValue, int $ttl): bool { $this->value = $newValue; return true; }
    public function get(string $key): ?float { return $this->value; }
}

final class StoppedTimer implements TimerInterface
{
    public function nowInMilliseconds(): float { return 1_000_000.0; }
}

/** README: "2 is the maximum number of counter increments (requests) that could be performed before increments are limited". */
final class YiiRateLimiterCheck
{
    private OneStorage $storage;
    private int $granted = 0;
    private bool $wasRefusedTooEarly = false;

    public function __construct(#[Range(1, 3)] private int $limit)
    {
        $this->storage = new OneStorage();
    }

    public function hit(): void
    {
        $state = (new Counter($this->storage, $this->limit, 60, timer: new StoppedTimer()))->hit('ip');
        if (!$state->isLimitReached()) {
            $this->granted++;
        } elseif ($this->granted < $this->limit) {
            $this->wasRefusedTooEarly = true;
        }
    }

    #[Invariant]
    public function neverMoreThanTheLimit(): bool { return $this->granted <= $this->limit; }

    #[Invariant]
    public function theWholeLimitCanBeUsed(): bool { return !$this->wasRefusedTooEarly; }
}
