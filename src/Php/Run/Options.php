<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The options that the command line gives a program. */
final class Options
{
    /**
     * What getopt() finds in the arguments.
     *
     * @param list<string> $args with the name of the program first
     * @param array<mixed> $long
     * @return array{array<int|string, mixed>, int} the options, and where the other arguments begin
     */
    public static function find(array $args, string $short, array $long): array
    {
        preg_match('/^(?:[0-9A-Za-z]:{0,2})*/', $short, $match);
        preg_match_all('/([0-9A-Za-z])(:{0,2})/', $match[0], $matches, PREG_SET_ORDER);
        $letters = [];
        foreach ($matches as [, $letter, $colons]) {
            $letters[$letter] ??= strlen($colons);
        }
        $names = [];
        foreach ($long as $name) {
            $name = strstr("{$name}\0", "\0", true);
            $colons = str_ends_with($name, '::') ? 2 : (str_ends_with($name, ':') ? 1 : 0);
            $names[substr($name, 0, strlen($name) - $colons)] ??= $colons;
        }
        $found = [];
        $add = static function (string $name, string|false $value) use (&$found): void {
            if (array_key_exists($name, $found)) {
                $found[$name] = [...(array) $found[$name], $value];
            } else {
                $found[$name] = $value;
            }
        };
        $index = 1;
        while ($index < count($args) && strlen($args[$index]) > 1 && $args[$index][0] === '-') {
            $arg = $args[$index++];
            if ($arg === '--') {
                break;
            }
            if ($arg[1] === '-') {
                [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => null];
                if ($name === '' || $value === '' || !isset($names[$name])) { // PHP does not know `--name=`
                    continue;
                }
                self::take($add, $name, $value === null ? null : (string) preg_replace('/^=/', '', $value), $names[$name], $args, $index);
                continue;
            }
            for ($at = 1; $at < strlen($arg); $at++) {
                $letter = $arg[$at];
                if ($letter === ':') {
                    break;
                }
                if (!isset($letters[$letter])) {
                    continue;
                }
                if ($letters[$letter] > 0) {
                    $value = substr($arg, $at + 1);
                    self::take($add, $letter, $value === '' ? null : (string) preg_replace('/^=/', '', $value), $letters[$letter], $args, $index);
                    break;
                }
                $add($letter, false);
            }
        }
        return [$found, $index];
    }

    /** @param list<string> $args */
    private static function take(\Closure $add, string $name, ?string $value, int $colons, array $args, int &$index): void
    {
        if ($colons === 1 && $value === null) {
            if ($index >= count($args)) {
                return; // the value that it needs is missing
            }
            $value = $args[$index++];
        }
        $add($name, $colons === 0 ? false : $value ?? false);
    }
}
