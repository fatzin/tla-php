<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

/** A position in a source file. Lines and columns start at 1. */
final readonly class Span implements \Stringable
{
    public function __construct(
        public string $file,
        public int $line,
        public int $column,
    ) {
    }

    public function __toString(): string
    {
        return "{$this->file}:{$this->line}:{$this->column}";
    }
}
