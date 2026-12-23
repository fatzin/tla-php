<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

/**
 * Turns the text that Writer wrote into a PHP function.
 *
 * OPcache optimizes files only, and its JIT compiles only what is in a file. So
 * with OPcache the text goes through a file: one that did not exist, with a
 * name that nobody can guess, that only this user can read or write, and that is
 * deleted as soon as it was read. Without OPcache, or when there is no place for
 * the file, the text is evaluated as it is, which gives the same, slower.
 */
final class Loader
{
    private static ?bool $usesFiles = null;

    /** @param string $code the body of a file that returns a closure */
    public static function load(string $code): \Closure
    {
        self::$usesFiles ??= filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL) && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)
            && function_exists('opcache_get_status');
        return (self::$usesFiles ? self::loadFile($code) : null) ?? eval($code);
    }

    private static function loadFile(string $code): ?\Closure
    {
        // A new name each time: OPcache does not look again at a file that it knows.
        $path = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'tla-php-' . bin2hex(random_bytes(16)) . '.php';
        $mask = umask(0077);
        $file = @fopen($path, 'x');
        umask($mask);
        if ($file === false) {
            self::$usesFiles = false;
            return null;
        }
        try {
            $isWritten = @fwrite($file, "<?php\n" . $code) === strlen($code) + 6;
            fclose($file);
            // OPcache leaves files alone that changed in the last seconds.
            if (!$isWritten || !@touch($path, time() - 3600)) {
                self::$usesFiles = false;
                return null;
            }
            return require $path;
        } finally {
            @unlink($path);
        }
    }
}
