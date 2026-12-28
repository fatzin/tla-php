<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * What the processes of a scenario left behind, written so that two orders of them
 * give the same text when only the numbers of the new rows differ, or the moment.
 */
final class Outcome
{
    /** How far a relation between new rows is followed. */
    private const int ROUNDS = 5;
    private const string RANDOM = '/^([0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}|[0-7][0-9A-HJKMNP-TV-Z]{25}|[0-9a-f]{16,})$/i';

    private const string RANDOM_PART = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|(?<![0-9A-Za-z])(?=[A-Za-z]*\d)[0-9A-Za-z]{32,}(?![0-9A-Za-z])/';

    /** @var array<string, array<int|string, int|string>> the key of each new row, by table and id */
    private array $new = [];
    /** @var array<string, array<int|string, string>> what stands for each new row, by table and key */
    private array $labels = [];

    /**
     * @param array<string, mixed> $world
     * @param array<string, mixed> $start the world before the first step
     * @param array<string, array<string, mixed>> $schema
     */
    private function __construct(private readonly array $world, private readonly array $start, private readonly array $schema)
    {
        foreach ($world['db']['tables'] as $table => $rows) {
            $id = $schema[$table]['id'] ?? null;
            $old = $id === null ? [] : array_column($start['db']['tables'][$table] ?? [], $id, $id);
            foreach ($id === null ? [] : $rows as $key => $row) {
                if (isset($row[$id]) && !isset($old[$row[$id]])) {
                    $this->new[$table][$row[$id]] = $key;
                    $this->labels[$table][$key] = 'new';
                }
            }
        }
        for ($round = 0; $round < self::ROUNDS && $this->labels !== []; $round++) {
            $labels = [];
            foreach ($this->labels as $table => $keys) {
                foreach (array_keys($keys) as $key) {
                    $labels[$table][$key] = md5($table . serialize($this->writeRow($table, $world['db']['tables'][$table][$key])));
                }
            }
            $this->labels = $labels;
        }
    }

    /**
     * The rows, what other systems were told, the jobs that are left and those that failed. See writeCache() for
     * the rest.
     *
     * @param array<string, mixed> $world
     * @param array<string, mixed> $start
     * @param array<string, array<string, mixed>> $schema
     * @param bool $withRefusals also the answers that only refused
     */
    public static function write(array $world, array $start, array $schema, bool $withRefusals = false): string
    {
        $outcome = new self($world, $start, $schema);
        $text = [];
        foreach ($world['db']['tables'] as $table => $rows) {
            $text[$table] = self::sort(array_map(static fn (array $row) => $outcome->writeRow($table, $row), $rows));
        }
        ksort($text);
        $records = array_map(static fn (array $values) => self::sort(array_map(static fn (mixed $value) => $outcome->writeValue($value, null, ''), $values)), $world['records']);
        ksort($records);
        return serialize([array_filter($text), $records, self::sort(array_column($world['queue'], 'name')), self::sort(array_column($world['failed'], 'name')), self::sort(self::listAnswers($world, $withRefusals))]);
    }

    /**
     * The answers of the application, mostly without those that only refused.
     *
     * @param array<string, mixed> $world
     * @return list<string>
     */
    private static function listAnswers(array $world, bool $withRefusals): array
    {
        return array_values(array_map(static fn (array $answer) => "{$answer['status']} {$answer['to']}", array_filter($world['answers'], static fn (array $answer) => $withRefusals || !isset($answer['isRefused']))));
    }

