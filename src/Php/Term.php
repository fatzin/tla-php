<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * The TLA+ expression of a PHP value, with its type and what is known when it
 * is a condition that turned out true or false.
 */
final readonly class Term
{
    /**
     * @param array<string, bool> $whenTrue TLA+ conditions and their values when this one is true
     * @param array<string, bool> $whenFalse
     */
    public function __construct(
        public string $text,
        public Type $type,
        public array $whenTrue = [],
        public array $whenFalse = [],
    ) {
    }

    public static function bool(string $text, array $whenTrue = [], array $whenFalse = []): self
    {
        return new self($text, Type::of(Kind::Bool), [...$whenTrue, $text => true], [...$whenFalse, $text => false]);
    }

    public static function int(string $text): self
    {
        return new self($text, Type::of(Kind::Int));
    }

    public function withType(Type $type): self
    {
        return new self($this->text, $type, $this->whenTrue, $this->whenFalse);
    }
}
