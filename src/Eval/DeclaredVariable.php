<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

final readonly class DeclaredVariable implements Entry
{
    public function __construct(public string $name, public Scope $scope)
    {
    }
}
