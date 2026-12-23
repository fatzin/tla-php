<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

/**
 * Runs bin/tla again in a PHP without Xdebug, as composer/xdebug-handler does
 * for Composer. Xdebug slows every call down and turns the JIT of OPcache off;
 * its step debugger also prints a warning on every run.
 *
 * The JIT makes a long check of a specification a quarter to a third faster. `tla php`
 * runs too much different code for too short a time: it is slower with it.
 *
 * Set TLA_PHP_ALLOW_XDEBUG=1 to keep Xdebug, for example to profile.
 */
final class Restart
{
    private const RESTARTED = 'TLA_PHP_RESTARTED';
    private const JIT = ['opcache.enable_cli=1', 'opcache.jit=tracing', 'opcache.jit_buffer_size=128M'];

    /**
     * Restarts when it should and returns the exit code of the new process,
     * or null to run here.
     *
     * @param list<string> $argv
     */
    public static function run(array $argv): ?int
    {
        $gainsFromJit = ($argv[1] ?? '') !== 'php';
        if (!$gainsFromJit && (int) ini_get('opcache.jit_buffer_size') > 0) {
            @ini_set('opcache.jit', 'off'); // says so where the JIT is off already
        }
        if (!extension_loaded('xdebug') || getenv('TLA_PHP_ALLOW_XDEBUG') !== false || getenv(self::RESTARTED) !== false) {
            return null;
        }
        $ini = self::writeIni();
        if ($ini === null) {
            return null;
        }
        $command = [PHP_BINARY, '-n', '-c', $ini];
        foreach ($gainsFromJit ? self::JIT : ['opcache.jit=disable'] as $setting) {
            $command[] = '-d';
            $command[] = $setting;
        }
        $command = [...$command, ...$argv];
        putenv(self::RESTARTED . '=1');
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($process)) {
            putenv(self::RESTARTED);
            unlink($ini);
            return null;
        }
        if (function_exists('pcntl_signal')) {
            // Ctrl-C reaches the child too; let it end and report.
            pcntl_signal(SIGINT, SIG_IGN);
        }
        $exitCode = proc_close($process);
        unlink($ini);
        return $exitCode;
    }

    /**
     * The loaded ini files with the lines that load Xdebug commented out.
     */
    private static function writeIni(): ?string
    {
        $files = [];
        $loaded = php_ini_loaded_file();
        if ($loaded !== false) {
            $files[] = $loaded;
        }
        $scanned = php_ini_scanned_files();
        if ($scanned !== false) {
            foreach (explode(',', $scanned) as $file) {
                if (trim($file) !== '') {
                    $files[] = trim($file);
                }
            }
        }
        $content = '';
        foreach ($files as $file) {
            $text = @file_get_contents($file);
            if ($text === false) {
                return null;
            }
            $content .= preg_replace('/^(\s*zend_extension\s*=\s*["\']?[^\s"\']*xdebug)/mi', ';$1', $text) . "\n";
        }
        // Settings given with -d on the command line are not in the files.
        foreach (['memory_limit'] as $name) {
            $content .= "{$name}=" . ini_get($name) . "\n";
        }
        $path = tempnam(sys_get_temp_dir(), 'tla-php-');
        if ($path === false || file_put_contents($path, $content) === false) {
            return null;
        }
        return $path;
    }
}
