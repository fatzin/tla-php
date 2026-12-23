<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** Something a scenario says must be true. */
final readonly class ScenarioProperty
{
    /** @param string $kind invariant, atEnd or eventually */
    public function __construct(public string $kind, public string $method, public ?string $after, public string $file, public int $line)
    {
    }

    public function getLabel(string $class): string
    {
        return match ($this->kind) {
            'atEnd' => "{$class}::{$this->method}() at the end",
            'eventually' => $this->after === null ? "eventually {$class}::{$this->method}()" : "{$class}::{$this->after}() leads to {$this->method}()",
            default => "{$class}::{$this->method}()",
        };
    }
}
