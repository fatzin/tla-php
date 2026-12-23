<?php

declare(strict_types=1);

namespace TlaPhp\Php;

final class Leaf extends Tree
{
    public function __construct(public readonly string $text)
    {
    }

    public function simplify(): Tree
    {
        return $this;
    }

    public function countUses(string $name): int
    {
        return Tla::countName($this->text, $name);
    }

    public function substitute(string $name, string $text): Tree
    {
        $lines = [];
        foreach (explode("\n", $this->text) as $line) {
            // The whole right side of `x' = name` needs no parentheses.
            $lines[] = preg_match('/^((?:\/\\\\ )?\w+\' = )(\w+)$/', $line, $match) === 1 && $match[2] === $name
                ? $match[1] . Tla::rightSide($text)
                : ($line === $name ? $text : Tla::replaceName($line, $name, Tla::wrap($text)));
        }
        return new self(implode("\n", $lines));
    }

    public function toInline(): string
    {
        return $this->text;
    }

    public function toText(string $indent = ''): string
    {
        return str_replace("\n", "\n{$indent}", $this->text);
    }
}
