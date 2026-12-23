<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * What takes long to find out about an application and is the same until its code changes, such as its tables.
 * It is kept as JSON in the cache directory of the user, and never in the project.
 */
final class Shelf
{
    /** Files of a state of the code that nothing asked for in so many days are removed. */
    private const int DAYS = 14;

    public static function read(string $key): mixed
    {
        $text = self::readText($key);
        return $text === null ? null : json_decode($text, true);
    }

    public static function write(string $key, mixed $value): void
    {
        $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if ($text !== false) {
            self::writeText($key, $text);
        }
    }

    public static function readText(string $key): ?string
    {
        $file = self::getFile($key);
        $text = $file !== null && is_file($file) ? file_get_contents($file) : false;
        if ($file === null || $text === false) {
            return null;
        }
        @touch($file);
        return $text;
    }

    public static function writeText(string $key, string $text): void
    {
        $file = self::getFile($key);
        if ($file === null || (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0o700, true) && !is_dir(dirname($file)))) {
            return;
        }
        foreach (Glob::any(dirname($file) . '/tables-*.json', dirname($file) . '/kept-*.json') as $old) {
            if (@filemtime($old) < time() - self::DAYS * 86_400) {
                @unlink($old);
            }
        }
        // Another run may read it at this moment.
        $part = "{$file}." . getmypid();
        if (@file_put_contents($part, $text) !== false) {
            @rename($part, $file);
        }
    }

    /**
     * Another text when a file of these changed.
     *
     * @param list<string> $paths files and directories
     */
    public static function fingerprint(array $paths): string
    {
        $state = [];
        foreach ([...$paths, dirname(__DIR__, 3) . '/stubs/app.php', __DIR__] as $path) {
            $files = is_dir($path) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) : (is_file($path) ? [new \SplFileInfo($path)] : []);
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $state[] = "{$file->getPathname()} {$file->getMTime()} {$file->getSize()}";
                }
            }
        }
        sort($state);
        return hash('sha256', implode("\n", $state) . PHP_VERSION);
    }

    private static function getFile(string $key): ?string
    {
        $home = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.cache' : null);
        return $home === null || getenv('TLA_PHP_NO_CACHE') ? null : "{$home}/tla-php/{$key}.json";
    }
}
