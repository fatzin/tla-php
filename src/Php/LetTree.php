<?php

declare(strict_types=1);

namespace TlaPhp\Php;

final class LetTree extends Tree
{
    /** Definitions longer than this stay definitions even when used once. */
    private const int INLINE_LENGTH = 60;

    /** @param list<string> $parameters */
    public function __construct(
        public readonly string $name,
        public readonly array $parameters,
        public readonly Tree $value,
        public readonly Tree $body,
        public readonly bool $isRecursive = false,
    ) {
    }

    public function simplify(): Tree
    {
        $value = $this->value->simplify();
        $body = $this->body->simplify();
        if ($this->parameters === [] && !$this->isRecursive) {
            $uses = $body->countUses($this->name);
            if ($uses === 0) {
                return $body;
            }
            if ($value instanceof Leaf && !str_contains($value->text, "\n") && ($uses === 1 && strlen($value->text) <= self::INLINE_LENGTH || Tla::isAtom($value->text))) {
                return $body->substitute($this->name, $value->text);
            }
        }
        return new self($this->name, $this->parameters, $value, $body, $this->isRecursive);
    }

    public function countUses(string $name): int
    {
        return $this->value->countUses($name) * ($this->parameters === [] ? 1 : 2) + $this->body->countUses($name);
    }

    public function substitute(string $name, string $text): Tree
    {
        return new self($this->name, $this->parameters, $this->value->substitute($name, $text), $this->body->substitute($name, $text), $this->isRecursive);
    }

    private function getHead(): string
    {
        return $this->name . ($this->parameters === [] ? '' : '(' . implode(', ', $this->parameters) . ')');
    }

    private function getDeclaration(): ?string
    {
        return $this->isRecursive ? "RECURSIVE {$this->name}(" . implode(', ', array_fill(0, count($this->parameters), '_')) . ')' : null;
    }

    public function toInline(): string
    {
        $declaration = $this->getDeclaration();
        return 'LET ' . ($declaration === null ? '' : "{$declaration} ") . "{$this->getHead()} == {$this->value->toInline()} IN {$this->body->toInline()}";
    }

    public function toText(string $indent = ''): string
    {
        $inner = "{$indent}    ";
        $lines = [];
        for ($tree = $this; $tree instanceof self; $tree = $tree->body) {
            $declaration = $tree->getDeclaration();
            if ($declaration !== null) {
                $lines[] = $declaration;
            }
            $value = $tree->value->toText("{$inner}    ");
            $lines[] = $tree->getHead() . (str_contains($value, "\n") ? " ==\n{$inner}    {$value}" : " == {$value}");
        }
        return 'LET ' . implode("\n{$inner}", $lines) . "\n{$indent}IN  {$tree->toText($inner)}";
    }
}
