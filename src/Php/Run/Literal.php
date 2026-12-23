<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Expr;

/** A part of an expression that was already evaluated. */
final class Literal extends Expr
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public readonly mixed $value, array $attributes)
    {
        parent::__construct($attributes);
    }

    /** @return list<string> */
    public function getSubNodeNames(): array
    {
        return [];
    }

    public function getType(): string
    {
        return 'Expr_Literal';
    }
}
