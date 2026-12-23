<?php

declare(strict_types=1);

namespace TlaPhp\Php;

final class Branch extends Tree
{
    public function __construct(public readonly string $condition, public readonly Tree $then, public readonly Tree $else)
    {
    }

    public function simplify(): Tree
    {
        return new self($this->condition, $this->then->simplify(), $this->else->simplify());
    }

    public function countUses(string $name): int
    {
        return Tla::countName($this->condition, $name) + $this->then->countUses($name) + $this->else->countUses($name);
    }

    public function substitute(string $name, string $text): Tree
    {
        return new self(
            $this->condition === $name ? $text : Tla::replaceName($this->condition, $name, Tla::wrap($text)),
            $this->then->substitute($name, $text),
            $this->else->substitute($name, $text),
        );
    }

    public function toInline(): string
    {
        return "IF {$this->condition} THEN {$this->then->toInline()} ELSE {$this->else->toInline()}";
    }

    public function toText(string $indent = ''): string
    {
        $line = $this->toInline();
        if (strlen($line) <= 60 && !str_contains($line, "\n")) {
            return $line;
        }
        $else = $this->else instanceof self ? $this->else->toText($indent) : $this->else->toText("{$indent}     ");
        return "IF {$this->condition}\n{$indent}THEN {$this->then->toText("{$indent}     ")}\n{$indent}ELSE {$else}";
    }
}
