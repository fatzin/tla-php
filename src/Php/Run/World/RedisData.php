<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * The commands of Redis on hashes, lists, sets and sorted sets, and a few more on keys. Each is one atomic operation of the world.
 * What they answer is what the server answers on the wire: the clients of the stand-ins give it their own shape.
 *
 * A key is an entry of the cache of the world, `[value, until]`: a text, or an array that says which kind it is:
 * `['#hash' => [field => text]]`, `['#list' => [text]]`, `['#set' => [text]]`, `['#zset' => [member => score]]`.
 */
final class RedisData
{
    public const string WRONGTYPE = 'WRONGTYPE Operation against a key holding the wrong kind of value';

    /** The answer for an error of the server: the client throws it. */
    public static function error(string $message): array { return ['#redis-error' => $message]; }

    /**
     * @param array<string, mixed> $state
     * @param list<mixed> $a
     */
    public static function run(array &$state, string $command, array $a): mixed
    {
        $self = new self($state);
        $method = 'do' . ucfirst($command);
        if (!method_exists($self, $method)) {
            throw new NotModelled("The Redis command {$command} is not modelled");
        }

        return $self->{$method}(...$a);
    }

    /** @param array<string, mixed> $state */
    private function __construct(private array &$state)
    {
    }

    /** The value of a key that is there, or null. */
    private function read(string $key): mixed
    {
        [$value, $until] = $this->state['cache'][$key] ?? [null, null];

        return $until !== null && $until <= $this->state['now'] ? null : $value;
    }

