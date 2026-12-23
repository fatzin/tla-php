<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** What PostgreSQL says where MySQL says something else. */
final class Postgres
{
    /** The strength of row locks: two of them are in each other's way when the sum is 5 or more. */
    public const array STRENGTH = ['key-share' => 1, 'share' => 2, 'no-key-update' => 3, 'update' => 4];

    /** By the number that MySQL gives the same error: the SQL state, and what PDO calls it. */
    private const array ERRORS = [
        1146 => ['42P01', 'Undefined table'], 1054 => ['42703', 'Undefined column'], 1052 => ['42702', 'Ambiguous column'], 1060 => ['42701', 'Duplicate column'],
        1292 => ['22007', 'Invalid datetime format'], 1525 => ['22007', 'Invalid datetime format'], 1242 => ['21000', 'Cardinality violation'],
        1055 => ['42803', 'Grouping error'], 1140 => ['42803', 'Grouping error'], 3065 => ['42P10', 'Invalid column reference'], 1064 => ['22P02', 'Invalid text representation'], 1248 => ['42601', 'Syntax error'],
    ];

    public static function fail(string $kind, string $state, string $name, string $message): DatabaseFailure
    {
        return new DatabaseFailure($kind, "SQLSTATE[{$state}]: {$name}: 7 ERROR:  {$message}", $state);
    }

    public static function isAborted(): DatabaseFailure
    {
        return self::fail('aborted', '25P02', 'In failed sql transaction', 'current transaction is aborted, commands ignored until end of transaction block');
    }

    public static function isNotSerialized(string $why): DatabaseFailure
    {
        return self::fail('deadlock', '40001', 'Serialization failure', "could not serialize access due to {$why}");
    }

    public static function isNoValue(string $type, mixed $value): DatabaseFailure
    {
        return self::fail('range', '22P02', 'Invalid text representation', "invalid input syntax for type {$type}" . ($type === 'json' ? '' : ": \"{$value}\""));
    }

    public static function isMissing(string $what): DatabaseFailure
    {
        return self::fail('syntax', '42883', 'Undefined function', "{$what}");
    }

    public static function isRefused(string $message): DatabaseFailure
    {
        return self::fail('syntax', '0A000', 'Feature not supported', $message);
    }

    /** The error of PostgreSQL for one that was written for MySQL. */
    public static function translate(DatabaseFailure $failure): DatabaseFailure
    {
        if (preg_match('/^SQLSTATE\[\w+\]: [^:]+: (\d{4}) (.*)$/s', $failure->getMessage(), $match) !== 1 || !isset(self::ERRORS[(int) $match[1]])) {
            return $failure;
        }
        [$state, $name] = self::ERRORS[(int) $match[1]];
        $quote = static fn (string $column) => str_contains($column, '.') ? $column : "\"{$column}\"";
        $text = $match[2];
        $message = match ((int) $match[1]) {
            1292, 1525 => preg_match("/^Incorrect (\w+) value: '(.*?)'/s", $text, $part) === 1 ? 'invalid input syntax for type ' . (strtolower($part[1]) === 'date' ? 'date' : 'timestamp') . ": \"{$part[2]}\"" : $text,
            1146 => preg_match("/^Table '(.*)' doesn't exist$/", $text, $part) === 1 ? "relation \"{$part[1]}\" does not exist" : $text,
            1054 => preg_match("/^Unknown column '([^']*)'/", $text, $part) === 1 ? "column {$quote($part[1])} does not exist" : $text,
            1052 => preg_match("/^Column '([^']*)'/", $text, $part) === 1 ? "column reference \"{$part[1]}\" is ambiguous" : $text,
            1060 => preg_match("/'([^']*)'$/", $text, $part) === 1 ? "column \"{$part[1]}\" specified more than once" : $text,
            1055, 1140 => preg_match("/nonaggregated column '([^']*)'/", $text, $part) === 1 ? "column \"{$part[1]}\" must appear in the GROUP BY clause or be used in an aggregate function" : $text,
            3065 => 'for SELECT DISTINCT, ORDER BY expressions must appear in select list',
            1242 => 'more than one row returned by a subquery used as an expression',
            1248 => 'subquery in FROM must have an alias',
            1064 => preg_match("/near ''(.*)'' at line/s", $text, $part) === 1 ? "invalid input syntax for type bigint: \"{$part[1]}\"" : $text,
        };
        return self::fail($failure->kind, $state, $name, $message);
    }

    /** One exact number by another, with as many digits as PostgreSQL gives: 16 that count at the least. */
    public static function divide(Decimal $left, Decimal $right): string
    {
        [$a, $b] = [self::split(ltrim((string) $left, '-')), self::split(ltrim((string) $right, '-'))];
        $weight = $a[0] - $b[0] - ($a[1] <= $b[1] ? 1 : 0);
        $scale = max(16 - 4 * $weight, $left->scale, $right->scale, 0);
        return self::round(bcdiv((string) $left, (string) $right, $scale + 2), $scale);
    }

    /** A number with this many digits after the point, away from zero when it is half-way. */
    public static function round(string $number, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        return bcadd($number, str_starts_with($number, '-') ? "-{$half}" : $half, $scale);
    }

    /** @return array{int, int} how many groups of four digits a number has before its point, less one, and the first of them that is not 0 */
    private static function split(string $number): array
    {
        [$whole, $rest] = [...explode('.', $number), ''];
        $groups = str_split(str_pad($whole, (int) ceil(strlen($whole) / 4) * 4, '0', STR_PAD_LEFT), 4);
        $weight = count($groups) - 1;
        array_push($groups, ...($rest === '' ? [] : str_split(str_pad($rest, (int) ceil(strlen($rest) / 4) * 4, '0'), 4)));
        foreach ($groups as $index => $group) {
            if ((int) $group !== 0) {
                return [$weight - $index, (int) $group];
            }
        }
        return [0, 0];
    }

    /** Text as `citext` and ILIKE see it. */
    public static function fold(string $text): string
    {
        return preg_match('/[^\x00-\x7F]/', $text) !== 1 ? strtolower($text) : (function_exists('mb_strtolower') ? mb_strtolower($text) : throw new NotModelled('Text that is not ASCII, compared without upper and lower case, needs the mbstring extension'));
    }
}
