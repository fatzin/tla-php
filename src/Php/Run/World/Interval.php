<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** A length of time in SQL, such as INTERVAL 5 MINUTE. */
final readonly class Interval
{
    /** Seconds of each unit; a month has no number of them. */
    private const array SECONDS = ['second' => 1, 'sec' => 1, 'minute' => 60, 'min' => 60, 'hour' => 3600, 'day' => 86_400, 'week' => 604_800];

    public function __construct(public int $months, public int $seconds) {}

    /**
     * What a unit is worth: ['month', how many] or [seconds, 1]; null for a word that is no unit.
     *
     * @return array{string|int, int}|null
     */
    public static function measure(string $unit): ?array
    {
        $unit = rtrim(strtolower($unit), 's');
        return match (true) {
            isset(self::SECONDS[$unit]) => [self::SECONDS[$unit], 1],
            $unit === 'month' || $unit === 'mon' => ['month', 1],
            $unit === 'quarter' => ['month', 3],
            $unit === 'year' => ['month', 12],
            default => null,
        };
    }

    /** What PostgreSQL reads in '1 day 02:00:00' or '5 minutes'; null for a text it does not take. */
    public static function read(string $text): ?self
    {
        $months = $seconds = 0;
        $rest = trim($text);
        while ($rest !== '') {
            if (preg_match('/^([+-]?)(\d+):(\d\d)(?::(\d\d))?\s*/', $rest, $match) === 1) {
                $seconds += ($match[1] === '-' ? -1 : 1) * ((int) $match[2] * 3600 + (int) $match[3] * 60 + (int) ($match[4] ?? 0));
            } elseif (preg_match('/^([+-]?\d+(?:\.\d+)?)\s*([a-z]+)\s*/i', $rest, $match) === 1 && ($unit = self::measure($match[2])) !== null) {
                $months += $unit[0] === 'month' ? (int) $match[1] * $unit[1] : 0;
                $seconds += $unit[0] === 'month' ? 0 : (int) round((float) $match[1] * (int) $unit[0]);
            } else {
                return null;
            }
            $rest = substr($rest, strlen($match[0]));
        }
        return trim($text) === '' ? null : new self($months, $seconds);
    }

    /** A time and an interval, in either order, or two intervals. */
    public static function operate(string $operator, mixed $left, mixed $right): self|string|null
    {
        if ($left === null || $right === null) {
            return null;
        }
        $sign = $operator === '-' ? -1 : 1;
        if ($left instanceof self && $right instanceof self && ($operator === '+' || $operator === '-')) {
            return new self($left->months + $sign * $right->months, $left->seconds + $sign * $right->seconds);
        }
        if ($left instanceof self && is_numeric($right) && $operator === '*') {
            return new self((int) ($left->months * $right), (int) ($left->seconds * $right));
        }
        if ($right instanceof self && is_numeric($left) && $operator === '*') {
            return self::operate('*', $right, $left);
        }
        if ($left instanceof self && $operator === '+') {
            [$left, $right] = [$right, $left];
        }
        $time = $right instanceof self && is_string($left) && ($operator === '+' || $operator === '-') ? ColumnType::readTime($left) : null;
        if ($time === null) {
            throw new NotModelled("The operator {$operator} between these values and an interval is not modelled");
        }
        $moment = new \DateTimeImmutable("{$time} UTC");
        if ($right->months !== 0) {
            // The last day of a month that is too short.
            $first = $moment->modify('first day of this month')->modify(($sign * $right->months) . ' months');
            $moment = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $moment->format('j'), (int) $first->format('t')));
        }
        $moment = $moment->modify(($sign * $right->seconds) . ' seconds');
        // MySQL gives a date for a date and whole days.
        $isDate = !Sql::$isPostgres && preg_match('/^\d+-\d+-\d+$/', trim($left)) === 1 && $right->seconds % 86_400 === 0;
        return $moment->format($isDate ? 'Y-m-d' : ('Y-m-d H:i:s' . (str_contains($time, '.') ? '.u' : '')));
    }
}
