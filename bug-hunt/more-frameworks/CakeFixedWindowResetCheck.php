<?php

namespace Checks;

use Cake\Http\RateLimit\FixedWindowRateLimiter;
use TlaPhp\Php\Attribute\{Invariant, Values};

final class SimpleCache implements \Psr\SimpleCache\CacheInterface
{
    public array $data = [];

    public function get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool { $this->data[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->data[$key]); return true; }
    public function clear(): bool { $this->data = []; return true; }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { return []; }
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool { return true; }
    public function deleteMultiple(iterable $keys): bool { return true; }
    public function has(string $key): bool { return isset($this->data[$key]); }
}

final class ClockedFixedWindow extends FixedWindowRateLimiter
{
    protected function currentTime(): float
    {
        return 1_000_000.0;
    }
}

/** reset(): "Reset rate limit for an identifier". Two attempts per window of 60 seconds or of an hour. */
final class CakeFixedWindowResetCheck
{
    private SimpleCache $cache;
    private int $sinceReset = 0;
    private bool $wasRefusedTooEarly = false;

    public function __construct(#[Values(60, 3600)] private int $window)
    {
        $this->cache = new SimpleCache();
    }

    public function attempt(): void
    {
        $result = (new ClockedFixedWindow($this->cache))->attempt('login', 2, $this->window);
        if ($result['allowed']) {
            $this->sinceReset++;
        } elseif ($this->sinceReset < 2) {
            $this->wasRefusedTooEarly = true;
        }
    }

    public function reset(): void
    {
        (new ClockedFixedWindow($this->cache))->reset('login');
        $this->sinceReset = 0;
    }

    #[Invariant]
    public function afterAResetThereIsRoomAgain(): bool
    {
        return !$this->wasRefusedTooEarly;
    }
}
