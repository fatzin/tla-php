<?php

// Without strict_types on purpose: this file makes the calls and conversions
// that PHP makes in files without it.

namespace TlaPhp\Php\Run;

final class Weak
{
    /** @param array<int|string, mixed> $arguments */
    public static function call(string $function, array $arguments): mixed
    {
        return $function(...$arguments);
    }

    /**
     * @param class-string|object $of an object of the host, or its class for a static method
     * @param array<int|string, mixed> $arguments
     */
    public static function callMethod(string|object $of, string $method, array $arguments): mixed
    {
        return is_string($of) ? $of::$method(...$arguments) : $of->$method(...$arguments);
    }

    /** @param array<int|string, mixed> $arguments */
    public static function make(string $class, array $arguments): object
    {
        return new $class(...$arguments);
    }

    /** What an operator gives when a side is a number of BcMath, in a function that was called without strict types. */
    public static function operate(string $operator, mixed $left, mixed $right): mixed
    {
        return self::apply($operator, $left, $right);
    }

    /** A number of BcMath asks who called the function with the operator whether it may convert the other side: here, the file of the caller decides. */
    public static function apply(string $operator, mixed $left, mixed $right): mixed
    {
        return match ($operator) {
            '+' => $left + $right,
            '-' => $left - $right,
            '*' => $left * $right,
            '/' => $left / $right,
            '%' => $left % $right,
            '**' => $left ** $right,
            '&' => $left & $right,
            '|' => $left | $right,
            '^' => $left ^ $right,
            '<<' => $left << $right,
            '>>' => $left >> $right,
            '==' => $left == $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            '>=' => $left >= $right,
            '<=>' => $left <=> $right,
        };
    }

    /** Converts a scalar as PHP does for a parameter of a scalar type; throws a TypeError when it cannot. */
    public static function convert(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => (static fn (int $value) => $value)($value),
            'float' => (static fn (float $value) => $value)($value),
            'string' => (static fn (string $value) => $value)($value),
            'bool' => (static fn (bool $value) => $value)($value),
        };
    }
}
