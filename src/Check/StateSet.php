<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/**
 * The states found, as 16-byte fingerprints numbered from 0 in the order they
 * were added, each with the number of the state it was reached from.
 *
 * A PHP array would take about 140 bytes per state. Here a hash table of
 * strings, each the fingerprints and numbers of one bucket put together, takes
 * about 25, and is searched with strpos.
 */
final class StateSet implements \Countable
{
    private const FINGERPRINT = 16;
    private const ENTRY = self::FINGERPRINT + 4;
    /** Buckets split in two when they hold this many states on average. */
    private const LOAD = 24;
    private const MAX_BUCKETS = 1 << 24;
    private const NONE = 0xFFFFFFFF;

    /** @var list<string> entries: a fingerprint and its number, 32 bits */
    private array $buckets;
    private int $mask;
    private int $count = 0;
    /** 32 bits per state: the state it was reached from, or NONE. */
    private string $parents = '';

    public function __construct()
    {
        $this->buckets = array_fill(0, 256, '');
        $this->mask = 255;
    }

    public function count(): int
    {
        return $this->count;
    }

    /** The number of a state, or null when it was not added. */
    public function find(string $fingerprint): ?int
    {
        $bucket = $this->buckets[$this->bucketOf($fingerprint)];
        for ($at = 0; ($at = strpos($bucket, $fingerprint, $at)) !== false; $at++) {
            if ($at % self::ENTRY === 0) {
                return unpack('V', $bucket, $at + self::FINGERPRINT)[1];
            }
        }
        return null;
    }

    public function has(string $fingerprint): bool
    {
        $bucket = $this->buckets[$this->bucketOf($fingerprint)];
        for ($at = 0; ($at = strpos($bucket, $fingerprint, $at)) !== false; $at++) {
            if ($at % self::ENTRY === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adds a state that is not in the set.
     *
     * @param int|null $parent the state it was reached from, null for an initial state
     * @return int its number
     */
    public function add(string $fingerprint, ?int $parent = null): int
    {
        if ($this->count >= self::LOAD * ($this->mask + 1) && $this->mask + 1 < self::MAX_BUCKETS) {
            $this->grow();
        }
        $this->buckets[$this->bucketOf($fingerprint)] .= $fingerprint . pack('V', $this->count);
        $this->parents .= pack('V', $parent ?? self::NONE);
        return $this->count++;
    }

    /** @return non-empty-list<int> the states from an initial one to the given one */
    public function pathTo(int $state): array
    {
        $path = [$state];
        while (($state = unpack('V', $this->parents, $state * 4)[1]) !== self::NONE) {
            $path[] = $state;
        }
        return array_reverse($path);
    }

    public function countInitial(): int
    {
        $initial = 0;
        for ($state = 0; $state < $this->count; $state++) {
            $initial += unpack('V', $this->parents, $state * 4)[1] === self::NONE ? 1 : 0;
        }
        return $initial;
    }

    /**
     * The fingerprints of some states. This reads the whole set: ask for all
     * of them at once.
     *
     * @param list<int> $states
     * @return list<string>
     */
    public function getFingerprints(array $states): array
    {
        $found = array_fill_keys($states, '');
        foreach ($this->buckets as $bucket) {
            for ($at = 0, $length = strlen($bucket); $at < $length; $at += self::ENTRY) {
                $state = unpack('V', $bucket, $at + self::FINGERPRINT)[1];
                if (isset($found[$state])) {
                    $found[$state] = substr($bucket, $at, self::FINGERPRINT);
                }
            }
        }
        return array_map(static fn (int $state) => $found[$state], $states);
    }

    /** @return iterable<array<int, string>|string> the set in parts, for restore */
    public function export(): iterable
    {
        yield $this->parents;
        for ($at = 0; $at <= $this->mask; $at += 4096) {
            yield array_slice($this->buckets, $at, 4096);
        }
    }

    /** @param array<int, string>|string $part */
    public function restore(array|string $part): void
    {
        if (is_string($part)) {
            $this->parents = $part;
            $this->count = intdiv(strlen($part), 4);
            $this->buckets = [];
            return;
        }
        array_push($this->buckets, ...$part);
        $this->mask = count($this->buckets) - 1;
    }

    private function bucketOf(string $fingerprint): int
    {
        return (ord($fingerprint[0]) | ord($fingerprint[1]) << 8 | ord($fingerprint[2]) << 16) & $this->mask;
    }

    /** Doubles the number of buckets: one more bit of the fingerprint tells the halves of each apart. */
    private function grow(): void
    {
        $size = $this->mask + 1;
        $this->mask = 2 * $size - 1;
        for ($index = 0; $index < $size; $index++) {
            $halves = [$index => '', $index + $size => ''];
            foreach (str_split($this->buckets[$index], self::ENTRY) as $entry) {
                if ($entry !== '') {
                    $halves[$this->bucketOf($entry)] .= $entry;
                }
            }
            $this->buckets[$index] = $halves[$index];
            $upper[] = $halves[$index + $size];
        }
        array_push($this->buckets, ...$upper);
    }
}
