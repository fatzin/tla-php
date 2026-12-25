<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The memory that Linux gives to the container, or to the group of processes, that this one is in. Who takes more is killed, and says nothing. */
final class MemoryGroup
{
    /** In bytes, or null when there is no limit. */
    public static function readLimit(string $groups = '/proc/self/cgroup', string $directory = '/sys/fs/cgroup'): ?int
    {
        $limits = [];
        foreach (explode("\n", (string) @file_get_contents($groups)) as $line) {
            [, $controllers, $path] = explode(':', $line, 3) + ['', '', ''];
            $isOld = in_array('memory', explode(',', $controllers), true);
            if ($path === '' || ($controllers !== '' && !$isOld)) {
                continue;
            }
            [$top, $file] = $isOld ? ["{$directory}/memory", 'memory.limit_in_bytes'] : [$directory, 'memory.max'];
            // Each group is held to the limits of those around it.
            for ($path = rtrim($path, '/'); ; $path = substr($path, 0, (int) strrpos($path, '/'))) {
                $limit = trim((string) @file_get_contents("{$top}{$path}/{$file}"));
                if (ctype_digit($limit)) {
                    $limits[] = (int) $limit;
                }
                if ($path === '') {
                    break;
                }
            }
        }
        return $limits === [] ? null : min($limits);
    }
}
