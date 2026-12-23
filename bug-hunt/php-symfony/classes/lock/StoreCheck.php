<?php
namespace Scratch;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Store\InMemoryStore;
use TlaPhp\Php\Attribute\{Invariant, Range, Ignore};

/** The real InMemoryStore, driven by three clients that each own a Key for the same resource. */
final class StoreCheck extends InMemoryStore
{
    /** @var list<Key> */
    private array $keys = [];
    /** @var array<int, string> what each client believes it holds: 'w', 'r', or absent */
    private array $held = [];

    public function __construct()
    {
        $this->keys = [new Key('r'), new Key('r'), new Key('r')];
    }

    public function acquire(#[Range(0, 2)] int $c): void
    {
        try {
            $this->save($this->keys[$c]);
            $this->held[$c] = 'w';
        } catch (LockConflictedException) {
        }
    }

    public function acquireRead(#[Range(0, 2)] int $c): void
    {
        try {
            $this->saveRead($this->keys[$c]);
            $this->held[$c] = 'r';
        } catch (LockConflictedException) {
        }
    }

    public function release(#[Range(0, 2)] int $c): void
    {
        $this->delete($this->keys[$c]);
        unset($this->held[$c]);
    }

    #[Ignore('takes a Key, use acquire(), acquireRead() and release()')]
    public function save(Key $key): void
    {
        parent::save($key);
    }

    #[Ignore('takes a Key')]
    public function saveRead(Key $key): void
    {
        parent::saveRead($key);
    }

    #[Ignore('takes a Key')]
    public function delete(Key $key): void
    {
        parent::delete($key);
    }

    #[Ignore('takes a Key')]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        parent::putOffExpiration($key, $ttl);
    }

    #[Ignore('read only')]
    public function exists(Key $key): bool
    {
        return parent::exists($key);
    }

    #[Invariant]
    public function oneWriterAndNoOtherHolder(): bool
    {
        $writers = array_keys(array_filter($this->held, fn ($h) => $h === 'w'));
        return count($writers) === 0 || count($this->held) === 1;
    }

    #[Invariant]
    public function existsAgreesWithWhatClientsWereTold(): bool
    {
        foreach ([0, 1, 2] as $c) {
            if ($this->exists($this->keys[$c]) !== isset($this->held[$c])) {
                return false;
            }
        }
        return true;
    }
}
