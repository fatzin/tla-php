<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** Looks for files with several patterns at once. PHP on Alpine Linux and in WebAssembly has no GLOB_BRACE for that. */
final class Glob
{
    /** @return list<string> what fits the first pattern, then what fits the second one, ... */
    public static function any(string ...$patterns): array
    {
        return array_merge(...array_map(static fn (string $pattern) => glob($pattern) ?: [], array_values($patterns)));
    }

    /** Whether a program asks for the braces, which it only can where PHP has them. */
    public static function hasBraces(int $flags): bool
    {
        return defined('GLOB_BRACE') && ($flags & GLOB_BRACE) !== 0;
    }
}
