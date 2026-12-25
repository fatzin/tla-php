<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The memory and the time a search may use, so that it ends with a report and not with a fatal error of PHP, or cut off by somebody. */
final class Budget
{
    /** What is left over is for the step at hand and the report. */
    private const float SHARE = 0.8;

    /** How long each search may take, if there is a limit. */
    public static ?int $seconds = null;
    private static float $started = 0.0;
    /** What the container may use, when it has a limit. */
    private static ?int $group = null;

    public static function start(): void
    {
        self::$started = microtime(true);
        self::$group = MemoryGroup::readLimit();
    }

    /** The bytes that this process may use, or null when nothing limits it. */
    public static function getMemory(): ?int
    {
        $limits = array_filter([self::readSetting(), self::$group], is_int(...));
        return $limits === [] ? null : min($limits);
    }

    private static function readSetting(): ?int
    {
        $limit = (string) ini_get('memory_limit');
        return $limit === '' || $limit[0] === '-' ? null : ini_parse_quantity($limit);
    }

    /** What ran out, for the sentence "Not finished: N states ...". */
    public static function describe(int $states): string
    {
        return self::isLate() ? 'after ' . self::$seconds . " seconds {$states} states were tried" : "{$states} states filled the memory";
    }

    /** What to raise. */
    public static function getOption(): string
    {
        return match (true) {
            self::isLate() => '--max-seconds',
            self::$group !== null && self::$group === self::getMemory() => 'the memory of the container or group of processes that TLA-PHP runs in, which is less than --memory',
            default => '--memory',
        };
    }

    private static function isLate(): bool
    {
        return self::$seconds !== null && microtime(true) - self::$started > self::$seconds;
    }

    public static function isSpent(): bool
    {
        if (self::isLate()) {
            return true;
        }
        $limit = self::getMemory();
        return $limit !== null && memory_get_usage() > self::SHARE * $limit;
    }
}
