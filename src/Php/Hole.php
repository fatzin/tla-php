<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** A point where a path goes on, with what its variables hold there. */
final class Hole extends Tree
{
    public ?Tree $target = null;

    public function __construct(public readonly Env $env, public readonly ?Term $result = null)
    {
    }

    private function getTarget(): Tree
    {
        return $this->target ?? throw new \LogicException('A path of the translation goes nowhere');
    }

    public function simplify(): Tree
    {
        return $this->getTarget()->simplify();
    }

    public function countUses(string $name): int
    {
        return $this->getTarget()->countUses($name);
    }

    public function substitute(string $name, string $text): Tree
    {
        return $this->getTarget()->substitute($name, $text);
    }

    public function toInline(): string
    {
        return $this->getTarget()->toInline();
    }

    public function toText(string $indent = ''): string
    {
        return $this->getTarget()->toText($indent);
    }
}