    /** Writes a value and keeps the time of the key; a value that is empty is a key that is gone. */
    private function write(string $key, mixed $value): void
    {
        $isGone = $value === [] || (is_array($value) && array_values($value) === [[]]);
        if ($isGone) {
            unset($this->state['cache'][$key]);

            return;
        }
        $until = $this->read($key) === null ? null : ($this->state['cache'][$key][1] ?? null);
        $this->state['cache'][$key] = [$value, $until];
        ksort($this->state['cache']);
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'none',
            is_array($value) => substr((string) array_key_first($value), 1),
            default => 'string',
        };
    }

    /** The content of a key that must be of this kind, or an empty one; null when the key has another kind. */
    private function open(string $key, string $kind): ?array
    {
        $value = $this->read($key);
        if ($value === null) {
            return [];
        }

        return self::kind($value) === $kind ? $value["#{$kind}"] : null;
    }

    private function store(string $key, string $kind, array $content): void { $this->write($key, $content === [] ? [] : ["#{$kind}" => $content]); }

    /** How Redis writes a double: up to 17 digits, without the zeros at the end. */
    public static function number(float|int|string $value): string
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            return (string) $value;
        }
        $text = sprintf('%.17g', (float) $value);

        return str_contains($text, 'e') ? (string) (float) $value : $text;
    }

    private static function isNumber(string $text): bool { return is_numeric($text) && trim($text) === $text && $text !== ''; }

    // What MULTI runs, one after the other without anyone in between

    /** @param list<array{string, list<mixed>}> $commands */
    public function doMulti(array $commands): array
    {
        $answers = [];
        foreach ($commands as [$command, $arguments]) {
            $method = 'do' . ucfirst($command);
            if (!method_exists($this, $method)) {
                throw new NotModelled("The Redis command {$command} inside MULTI is not modelled");
            }
            $answers[] = $this->{$method}(...$arguments);
        }

        return $answers;
    }

    // Strings, for MULTI

    public function doGet(string $key): mixed
    {
        $value = $this->read($key);

        return is_array($value) ? self::error(self::WRONGTYPE) : ($value === null ? null : (string) $value);
    }

    public function doSet(string $key, string $value, ?int $seconds = null): bool
    {
        $this->state['cache'][$key] = [$value, $seconds === null ? null : $this->state['now'] + $seconds];
        ksort($this->state['cache']);

        return true;
    }

    public function doDel(array $keys): int
    {
        $count = 0;
        foreach ($keys as $key) {
            $count += $this->read($key) === null ? 0 : 1;
            unset($this->state['cache'][$key]);
        }

        return $count;
    }

    public function doExists(array $keys): int { return count(array_filter($keys, fn (string $key) => $this->read($key) !== null)); }

    public function doIncrby(string $key, int $by): mixed
    {
        $value = $this->read($key);
        if (is_array($value) || ($value !== null && preg_match('/^-?\d+$/', (string) $value) !== 1)) {
            return self::error(is_array($value) ? self::WRONGTYPE : 'ERR value is not an integer or out of range');
        }
        $until = $value === null ? null : $this->state['cache'][$key][1];
        $this->state['cache'][$key] = [(string) ((int) $value + $by), $until];
        ksort($this->state['cache']);

        return (int) $this->state['cache'][$key][0];
    }

    public function doTtl(string $key): int
    {
        if ($this->read($key) === null) {
            return -2;
        }
        $until = $this->state['cache'][$key][1];

        return $until === null ? -1 : max(0, $until - $this->state['now']);
    }

    public function doExpire(string $key, int $seconds): int
    {
        if ($this->read($key) === null) {
            return 0;
        }
        $this->state['cache'][$key][1] = $this->state['now'] + $seconds;

        return 1;
    }

    // Keys

    public function doType(string $key): string { return ['none' => 'none', 'string' => 'string', 'hash' => 'hash', 'list' => 'list', 'set' => 'set', 'zset' => 'zset'][self::kind($this->read($key))]; }

    public function doMget(array $keys): array
    {
        return array_map(function (string $key) {
            $value = $this->read($key);

            return is_array($value) ? null : ($value === null ? null : (string) $value);
        }, $keys);
    }

    public function doMset(array $pairs): bool
    {
        foreach ($pairs as $key => [$name, $value]) {
            $this->state['cache'][$name] = [(string) $value, null];
        }
        ksort($this->state['cache']);

        return true;
    }

    public function doGetset(string $key, string $value): ?string
    {
        $old = $this->read($key);
        if (is_array($old)) {
            return null;
        }
        $this->state['cache'][$key] = [$value, null];
        ksort($this->state['cache']);

        return $old === null ? null : (string) $old;
    }

    public function doRename(string $from, string $to): mixed
    {
        $value = $this->read($from);
        if ($value === null) {
            return self::error('ERR no such key');
        }
        $until = $this->state['cache'][$from][1];
        unset($this->state['cache'][$from]);
        $this->state['cache'][$to] = [$value, $until];
        ksort($this->state['cache']);

        return true;
    }

    public function doPersist(string $key): int
    {
        if ($this->read($key) === null || $this->state['cache'][$key][1] === null) {
            return 0;
        }
        $this->state['cache'][$key][1] = null;

        return 1;
    }

    /** @return list<string> the keys with this pattern, without the prefix `redis:` of the cache */
    public function doKeys(string $pattern): array
    {
        $keys = [];
        foreach (array_keys($this->state['cache']) as $name) {
            $name = (string) $name;
            if (str_starts_with($name, 'redis:') && $this->read($name) !== null && self::matches(substr($name, 6), $pattern)) {
                $keys[] = substr($name, 6);
            }
        }

        return $keys;
    }

    public function doDbsize(): int { return count($this->doKeys('*')); }

    public function doFlushdb(): bool
    {
        foreach (array_keys($this->state['cache']) as $name) {
            if (str_starts_with((string) $name, 'redis:')) {
                unset($this->state['cache'][$name]);
            }
        }

        return true;
    }

    /** The patterns of KEYS: `*`, `?`, `[abc]` and `\`. */
    public static function matches(string $key, string $pattern): bool
    {
        $regex = '';
        for ($i = 0, $n = strlen($pattern); $i < $n; $i++) {
            $c = $pattern[$i];
            $regex .= match (true) {
                $c === '*' => '.*',
                $c === '?' => '.',
                $c === '[' && ($end = strpos($pattern, ']', $i)) !== false => (function () use ($pattern, &$i, $end) { $set = substr($pattern, $i + 1, $end - $i - 1); $i = $end; return '[' . str_replace(['\\', '^'], ['\\\\', '\\^'], $set) . ']'; })(),
                $c === '\\' && $i + 1 < $n => preg_quote($pattern[++$i], '/'),
                default => preg_quote($c, '/'),
            };
        }

        return preg_match('/^' . $regex . '$/s', $key) === 1;
    }

    // Strings that are numbers

    public function doIncrbyfloat(string $key, string $by): mixed
    {
        $value = $this->read($key);
        if (is_array($value)) {
            return self::error(self::WRONGTYPE);
        }
        $old = $value === null ? '0' : (string) $value;
        if (!self::isNumber($old) || !self::isNumber($by)) {
            return self::error('ERR value is not a valid float');
        }
        $sum = self::trim(bcadd($old, $by, 17));
        $until = $value === null ? null : ($this->state['cache'][$key][1] ?? null);
        $this->state['cache'][$key] = [$sum, $until];
        ksort($this->state['cache']);

        return $sum;
    }

    /** A decimal text without the zeros at the end. */
    private static function trim(string $number): string
    {
        $number = str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

        return $number === '' || $number === '-' || $number === '-0' ? '0' : $number;
    }

    // Hashes

    public function doHset(string $key, array $pairs): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        $added = 0;
        foreach ($pairs as [$field, $value]) {
            $added += array_key_exists($field, $hash) ? 0 : 1;
            $hash[$field] = (string) $value;
        }
        $this->store($key, 'hash', $hash);

        return $added;
    }

    public function doHsetnx(string $key, string $field, string $value): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        if (array_key_exists($field, $hash)) {
            return 0;
        }
        $hash[$field] = $value;
        $this->store($key, 'hash', $hash);

        return 1;
    }

    public function doHget(string $key, string $field): mixed
    {
        $hash = $this->open($key, 'hash');

        return $hash === null ? self::error(self::WRONGTYPE) : ($hash[$field] ?? null);
    }

    public function doHmget(string $key, array $fields): mixed
    {
        $hash = $this->open($key, 'hash');

        return $hash === null ? self::error(self::WRONGTYPE) : array_map(fn (string $field) => $hash[$field] ?? null, $fields);
    }

    /** @return list<array{string, string}> the fields and their values, in the order the hash keeps them */
    public function doHgetall(string $key): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        $pairs = [];
        foreach ($hash as $field => $value) {
            $pairs[] = [(string) $field, (string) $value];
        }

        return $pairs;
    }

    public function doHdel(string $key, array $fields): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        $removed = 0;
        foreach ($fields as $field) {
            if (array_key_exists($field, $hash)) {
                unset($hash[$field]);
                $removed++;
            }
        }
        $this->store($key, 'hash', $hash);

        return $removed;
    }

    public function doHexists(string $key, string $field): mixed
    {
        $hash = $this->open($key, 'hash');

        return $hash === null ? self::error(self::WRONGTYPE) : (array_key_exists($field, $hash) ? 1 : 0);
    }

    public function doHlen(string $key): mixed
    {
        $hash = $this->open($key, 'hash');

        return $hash === null ? self::error(self::WRONGTYPE) : count($hash);
    }

    public function doHincrby(string $key, string $field, int $by): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        $old = (string) ($hash[$field] ?? '0');
        if (preg_match('/^-?\d+$/', $old) !== 1) {
            return self::error('ERR hash value is not an integer');
        }
        $hash[$field] = (string) ((int) $old + $by);
        $this->store($key, 'hash', $hash);

        return (int) $hash[$field];
    }

    public function doHincrbyfloat(string $key, string $field, string $by): mixed
    {
        $hash = $this->open($key, 'hash');
        if ($hash === null) {
            return self::error(self::WRONGTYPE);
        }
        $old = (string) ($hash[$field] ?? '0');
        if (!self::isNumber($old) || !self::isNumber($by)) {
            return self::error('ERR hash value is not a float');
        }
        $hash[$field] = self::trim(bcadd($old, $by, 17));
        $this->store($key, 'hash', $hash);

        return $hash[$field];
    }

    // Lists

    public function doLpush(string $key, array $values, bool $onlyIfThere = false): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        if ($onlyIfThere && $list === []) {
            return 0;
        }
        foreach ($values as $value) {
            array_unshift($list, (string) $value);
        }
        $this->store($key, 'list', $list);

        return count($list);
    }

    public function doRpush(string $key, array $values, bool $onlyIfThere = false): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        if ($onlyIfThere && $list === []) {
            return 0;
        }
        foreach ($values as $value) {
            $list[] = (string) $value;
        }
        $this->store($key, 'list', $list);

        return count($list);
    }

    /** @return string|list<string>|null one element, or a list of them when a count is given */
    public function doLpop(string $key, ?int $count = null): mixed { return $this->pop($key, $count, true); }
    public function doRpop(string $key, ?int $count = null): mixed { return $this->pop($key, $count, false); }

    private function pop(string $key, ?int $count, bool $fromLeft): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        if ($list === []) {
            return null;
        }
        $taken = [];
        for ($i = 0; $i < ($count ?? 1) && $list !== []; $i++) {
            $taken[] = $fromLeft ? array_shift($list) : array_pop($list);
        }
        $this->store($key, 'list', $list);

        return $count === null ? $taken[0] : $taken;
    }

    public function doLlen(string $key): mixed
    {
        $list = $this->open($key, 'list');

        return $list === null ? self::error(self::WRONGTYPE) : count($list);
    }

    private static function slice(array $items, int $start, int $stop): array
    {
        $n = count($items);
        $start = $start < 0 ? max(0, $n + $start) : $start;
        $stop = $stop < 0 ? $n + $stop : min($stop, $n - 1);

        return $start > $stop || $start >= $n ? [] : array_slice($items, $start, $stop - $start + 1);
    }

    public function doLrange(string $key, int $start, int $stop): mixed
    {
        $list = $this->open($key, 'list');

        return $list === null ? self::error(self::WRONGTYPE) : self::slice($list, $start, $stop);
    }

    public function doLindex(string $key, int $index): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }

        return $list[$index < 0 ? count($list) + $index : $index] ?? null;
    }

    public function doLset(string $key, int $index, string $value): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        $at = $index < 0 ? count($list) + $index : $index;
        if (!isset($list[$at])) {
            return self::error($list === [] ? 'ERR no such key' : 'ERR index out of range');
        }
        $list[$at] = $value;
        $this->store($key, 'list', $list);

        return true;
    }

    public function doLrem(string $key, int $count, string $value): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        $removed = 0;
        $limit = $count === 0 ? PHP_INT_MAX : abs($count);
        $indexes = $count < 0 ? array_reverse(array_keys($list)) : array_keys($list);
        foreach ($indexes as $at) {
            if ($removed < $limit && $list[$at] === $value) {
                unset($list[$at]);
                $removed++;
            }
        }
        $this->store($key, 'list', array_values($list));

        return $removed;
    }

    public function doLtrim(string $key, int $start, int $stop): mixed
    {
        $list = $this->open($key, 'list');
        if ($list === null) {
            return self::error(self::WRONGTYPE);
        }
        $this->store($key, 'list', self::slice($list, $start, $stop));

        return true;
    }

    public function doRpoplpush(string $from, string $to): mixed
    {
        $source = $this->open($from, 'list');
        $target = $this->open($to, 'list');
        if ($source === null || $target === null) {
            return self::error(self::WRONGTYPE);
        }
        if ($source === []) {
            return null;
        }
        $moved = array_pop($source);
        $this->store($from, 'list', $source);
        $target = $this->open($to, 'list') ?? [];
        array_unshift($target, $moved);
        $this->store($to, 'list', $target);

        return $moved;
    }

    // Sets

    public function doSadd(string $key, array $members): mixed
    {
        $set = $this->open($key, 'set');
        if ($set === null) {
            return self::error(self::WRONGTYPE);
        }
        $added = 0;
        foreach ($members as $member) {
            if (!in_array((string) $member, $set, true)) {
                $set[] = (string) $member;
                $added++;
            }
        }
        $this->store($key, 'set', $set);

        return $added;
    }

    public function doSrem(string $key, array $members): mixed
    {
        $set = $this->open($key, 'set');
        if ($set === null) {
            return self::error(self::WRONGTYPE);
        }
        $before = count($set);
        $set = array_values(array_filter($set, fn (string $member) => !in_array($member, array_map('strval', $members), true)));
        $this->store($key, 'set', $set);

        return $before - count($set);
    }

    public function doSmembers(string $key): mixed
    {
        $set = $this->open($key, 'set');

        return $set === null ? self::error(self::WRONGTYPE) : $set;
    }

    public function doSismember(string $key, string $member): mixed
    {
        $set = $this->open($key, 'set');

        return $set === null ? self::error(self::WRONGTYPE) : (in_array($member, $set, true) ? 1 : 0);
    }

    public function doScard(string $key): mixed
    {
        $set = $this->open($key, 'set');

        return $set === null ? self::error(self::WRONGTYPE) : count($set);
    }

    /** The member that SPOP takes, when there is only one to take; nothing is random here. */
    public function doSpopOne(string $key): mixed
    {
        $set = $this->open($key, 'set');
        if ($set === null) {
            return self::error(self::WRONGTYPE);
        }
        if (count($set) > 1) {
            throw new NotModelled('SPOP of a set with several members takes one at random: that is not modelled');
        }
        $this->store($key, 'set', []);

        return $set[0] ?? null;
    }

    /** @param list<string> $keys */
    public function doSetop(string $operation, array $keys): mixed
    {
        $sets = [];
        foreach ($keys as $key) {
            $set = $this->open($key, 'set');
            if ($set === null) {
                return self::error(self::WRONGTYPE);
            }
            $sets[] = $set;
        }
        $first = array_shift($sets) ?? [];

        return array_values(match ($operation) {
            'inter' => array_filter($first, fn (string $member) => array_reduce($sets, fn (bool $in, array $set) => $in && in_array($member, $set, true), true)),
            'union' => array_unique([...$first, ...array_merge([], ...$sets)]),
            default => array_filter($first, fn (string $member) => array_reduce($sets, fn (bool $out, array $set) => $out && !in_array($member, $set, true), true)),
        });
    }

    // The scripts that Laravel sends for Redis::throttle() and Redis::funnel(): each is one step, as the server runs a script

    private function hashValue(string $key, string $field): ?string
    {
        $hash = $this->open($key, 'hash') ?? [];

        return isset($hash[$field]) ? (string) $hash[$field] : null;
    }

    /**
     * The script of DurationLimiter::acquire(), which Lua runs on texts: ARGV is the time as it came, the time in seconds, how long a window
     * lasts and how many it lets in. A text is compared with a text, as Lua compares them.
     *
     * @return array{?int, string|int, int}
     */
    public function doDurationAcquire(string $key, string $now, string $time, string $decay, string $max): array
    {
        $reset = function () use ($key, $time, $decay): int {
            $this->doHset($key, [['start', $time], ['end', (string) ($time + $decay)], ['count', '1']]);

            return $this->doExpire($key, (int) $decay * 2);
        };
        if ($this->read($key) === null) {
            return [$reset(), $time + $decay, (int) $max - 1];
        }
        if (strcmp($now, (string) $this->hashValue($key, 'start')) >= 0 && strcmp($now, (string) $this->hashValue($key, 'end')) <= 0) {
            $count = $this->doHincrby($key, 'count', 1);

            return [$count <= (int) $max ? 1 : null, $this->hashValue($key, 'end'), (int) $max - (int) $this->hashValue($key, 'count')];
        }

        return [$reset(), $time + $decay, (int) $max - 1];
    }

    /** @return array{string|int, int} */
    public function doDurationLeft(string $key, string $now, string $time, string $decay, string $max): array
    {
        if ($this->read($key) === null) {
            return [$time + $decay, (int) $max];
        }
        if (strcmp($now, (string) $this->hashValue($key, 'start')) >= 0 && strcmp($now, (string) $this->hashValue($key, 'end')) <= 0) {
            return [$this->hashValue($key, 'end'), (int) $max - (int) $this->hashValue($key, 'count')];
        }

        return [$time + $decay, (int) $max];
    }

    /** The script of ConcurrencyLimiter::acquire(): the first of the slots that nobody has is taken, and its name is the answer. */
    public function doSlotTake(array $keys, string $prefix, string $releaseAfter, string $id): ?string
    {
        foreach ($keys as $index => $key) {
            if ($this->read($key) === null) {
                $this->doSet($key, $id, (int) $releaseAfter);

                return $prefix . ($index + 1);
            }
        }

        return null;
    }

    // Sorted sets

    /** @param list<array{float, string}> $pairs */
    public function doZadd(string $key, array $pairs, array $flags = []): mixed
    {
        $zset = $this->open($key, 'zset');
        if ($zset === null) {
            return self::error(self::WRONGTYPE);
        }
        $changed = $added = 0;
        $isIncr = in_array('incr', $flags, true);
        $result = null;
        foreach ($pairs as [$score, $member]) {
            $member = (string) $member;
            $has = array_key_exists($member, $zset);
            if ((in_array('nx', $flags, true) && $has) || (in_array('xx', $flags, true) && !$has)) {
                continue;
            }
            $new = $isIncr ? ($zset[$member] ?? 0.0) + (float) $score : (float) $score;
            if (($has && in_array('gt', $flags, true) && $new <= $zset[$member]) || ($has && in_array('lt', $flags, true) && $new >= $zset[$member])) {
                continue;
            }
            $added += $has ? 0 : 1;
            $changed += !$has || $zset[$member] !== $new ? 1 : 0;
            $zset[$member] = $new;
            $result = $new;
        }
        $this->store($key, 'zset', $zset);

        return $isIncr ? $result : (in_array('ch', $flags, true) ? $changed : $added);
    }

    public function doZrem(string $key, array $members): mixed
    {
        $zset = $this->open($key, 'zset');
        if ($zset === null) {
            return self::error(self::WRONGTYPE);
        }
        $removed = 0;
        foreach ($members as $member) {
            if (array_key_exists((string) $member, $zset)) {
                unset($zset[(string) $member]);
                $removed++;
            }
        }
        $this->store($key, 'zset', $zset);

        return $removed;
    }

    /** @return list<array{string, float}> the members with their scores, from the lowest */
    private function sorted(string $key): ?array
    {
        $zset = $this->open($key, 'zset');
        if ($zset === null) {
            return null;
        }
        $pairs = [];
        foreach ($zset as $member => $score) {
            $pairs[] = [(string) $member, (float) $score];
        }
        usort($pairs, fn (array $a, array $b) => $a[1] <=> $b[1] ?: strcmp($a[0], $b[0]));

        return $pairs;
    }

    public function doZscore(string $key, string $member): mixed
    {
        $zset = $this->open($key, 'zset');
        if ($zset === null) {
            return self::error(self::WRONGTYPE);
        }

        return array_key_exists($member, $zset) ? (float) $zset[$member] : null;
    }

    public function doZcard(string $key): mixed
    {
        $zset = $this->open($key, 'zset');

        return $zset === null ? self::error(self::WRONGTYPE) : count($zset);
    }

    public function doZrank(string $key, string $member, bool $reverse = false): mixed
    {
        $pairs = $this->sorted($key);
        if ($pairs === null) {
            return self::error(self::WRONGTYPE);
        }
        $pairs = $reverse ? array_reverse($pairs) : $pairs;
        foreach ($pairs as $at => [$name]) {
            if ($name === $member) {
                return $at;
            }
        }

        return null;
    }

    /** @return list<array{string, float}> */
    public function doZrange(string $key, int $start, int $stop, bool $reverse = false): mixed
    {
        $pairs = $this->sorted($key);
        if ($pairs === null) {
            return self::error(self::WRONGTYPE);
        }

        return self::slice($reverse ? array_reverse($pairs) : $pairs, $start, $stop);
    }

    /** @return list<array{string, float}> */
    public function doZrangebyscore(string $key, string $min, string $max, bool $reverse = false, ?int $offset = null, ?int $count = null): mixed
    {
        $pairs = $this->sorted($key);
        if ($pairs === null) {
            return self::error(self::WRONGTYPE);
        }
        $pairs = array_values(array_filter($pairs, fn (array $pair) => self::inRange($pair[1], $min, $max)));
        $pairs = $reverse ? array_reverse($pairs) : $pairs;

        return $offset === null ? $pairs : array_slice($pairs, $offset, $count < 0 ? null : $count);
    }

    private static function inRange(float $score, string $min, string $max): bool
    {
        $bound = static function (string $text, bool $isMin) use ($score): bool {
            $isOpen = str_starts_with($text, '(');
            $text = ltrim($text, '(');
            $limit = match (strtolower($text)) { '-inf' => -INF, '+inf', 'inf' => INF, default => (float) $text };

            return $isMin ? ($isOpen ? $score > $limit : $score >= $limit) : ($isOpen ? $score < $limit : $score <= $limit);
        };

        return $bound($min, true) && $bound($max, false);
    }

    public function doZcount(string $key, string $min, string $max): mixed
    {
        $pairs = $this->doZrangebyscore($key, $min, $max);

        return isset($pairs['#redis-error']) ? $pairs : count($pairs);
    }

    public function doZremrangebyscore(string $key, string $min, string $max): mixed
    {
        $pairs = $this->doZrangebyscore($key, $min, $max);
        if (isset($pairs['#redis-error'])) {
            return $pairs;
        }

        return $this->doZrem($key, array_column($pairs, 0));
    }

    public function doZremrangebyrank(string $key, int $start, int $stop): mixed
    {
        $pairs = $this->doZrange($key, $start, $stop);
        if (isset($pairs['#redis-error'])) {
            return $pairs;
        }

        return $this->doZrem($key, array_column($pairs, 0));
    }

    /** @return list<array{string, float}> */
    public function doZpop(string $key, bool $isMax, int $count = 1): mixed
    {
        $pairs = $this->sorted($key);
        if ($pairs === null) {
            return self::error(self::WRONGTYPE);
        }
        $taken = $isMax ? array_slice(array_reverse($pairs), 0, $count) : array_slice($pairs, 0, $count);
        $this->doZrem($key, array_column($taken, 0));

        return $taken;
    }

    public function doZincrby(string $key, string $by, string $member): mixed { return $this->doZadd($key, [[$by, $member]], ['incr']); }
}
