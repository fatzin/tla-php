<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * What a column keeps of a value. MySQL in strict mode, its default, refuses what does not
 * fit; without it, and for INSERT IGNORE, it keeps the nearest value that does.
 */
final class ColumnType
{
    private const array BYTES = [
        'tinyint' => 1, 'tinyinteger' => 1, 'boolean' => 1, 'bool' => 1, 'smallint' => 2, 'smallinteger' => 2, 'smallprimarykey' => 2, 'mediumint' => 3, 'mediuminteger' => 3,
        'int' => 4, 'integer' => 4, 'pk' => 4, 'upk' => 4, 'primarykey' => 4, 'bigint' => 8, 'biginteger' => 8, 'bigpk' => 8, 'ubigpk' => 8, 'bigprimarykey' => 8,
    ];
    private const array TEXTS = ['tinytext' => 255, 'text' => 65_535, 'mediumtext' => 16_777_215];

    /**
     * How much a column of a type of SQL has room for: `size` counts bytes of an integer, digits of
     * a decimal, and characters of a text, or its bytes when `isBytes` is true. `isExact` says that upper and
     * lower case differ, as in a collation that ends in _bin.
     *
     * @return array{size?: int, isBytes?: bool, isJson?: bool, isExact?: bool, isBool?: bool, isFolded?: bool} `isFolded` is `citext` of PostgreSQL, which takes upper and lower case for the same
     */
    public static function measure(string $type, int|string|null $length = null, ?string $collation = null): array
    {
        if ($collation !== null && Collation::isExact($collation)) {
            return self::measure($type, $length) + ['isExact' => true];
        }
        $type = strtolower($type);
        return match (true) {
            $type === 'boolean' || $type === 'bool' => ['size' => 1, 'isBool' => true],
            $type === 'citext' => ['isFolded' => true],
            isset(self::BYTES[$type]) => ['size' => self::BYTES[$type]],
            isset(self::TEXTS[$type]) => ['size' => self::TEXTS[$type], 'isBytes' => true],
            in_array($type, ['string', 'varchar'], true) => ['size' => (int) ($length ?: 255)],
            $type === 'char' => ['size' => (int) ($length ?: 1)],
            in_array($type, ['decimal', 'numeric', 'money'], true) => ['size' => (int) ($length ?: 10)],
            in_array($type, ['json', 'jsonb'], true) => ['isJson' => true],
            in_array($type, ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea'], true) => ['isExact' => true],
            default => [],
        };
    }

    /** JSON as MySQL writes it: shorter names first, and a space after each colon and comma. */
    public static function toJson(mixed $value): string
    {
        if (is_array($value)) {
            return '[' . implode(', ', array_map(self::toJson(...), $value)) . ']';
        }
        if ($value instanceof \stdClass) {
            $items = get_object_vars($value);
            uksort($items, static fn (int|string $a, int|string $b) => strlen((string) $a) <=> strlen((string) $b) ?: strcmp((string) $a, (string) $b));
            return '{' . implode(', ', array_map(static fn (int|string $name, mixed $item) => self::toJson((string) $name) . ': ' . self::toJson($item), array_keys($items), $items)) . '}';
        }
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<string, mixed> $column
     * @param int $at the number of the row in the statement, for the messages
     */
    public static function convert(array $column, string $name, mixed $value, bool $isStrict, int $at): mixed
    {
        $value = is_bool($value) ? (int) $value : (is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value);
        return match ($column['type']) {
            'int' => self::toInt($column, $name, $value, $isStrict, $at),
            'decimal' => self::toDecimal($column, $name, $value, $isStrict, $at),
            'float' => self::toFloat($column, $name, $value, $isStrict, $at),
            'string' => self::toText($column, $name, (string) $value, $isStrict, $at),
            'datetime', 'date' => self::toTime($column['type'], $name, (string) $value, $isStrict, $at),
            default => $value,
        };
    }

    /** What a column has that got no value, when that is not an error. */
    public static function implicit(array $column): mixed
    {
        return match ($column['type']) {
            'int' => 0,
            'float' => 0.0,
            'decimal' => (string) Decimal::of(0)->rescale($column['scale']),
            'datetime' => '0000-00-00 00:00:00',
            'date' => '0000-00-00',
            default => isset($column['allowed']) ? $column['allowed'][0] : '',
        };
    }

    /** The text a program sends for a float to a database: with as many digits as PHP shows. */
    public static function show(float $value): string
    {
        return sprintf('%.14G', $value);
    }

    private static function toInt(array $column, string $name, mixed $value, bool $isStrict, int $at): int
    {
        $value = self::toNumber('integer', $name, $value, $isStrict, $at);
        $bits = 8 * ($column['size'] ?? 8);
        [$least, $most] = $column['unsigned'] ? [0, $bits === 64 ? PHP_INT_MAX : 2 ** $bits - 1] : [$bits === 64 ? PHP_INT_MIN : -2 ** ($bits - 1), $bits === 64 ? PHP_INT_MAX : 2 ** ($bits - 1) - 1];
        if (is_float($value) && abs($value) >= 2 ** 63) {
            if ($column['unsigned'] && $value > 0 && $value < 2 ** 64) {
                throw new NotModelled("Integers over the largest of PHP are not modelled: {$name}");
            }
            $isOver = $value > 0;
        } else {
            $whole = is_int($value) ? $value : ($value instanceof Decimal ? $value->rescale(0)->units : (int) round($value));
            if ($whole >= $least && $whole <= $most) {
                return $whole;
            }
            $isOver = $whole > $most;
        }
        return $isStrict ? throw self::isOutOfRange($name, $at) : ($isOver ? $most : $least);
    }

    private static function toDecimal(array $column, string $name, mixed $value, bool $isStrict, int $at): string
    {
        $value = self::toNumber('decimal', $name, $value, $isStrict, $at);
        $decimal = $value instanceof Decimal || is_int($value) ? Decimal::of($value) : Decimal::of(self::show($value)) ?? Decimal::of(number_format($value, min(18, $column['scale']), '.', ''));
        $decimal = $decimal->rescale($column['scale']);
        if (isset($column['size']) && $decimal->countWhole() > $column['size'] - $column['scale']) {
            $decimal = $isStrict ? throw self::isOutOfRange($name, $at) : Decimal::of(($decimal->units < 0 ? '-' : '') . str_repeat('9', $column['size'] - $column['scale']) . ($column['scale'] === 0 ? '' : '.' . str_repeat('9', $column['scale'])));
        }
        if ($column['unsigned'] && $decimal->units < 0) {
            $decimal = $isStrict ? throw self::isOutOfRange($name, $at) : Decimal::of(0)->rescale($column['scale']);
        }
        return (string) $decimal;
    }

    private static function toFloat(array $column, string $name, mixed $value, bool $isStrict, int $at): float
    {
        $value = self::toNumber('double', $name, $value, $isStrict, $at);
        $value = $value instanceof Decimal ? $value->toFloat() : (float) $value;
        return $column['unsigned'] && $value < 0 ? ($isStrict ? throw self::isOutOfRange($name, $at) : 0.0) : $value;
    }

    private static function toNumber(string $type, string $name, mixed $value, bool $isStrict, int $at): int|float|Decimal
    {
        if (!is_string($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return preg_match('/^\s*[+-]?[\d.]{1,18}\s*$/', $value) === 1 ? Decimal::of($value) ?? (float) $value : (is_int($value + 0) ? $value + 0 : self::toExact($type, $value));
        }
        if (!$isStrict) {
            return (float) $value;
        }
        throw preg_match('/^\s*[+-]?\.?\d/', $value) === 1
            ? new DatabaseFailure('range', "SQLSTATE[01000]: Warning: 1265 Data truncated for column '{$name}' at row {$at}", '01000')
            : new DatabaseFailure('range', "SQLSTATE[HY000]: General error: 1366 Incorrect {$type} value: '{$value}' for column '{$name}' at row {$at}", 'HY000');
    }

    /** A long number: exact where the column is, or else an error that says so. */
    private static function toExact(string $type, string $value): float|Decimal
    {
        return $type === 'decimal' && !is_infinite((float) $value) && abs((float) $value) < 1e18 ? Decimal::of($value) ?? (float) $value : (float) $value;
    }

    private static function toText(array $column, string $name, string $value, bool $isStrict, int $at): string
    {
        if (isset($column['allowed'])) {
            foreach ($column['allowed'] as $allowed) {
                if (strcasecmp((string) $allowed, $value) === 0) {
                    return (string) $allowed;
                }
            }
            return $isStrict ? throw new DatabaseFailure('range', "SQLSTATE[01000]: Warning: 1265 Data truncated for column '{$name}' at row {$at}", '01000') : '';
        }
        if ($column['isJson'] ?? false) {
            $json = json_decode($value);
            return json_last_error() === JSON_ERROR_NONE ? self::toJson($json) : throw new DatabaseFailure('range', "SQLSTATE[22032]: <<Unknown error>>: 3140 Invalid JSON text: \"Invalid value.\" at position 0 in value for column '{$name}'.", '22032');
        }
        $size = $column['size'] ?? null;
        if ($size === null || strlen($value) <= $size) {
            return $value;
        }
        $cut = ($column['isBytes'] ?? false) ? substr($value, 0, $size) : (preg_match("/^.{0,{$size}}/su", $value, $match) === 1 ? $match[0] : substr($value, 0, $size));
        // Spaces at the end that do not fit are never an error.
        if ($isStrict && rtrim(substr($value, strlen($cut)), ' ') !== '') {
            throw new DatabaseFailure('range', "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column '{$name}' at row {$at}", '22001');
        }
        return $cut;
    }

    private static function toTime(string $type, string $name, string $value, bool $isStrict, int $at): string
    {
        $m = self::matchTime($value);
        if ($m === null) {
            return $isStrict ? throw new DatabaseFailure('range', "SQLSTATE[22007]: Invalid datetime format: 1292 Incorrect {$type} value: '{$value}' for column '{$name}' at row {$at}", '22007') : ($type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00');
        }
        $time = self::countSeconds($m);
        return $type === 'date' ? gmdate('Y-m-d', $time) : gmdate('Y-m-d H:i:s', $time + (($m[7] ?? '') !== '' && $m[7][0] >= '5' ? 1 : 0));
    }

    /** @return array<int, string>|null the parts of a time, or null for a text that is none */
    private static function matchTime(string $value): ?array
    {
        $isRight = preg_match('/^\s*(\d{4})-(\d\d?)-(\d\d?)(?:[T ]+(\d\d?):(\d\d?)(?::(\d\d?)(?:\.(\d*))?)?)?([+-]\d\d:\d\d)?\s*$/', $value, $m) === 1
            || preg_match('/^(\d{4})(\d\d)(\d\d)(?:(\d\d)(\d\d)(\d\d))?$/', $value, $m) === 1;
        return $isRight && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) ($m[4] ?? 0) <= 23 && (int) ($m[5] ?? 0) <= 59 && (int) ($m[6] ?? 0) <= 59 ? $m : null;
    }

    /** @param array<int, string> $m */
    private static function countSeconds(array $m): int
    {
        $time = gmmktime((int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), (int) $m[2], (int) $m[3], (int) $m[1]);
        return ($m[8] ?? '') === '' ? $time : $time - ((int) substr($m[8], 1, 2) * 3600 + (int) substr($m[8], 4) * 60) * ($m[8][0] === '-' ? -1 : 1);
    }

    /** A time that a query compares, in one way of writing; null for a text that is none. */
    public static function readTime(string $value): ?string
    {
        if (str_starts_with($value, '0000-00-00')) {
            return '0000-00-00 00:00:00';
        }
        $m = self::matchTime($value);
        $fraction = rtrim($m[7] ?? '', '0');
        return $m === null ? null : gmdate('Y-m-d H:i:s', self::countSeconds($m)) . ($fraction === '' ? '' : ".{$fraction}");
    }

    private static function isOutOfRange(string $name, int $at): DatabaseFailure
    {
        return new DatabaseFailure('range', "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column '{$name}' at row {$at}", '22003');
    }
}
