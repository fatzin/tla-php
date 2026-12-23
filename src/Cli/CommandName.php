<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

/** How `tla` was called, for the commands that it tells the reader to run: they are copied as they are. */
final class CommandName
{
    private static string $name = 'tla';

    /** @param string $script the first of $argv */
    public static function set(string $script): void
    {
        self::$name = self::find($script, explode(PATH_SEPARATOR, (string) getenv('PATH')));
    }

    public static function get(): string
    {
        return self::$name;
    }

    /** @param list<string> $path the directories where the shell looks for commands */
    public static function find(string $script, array $path): string
    {
        if (basename($script) === 'tla' && str_starts_with($script, '/') && in_array(dirname($script), $path, true)) {
            return 'tla';
        }
        $shown = preg_match('~^[\w./-]+$~', $script) === 1 ? $script : escapeshellarg($script);
        // Composer makes that one executable. Of another, nothing says whether it was called with `php` or not, and with it always works.
        return preg_match('~(^|/)vendor/bin/tla$~', $script) === 1 && is_executable($script) ? $shown : "php {$shown}";
    }
}
