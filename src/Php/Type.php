<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * The type of a PHP expression. The translation is typed: TLA+ cannot compare
 * an integer with a string, so every mix of types is refused before checking.
 *
 * The bounds (`min`, `max`, `values`, `nonEmpty`) come from PHPDoc. They give
 * parameters their domains and properties a claim to check; they play no part
 * in what a value may be assigned to.
 */
final readonly class Type
{
    /** @param list<int|string>|null $values the only values, or names of enum cases */
    public function __construct(
        public Kind $kind,
        public bool $nullable = false,
        public ?ClassInfo $enum = null,
        public ?Type $key = null,
        public ?Type $value = null,
        public ?int $min = null,
        public ?int $max = null,
        public ?array $values = null,
        public bool $nonEmpty = false,
    ) {
    }

    public static function of(Kind $kind): self
    {
        return new self($kind, $kind === Kind::Null);
    }

    public static function enum(ClassInfo $enum): self
    {
        return new self(Kind::Enum, enum: $enum);
    }

    public static function listOf(Type $value): self
    {
        return new self(Kind::List, value: $value);
    }

    public static function map(Type $key, Type $value): self
    {
        return new self(Kind::Map, key: $key, value: $value);
    }

    public function withNullable(bool $nullable): self
    {
        return $nullable === $this->nullable
            ? $this
            : new self($this->kind, $nullable, $this->enum, $this->key, $this->value, $this->min, $this->max, $this->values, $this->nonEmpty);
    }

    public function isArray(): bool
    {
        return in_array($this->kind, [Kind::List, Kind::Map, Kind::EmptyArray], true);
    }

    /** Whether every non-null value of `$other` is one of this type, null inside arrays included. */
    public function accepts(Type $other): bool
    {
        if ($other->kind === Kind::Null) {
            return true;
        }
        if ($other->kind === Kind::EmptyArray) {
            return $this->isArray();
        }
        if ($this->kind !== $other->kind) {
            return false;
        }
        return match ($this->kind) {
            Kind::Enum => $this->enum === $other->enum,
            Kind::List => self::elementAccepts($this->value, $other->value),
            Kind::Map => self::elementAccepts($this->key, $other->key) && self::elementAccepts($this->value, $other->value),
            default => true,
        };
    }

    private static function elementAccepts(?Type $type, ?Type $other): bool
    {
        return $type !== null && $other !== null && ($type->nullable || !$other->nullable) && $type->accepts($other);
    }

    /** The smallest type with the values of both, or null when they do not mix. */
    public function join(Type $other): ?self
    {
        $nullable = $this->nullable || $other->nullable;
        if ($this->kind === Kind::Null) {
            return $other->withNullable(true);
        }
        if ($other->kind === Kind::Null) {
            return $this->withNullable(true);
        }
        if ($this->accepts($other)) {
            return $this->withNullable($nullable);
        }
        if ($other->accepts($this)) {
            return $other->withNullable($nullable);
        }
        if ($this->kind !== $other->kind || $this->value === null || $other->value === null) {
            return null;
        }
        $value = $this->value->join($other->value);
        if ($value === null) {
            return null;
        }
        if ($this->kind === Kind::List) {
            return new self(Kind::List, $nullable, value: $value);
        }
        return $this->key !== null && $other->key !== null && $this->key->accepts($other->key)
            ? new self(Kind::Map, $nullable, key: $this->key, value: $value)
            : null;
    }

    /** Whether two equal TLA+ values of this type may be PHP arrays in different orders. */
    public function hasKeyOrder(): bool
    {
        return $this->kind === Kind::Map || ($this->value !== null && $this->value->hasKeyOrder());
    }

    public function containsNull(): bool
    {
        return $this->nullable || ($this->value !== null && $this->value->containsNull());
    }

    public function containsString(): bool
    {
        return $this->kind === Kind::String || ($this->value !== null && $this->value->containsString());
    }

    public function __toString(): string
    {
        if ($this->kind === Kind::Null) {
            return 'null';
        }
        $name = match ($this->kind) {
            Kind::Int => match (true) {
                $this->values !== null => implode('|', $this->values),
                $this->min !== null || $this->max !== null => 'int<' . ($this->min ?? 'min') . ', ' . ($this->max ?? 'max') . '>',
                default => 'int',
            },
            Kind::Bool => 'bool',
            Kind::String => $this->values !== null
                ? implode('|', array_map(static fn (int|string $value) => "'{$value}'", $this->values))
                : ($this->nonEmpty ? 'non-empty-string' : 'string'),
            Kind::Enum => $this->values !== null
                ? implode('|', array_map(fn (int|string $case) => "{$this->enum?->shortName}::{$case}", $this->values))
                : (string) $this->enum?->shortName,
            Kind::List => ($this->nonEmpty ? 'non-empty-list' : 'list') . "<{$this->value}>",
            Kind::Map => ($this->nonEmpty ? 'non-empty-array' : 'array') . "<{$this->key}, {$this->value}>",
            Kind::EmptyArray => '[]',
            Kind::UnknownArray => 'array',
            Kind::This => '$this',
        };
        return $this->nullable ? "{$name}|null" : $name;
    }
}
