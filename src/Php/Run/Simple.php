<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * Functions of PHP that say nothing, throw nothing and see only their arguments, as long as these have the types that are written here.
 * They are called at once. Everything else goes through Natives::call().
 */
final class Simple
{
    /** For each parameter: "s" a text, "i" an int, "n" a number, "k" the key of an array, "a" an array, "*" anything. Behind "|" are those that may be left out. */
    private const array TYPES = [
        'abs' => 'n', 'array_is_list' => 'a', 'array_key_exists' => 'ka', 'array_key_first' => 'a', 'array_key_last' => 'a', 'ceil' => 'n',
        'count' => 'a', 'floor' => 'n', 'is_array' => '*', 'is_bool' => '*', 'is_float' => '*', 'is_int' => '*', 'is_null' => '*', 'is_string' => '*',
        'lcfirst' => 's', 'ltrim' => 's', 'md5' => 's', 'rtrim' => 's', 'str_contains' => 'ss', 'str_ends_with' => 'ss', 'str_replace' => 'sss',
        'str_starts_with' => 'ss', 'strcasecmp' => 'ss', 'strcmp' => 'ss', 'strlen' => 's', 'strrev' => 's', 'strtolower' => 's', 'strtoupper' => 's',
        'strtr' => 'sss', 'substr' => 'si|i', 'trim' => 's', 'ucfirst' => 's',
    ];

    /** What longer texts become could be too much for the memory. */
    private const int LONGEST = 1 << 12;

    /** @return array{int, string}|null how many arguments it needs, and the type of each one it can have */
    public static function find(string $name): ?array
    {
        $types = self::TYPES[$name] ?? null;
        if ($types === null) {
            return null;
        }
        $least = strpos($types, '|');
        return $least === false ? [strlen($types), $types] : [$least, str_replace('|', '', $types)];
    }

    /** @param list<mixed> $args as many as the function can have */
    public static function suits(string $types, array $args): bool
    {
        foreach ($args as $index => $value) {
            $suits = match ($types[$index]) {
                's' => is_string($value) && strlen($value) < self::LONGEST,
                'i' => is_int($value),
                'n' => is_int($value) || is_float($value),
                'k' => is_int($value) || is_string($value),
                'a' => is_array($value),
                default => !is_resource($value),
            };
            if (!$suits) {
                return false;
            }
        }
        return true;
    }
}
