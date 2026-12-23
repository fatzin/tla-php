<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Expr;

/** The expression a WITH clause puts in place of an instantiated module's constant or variable. */
final readonly class Substitution
{
    /** @param array<string, mixed> $locals */
    public function __construct(public Expr $expr, public Scope $scope, public array $locals)
    {
    }
}
