<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** An exact number of a database, such as a DECIMAL column has or SUM() gives. PDO reads it as text. */
final readonly class Decimal
{
    /** Digits that AVG() and / add to those of what they divide: div_precision_increment. */
    private const int MORE_DIGITS = 4;

    /** The number is `$units / 10 ** $scale`. */
    private function __construct(public int $units, public int $scale) {}

    /** The number as it is written, or null when the value is not an exact number. */
    public static function of(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (is_int($value)) {
            return new self($value, 0);
        }
        if (!is_string($value) || preg_match('/^\s*([+-]?)0*(\d*)(?:\.(\d*))?\s*$/', $value, $match) !== 1 || $match[2] . ($match[3] ?? '') === '' && !str_contains($value, '0')) {
            return null;
        }
        $digits = $match[2] . ($match[3] ?? '');
        $units = (int) $digits;
        if ($digits !== '' && ltrim($digits, '0') !== ltrim((string) $units, '0')) {
            throw self::isTooLong();
        }
        return new self($match[1] === '-' ? -$units : $units, strlen($match[3] ?? ''));
    }

    /** With this many digits after the point; halves are rounded away from zero. */
    public function rescale(int $scale): self
    {
        if ($scale >= $this->scale) {
            return new self(self::multiply($this->units, self::power($scale - $this->scale)), $scale);
        }
        // Of more digits than an integer has, none is left.
        return new self($this->scale - $scale > 18 ? 0 : self::divide($this->units, self::power($this->scale - $scale)), $scale);
    }

    /** What an operator gives for two exact numbers, or null for a division by zero. */
    public static function operate(string $operator, self $a, self $b): ?self
    {
        $scale = max($a->scale, $b->scale);
        switch ($operator) {
            case '+':
            case '-':
                $units = $operator === '+' ? $a->rescale($scale)->units + $b->rescale($scale)->units : $a->rescale($scale)->units - $b->rescale($scale)->units;
                return is_int($units) ? new self($units, $scale) : throw self::isTooLong();
            case '*':
                return new self(self::multiply($a->units, $b->units), $a->scale + $b->scale);
            case '/':
                return $b->units === 0 ? null : new self(self::divide(self::multiply($a->units, self::power($b->scale + self::MORE_DIGITS)), $b->units), $a->scale + self::MORE_DIGITS);
            case '%':
                return $b->units === 0 ? null : new self($a->rescale($scale)->units % $b->rescale($scale)->units, $scale);
        }
        throw new NotModelled("The SQL operator {$operator} is not modelled");
    }

    public static function compare(self $a, self $b): int
    {
        $scale = max($a->scale, $b->scale);
        return $a->rescale($scale)->units <=> $b->rescale($scale)->units;
    }

    /** How many digits it has before the point. */
    public function countWhole(): int
    {
        $whole = $this->scale > 18 ? 0 : intdiv($this->units, self::power($this->scale));
        return $whole === 0 ? 0 : strlen(ltrim((string) $whole, '-'));
    }

    public function toFloat(): float
    {
        return (float) (string) $this;
    }

    public function __toString(): string
    {
        $digits = str_pad(ltrim((string) $this->units, '-'), $this->scale + 1, '0', STR_PAD_LEFT);
        return ($this->units < 0 ? '-' : '') . ($this->scale === 0 ? $digits : substr($digits, 0, -$this->scale) . '.' . substr($digits, -$this->scale));
    }

    private static function power(int $exponent): int
    {
        return $exponent > 18 ? throw self::isTooLong() : 10 ** $exponent;
    }

    private static function multiply(int $a, int $b): int
    {
        $product = $a * $b;
        return is_int($product) ? $product : throw self::isTooLong();
    }

    private static function divide(int $a, int $b): int
    {
        $rest = abs($a % $b);
        return intdiv($a, $b) + ($rest >= abs($b) - $rest ? (($a < 0) === ($b < 0) ? 1 : -1) : 0);
    }

    private static function isTooLong(): NotModelled
    {
        return new NotModelled('Decimals of more than 18 digits are not modelled');
    }
}
