<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Value\Value;

/**
 * What a written piece of PHP leaves for the code after it: an expression that
 * does nothing and cannot fail, and what is known of its value.
 *
 * Integers and booleans stay PHP ones for as long as they can, and `low..high`
 * stays two numbers.
 */
final readonly class Piece
{
    /** A Value of any kind. */
    public const int VALUE = 0;
    /** A PHP int within the range of TLC's. */
    public const int INT = 1;
    /** A PHP bool. */
    public const int BOOL = 2;
    /** The numbers from `code` to `high`. */
    public const int RANGE = 3;

    private function __construct(
        public int $kind,
        public string $code,
        /** @var class-string<Value>|null the class of the value, when it is known */
        public ?string $class = null,
        /** The value itself, when it is known. */
        public ?Value $constant = null,
        public string $high = '',
    ) {
    }

    /** @param class-string<Value>|null $class */
    public static function value(string $code, ?string $class = null, ?Value $constant = null): self
    {
        return new self(self::VALUE, $code, $constant === null ? $class : $constant::class, $constant);
    }

    public static function int(string $code, ?Value $constant = null): self
    {
        return new self(self::INT, $code, constant: $constant);
    }

    public static function bool(string $code, ?Value $constant = null): self
    {
        return new self(self::BOOL, $code, constant: $constant);
    }

    public static function range(string $low, string $high, ?Value $constant = null): self
    {
        return new self(self::RANGE, $low, constant: $constant, high: $high);
    }

    /** Whether the code may be written twice: a variable, a number, an element of the constants. */
    public function isPlain(): bool
    {
        return preg_match('/^(\$\w+(\[\d+\])?(->value)?|\(?-?\d+\)?|true|false)$/D', $this->code) === 1;
    }
}
