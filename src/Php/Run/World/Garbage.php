<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Decides when PHP looks for cycles of objects that nobody uses. By itself it does so after every few thousand
 * objects, and each time it goes through all that is in memory, which took two thirds of the time of a large scenario.
 */
final class Garbage
{
    private const int STEP = 256 * 1024 * 1024;

    private int $next;
    private readonly bool $wasEnabled;

    public function __construct()
    {
        $this->wasEnabled = gc_enabled();
        gc_disable();
        $this->plan();
    }

    /** Whether much was added since the last time. */
    public function isDue(): bool
    {
        return memory_get_usage() > $this->next;
    }

    public function collect(): void
    {
        gc_collect_cycles();
        $this->plan();
    }

    /** Whether what is only kept to be faster should not be kept. */
    public function isNearLimit(): bool
    {
        $limit = self::readLimit();
        return $limit !== null && memory_get_usage() > intdiv($limit, 2);
    }

    public function stop(): void
    {
        if ($this->wasEnabled) {
            gc_enable();
        }
    }

    private function plan(): void
    {
        $limit = self::readLimit();
        $used = memory_get_usage();
        $this->next = $used + ($limit === null ? self::STEP : min(self::STEP, max(1024 * 1024, intdiv($limit - $used, 3))));
    }

    private static function readLimit(): ?int
    {
        $limit = (string) ini_get('memory_limit');
        return $limit === '' || $limit[0] === '-' ? null : ini_parse_quantity($limit);
    }
}
