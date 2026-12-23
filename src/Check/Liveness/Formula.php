<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

/**
 * A temporal formula in negation normal form: `~` only on literals, which are
 * states or actions the checker evaluates (see Translator::$predicates).
 */
final class Formula
{
    public const string TRUE = 'true';
    public const string FALSE = 'false';
    public const string LITERAL = 'literal';
    public const string AND = 'and';
    public const string OR = 'or';
    public const string ALWAYS = 'always';
    public const string EVENTUALLY = 'eventually';
    /** `SF_v(A)`: if a state predicate holds infinitely often, so does an action. */
    public const string STRONG = 'strong';

    private ?string $key = null;

    /** @param list<self> $parts */
    private function __construct(
        public readonly string $kind,
        public readonly array $parts = [],
        /** The predicate of a literal. */
        public readonly int $predicate = -1,
        public readonly bool $isPositive = true,
        public readonly bool $isAction = false,
    ) {
    }

    public static function constant(bool $value): self
    {
        return new self($value ? self::TRUE : self::FALSE);
    }

    public static function literal(int $predicate, bool $isAction, bool $isPositive): self
    {
        return new self(self::LITERAL, [], $predicate, $isPositive, $isAction);
    }

    /** @param list<self> $parts */
    public static function all(array $parts): self
    {
        return self::combine(self::AND, self::TRUE, self::FALSE, $parts);
    }

    /** @param list<self> $parts */
    public static function any(array $parts): self
    {
        return self::combine(self::OR, self::FALSE, self::TRUE, $parts);
    }

    public static function always(self $formula): self
    {
        // [][]F = []F and []<>[]F = <>[]F
        return $formula->isStable(self::ALWAYS, self::EVENTUALLY) ? $formula : new self(self::ALWAYS, [$formula]);
    }

    public static function eventually(self $formula): self
    {
        // <><>F = <>F and <>[]<>F = []<>F
        return $formula->isStable(self::EVENTUALLY, self::ALWAYS) ? $formula : new self(self::EVENTUALLY, [$formula]);
    }

    /** Infinitely often `$enabled` implies infinitely often `$action`, both literals. */
    public static function strong(self $enabled, self $action): self
    {
        return new self(self::STRONG, [$enabled, $action]);
    }

    private function isStable(string $operator, string $dual): bool
    {
        return $this->kind === self::TRUE || $this->kind === self::FALSE || $this->kind === $operator
            || ($this->kind === $dual && $this->parts[0]->kind === $operator);
    }

    /** @param list<self> $parts */
    private static function combine(string $kind, string $unit, string $zero, array $parts): self
    {
        $flat = [];
        foreach ($parts as $part) {
            if ($part->kind === $zero) {
                return $part;
            }
            foreach ($part->kind === $kind ? $part->parts : [$part] as $inner) {
                if ($inner->kind !== $unit) {
                    $flat[$inner->getKey()] = $inner;
                }
            }
        }
        return match (count($flat)) {
            0 => new self($unit),
            1 => reset($flat),
            default => new self($kind, array_values($flat)),
        };
    }

    /** Identifies equal formulas. */
    public function getKey(): string
    {
        return $this->key ??= $this->kind === self::LITERAL
            ? ($this->isPositive ? '' : '~') . $this->predicate
            : "{$this->kind}(" . implode(',', array_map(static fn (self $part) => $part->getKey(), $this->parts)) . ')';
    }

    /** Whether it is a boolean combination of literals. */
    public function isPropositional(): bool
    {
        return match ($this->kind) {
            self::TRUE, self::FALSE, self::LITERAL => true,
            self::AND, self::OR => array_filter($this->parts, static fn (self $part) => !$part->isPropositional()) === [],
            default => false,
        };
    }

    public function mentionsAction(): bool
    {
        if ($this->kind === self::LITERAL) {
            return $this->isAction;
        }
        foreach ($this->parts as $part) {
            if ($part->mentionsAction()) {
                return true;
            }
        }
        return false;
    }

    /**
     * The value of a propositional formula.
     *
     * @param \Closure(int): bool $holds the value of a predicate
     */
    public function evaluate(\Closure $holds): bool
    {
        switch ($this->kind) {
            case self::LITERAL:
                return $holds($this->predicate) === $this->isPositive;
            case self::AND:
                foreach ($this->parts as $part) {
                    if (!$part->evaluate($holds)) {
                        return false;
                    }
                }
                return true;
            case self::OR:
                foreach ($this->parts as $part) {
                    if ($part->evaluate($holds)) {
                        return true;
                    }
                }
                return false;
        }
        return $this->kind === self::TRUE;
    }
}
