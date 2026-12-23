<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * What the PHP variables and properties hold at one point of a method, as TLA+
 * expressions over the state before the call and the names bound so far. Those
 * never change their meaning, so the facts known about them stay true.
 */
final readonly class Env
{
    /**
     * @param array<string, Term> $locals variables certainly assigned here
     * @param array<string, Term> $properties properties certainly initialized here
     * @param array<string, bool> $facts TLA+ conditions known to be true or false here
     */
    public function __construct(public array $locals = [], public array $properties = [], public array $facts = [])
    {
    }

    /** @param array<string, Term> $locals */
    public function withLocals(array $locals): self
    {
        return new self($locals, $this->properties, $this->facts);
    }

    public function withLocal(string $name, Term $term): self
    {
        return new self([...$this->locals, $name => $term], $this->properties, $this->facts);
    }

    public function withProperty(string $name, Term $term): self
    {
        return new self($this->locals, [...$this->properties, $name => $term], $this->facts);
    }

    /** @param array<string, bool> $facts */
    public function withFacts(array $facts): self
    {
        return $facts === [] ? $this : new self($this->locals, $this->properties, [...$this->facts, ...$facts]);
    }

    /** Whether every variable and property has the same expression in both. */
    public function equals(self $other): bool
    {
        return self::texts($this->properties) === self::texts($other->properties) && self::texts($this->locals) === self::texts($other->locals);
    }

    /**
     * @param array<string, Term> $terms
     * @return array<string, string>
     */
    private static function texts(array $terms): array
    {
        $texts = array_map(static fn (Term $term) => $term->text, $terms);
        ksort($texts);
        return $texts;
    }
}
