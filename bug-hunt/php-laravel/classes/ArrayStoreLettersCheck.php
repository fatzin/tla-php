<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Cache\ArrayStore;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

/**
 * The real Illuminate\Cache\ArrayStore. Documented (Cache contract): get() gives what put() stored,
 * forget() removes it, touch() extends the life of an item without changing it, flush() empties the store.
 * $model is what each key must hold. The clock stands still, so nothing expires: touch() only has to keep the value.
 */
final class ArrayStoreLettersCheck extends ArrayStore
{
    /** @var array<string, int> */
    private array $model = [];

    public function __construct()
    {
        parent::__construct(false, null);
    }

    public function put(#[Values('a', 'b', 'c')] $key, #[Values(7, 8)] $value, #[Values(0)] $seconds)
    {
        $this->model[$key] = $value;
        return parent::put($key, $value, $seconds);
    }

    public function forget(#[Values('a', 'b', 'c')] $key)
    {
        unset($this->model[$key]);
        return parent::forget($key);
    }

    public function touch(#[Values('a', 'b', 'c')] $key, #[Values(60)] $seconds)
    {
        if (($this->storage[$key]['expiresAt'] ?? 0) !== 0) {
            return false; // the stand-in for Carbon has no getPreciseTimestamp(): only items without expiry are touched
        }
        return parent::touch($key, $seconds);
    }

    /** Stands for the clock, which is not modelled: now is 1000. */
    protected function calculateExpiration($seconds)
    {
        return $seconds > 0 ? 1000 + $seconds : 0;
    }

    public function flush()
    {
        $this->model = [];
        return parent::flush();
    }

    #[Ignore('read only')] public function get($key) { return parent::get($key); }
    #[Ignore('not used here')] public function increment($key, $value = 1) { return parent::increment($key, $value); }
    #[Ignore('not used here')] public function decrement($key, $value = 1) { return parent::decrement($key, $value); }
    #[Ignore('not used here')] public function forever($key, $value) { return parent::forever($key, $value); }
    #[Ignore('not used here')] public function lock($name, $seconds = 0, $owner = null) { return parent::lock($name, $seconds, $owner); }
    #[Ignore('not used here')] public function restoreLock($name, $owner) { return parent::restoreLock($name, $owner); }
    #[Ignore('read only')] public function all($unserialize = true) { return parent::all($unserialize); }
    #[Ignore('not used here')] public function flushLocks(): bool { return parent::flushLocks(); }
    #[Ignore('read only')] public function many(array $keys) { return parent::many($keys); }
    #[Ignore('not used here')] public function putMany(array $values, $seconds) { return parent::putMany($values, $seconds); }
    #[Ignore('not used here')] public function tags($names) { return parent::tags($names); }

    #[Invariant]
    public function everyKeyHoldsWhatWasPut(): bool
    {
        foreach (['a', 'b', 'c'] as $key) {
            if (($this->storage[$key]['value'] ?? null) !== ($this->model[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }
}
