<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What PHP says of a file when it compiles it, which it does without running anything of it. */
final class Lint
{
    /**
     * @param array<string, string> $settings of php.ini
     * @return list<array{string, string, int}> the kind, such as "Fatal error" or "Deprecated", the message and the line of each
     */
    public static function check(string $source, array $settings = []): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'tla-php-lint-');
        try {
            file_put_contents($file, $source);
            $command = [PHP_BINARY, '-n'];
            foreach (['display_errors' => '1', 'log_errors' => '0', 'html_errors' => '0', 'error_reporting' => (string) E_ALL, 'fatal_error_backtraces' => '0'] + $settings as $name => $value) {
                array_push($command, '-d', "{$name}={$value}");
            }
            $process = proc_open([...$command, '-l', $file], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
            $said = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';
            is_resource($process) && proc_close($process);
        } finally {
            unlink($file);
        }
        return self::read($said, $file);
    }

    /** @return list<array{string, string, int}> */
    private static function read(string $said, string $file): array
    {
        preg_match_all('/^(Parse error|Fatal error|Warning|Notice|Deprecated): (.*?) in ' . preg_quote($file, '/') . ' on line (\d+)$/ms', $said, $matches, PREG_SET_ORDER);
        return array_map(static fn (array $match) => [$match[1], str_replace($file, "\1", $match[2]), (int) $match[3]], $matches);
    }

    /** @return array{string, int}|null the message and the line of what PHP cannot parse */
    public static function findSyntaxError(string $source): ?array
    {
        try {
            \PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (\Error $error) {
            return [$error->getMessage(), $error->getLine()];
        }
        return null;
    }
}
