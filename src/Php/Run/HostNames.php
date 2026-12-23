<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * Which constants and functions are of PHP. The program that TLA-PHP runs in may have others, of its own or of
 * packages that Composer loaded, and those are not there for the code that is checked.
 */
final class HostNames
{
    /** @var array<string, true> constants that are of PHP, which they will always be */
    private static array $constants = [];
    /** @var array<string, true> the same for functions */
    private static array $functions = [];

    public static function hasConstant(string $name): bool
    {
        if (isset(self::$constants[$name])) {
            return true;
        }
        if (!defined($name) || array_key_exists(ltrim($name, '\\'), get_defined_constants(true)['user'] ?? [])) {
            return false;
        }
        return self::$constants[$name] = true;
    }

    public static function hasFunction(string $name): bool
    {
        if (isset(self::$functions[$name])) {
            return true;
        }
        if (!function_exists($name) || !(new \ReflectionFunction($name))->isInternal()) {
            return false;
        }
        return self::$functions[$name] = true;
    }
}
