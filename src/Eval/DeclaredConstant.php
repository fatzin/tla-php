<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

final readonly class DeclaredConstant implements Entry
{
    public function __construct(public string $name, public int $arity, public Scope $scope)
    {
    }
}
