<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Value\Value;

final class DefinedFunction implements Entry
{
    /** The function, when its definition is constant: see DefinedOperator. */
    public ?Value $constantValue = null;
    public ?int $level = null;

    public function __construct(public readonly FunctionDef $definition, public readonly Scope $scope)
    {
    }
}