    /**
     * What is in the cache, in Redis and on the disks, without locks. An entry may be missing in one order and not in another, so each
     * is compared by itself.
     *
     * @param array<string, mixed> $world
     * @param array<string, mixed> $start
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, string> what is there in words, by what is compared
     */
    public static function writeCache(array $world, array $start, array $schema): array
    {
        $outcome = new self($world, $start, $schema);
        $entries = [];
        foreach ($world['cache'] as $key => [$value, $until]) {
            if (str_starts_with((string) $key, 'lock:') || ($until !== null && $until <= $world['now'])) {
                continue;
            }
            // How often somebody came, which the rate limiter of Laravel counts with a clock beside it: what it lets through is seen in the rest.
            if (isset($world['cache']["{$key}:timer"]) || str_ends_with((string) $key, ':timer')) {
                continue;
            }
            $name = (string) preg_replace(self::RANDOM_PART, '(random)', (string) $key);
            $text = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $where = match (true) {
                str_starts_with($name, 'redis:') => 'redis: ' . substr($name, 6),
                str_starts_with($name, 'fs:') => 'disk: ' . substr($name, 3),
                default => "cache: {$name}",
            };
            $entry = serialize([$name, $outcome->writeValue($value, null, '')]);
            // Two files with random names look the same, and are still two.
            for ($n = 1; isset($entries["{$entry}#{$n}"]); $n++);
            $entries["{$entry}#{$n}"] = "{$where} = " . (strlen($text) > 200 ? substr($text, 0, 197) . '...' : $text);
        }
        return $entries;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function sort(array $items): array
    {
        $texts = array_map(serialize(...), array_values($items));
        sort($texts, SORT_STRING);
        return $texts;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function writeRow(string $table, array $row): array
    {
        $id = $this->schema[$table]['id'] ?? null;
        foreach ($row as $column => $value) {
            // The number of a row that was there is its own, although a new row of another table may have the same.
            $row[$column] = $column === $id && $value !== null ? (isset($this->new[$table][$value]) ? '(new)' : $value) : $this->writeValue($value, $table, (string) $column);
        }
        ksort($row);
        return $row;
    }

    private function writeValue(mixed $value, ?string $table, string $name): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->writeValue($item, null, is_string($key) ? $key : $name);
            }
            return $value;
        }
        if (is_string($value) && ($value[0] ?? '') !== '' && in_array($value[0], ['{', '['], true) && is_array($decoded = json_decode($value, true))) {
            return ['json' => $this->writeValue($decoded, null, '')];
        }
        if (!is_int($value) && !is_string($value)) {
            return $value;
        }
        $label = $this->findLabel($value, $table, $name);
        if ($label !== null) {
            return $label;
        }
        if (is_string($value) && preg_match(self::RANDOM, $value) === 1) {
            return '(random)';
        }
        return $this->isMoment($value) ? '(time)' : $value;
    }

    /** Whether it is a moment at which the processes ran, in any time zone. */
    private function isMoment(int|string $value): bool
    {
        [$from, $to] = [$this->start['now'], $this->world['now']];
        if (is_int($value)) {
            return $value >= $from && $value <= $to;
        }
        if (preg_match('/^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)/', $value, $match) !== 1 || ($time = strtotime("{$match[1]} {$match[2]} UTC")) === false) {
            return false;
        }
        for ($zone = -12 * 3600; $zone <= 14 * 3600; $zone += 900) {
            if ($time - $zone >= $from && $time - $zone <= $to) {
                return true;
            }
        }
        return false;
    }

    /** What stands for a new row, when a value is its number. */
    private function findLabel(int|string $value, ?string $table, string $name): ?string
    {
        foreach ($table === null ? [] : $this->schema[$table]['foreign'] ?? [] as $foreign) {
            if (($foreign['column'] ?? null) === $name && isset($foreign['table'])) {
                $key = $this->new[$foreign['table']][$value] ?? null;
                return $key === null ? null : '-> ' . $this->labels[$foreign['table']][$key];
            }
        }
        $isText = is_string($value) && preg_match(self::RANDOM, $value) === 1;
        if (!$isText && preg_match('/^(.*?)(_id|Id|_ID)$|^id$/', $name, $match) !== 1) {
            return null;
        }
        $found = [];
        $one = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $match[1] ?? ''));
        foreach ($this->new as $other => $ids) {
            if (isset($ids[$value])) {
                $found[$other] = '-> ' . $this->labels[$other][$ids[$value]];
            }
        }
        foreach ($one === '' ? [] : [$one, "{$one}s", "{$one}es", preg_replace('/y$/', 'ies', $one)] as $other) {
            if (isset($found[$other])) {
                return $found[$other];
            }
        }
        return match (count($found)) {
            0 => null,
            1 => $found[array_key_first($found)],
            default => '-> (new)',
        };
    }
}
