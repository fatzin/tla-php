<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/** A module written inside another one, which it can use through INSTANCE. */
final readonly class NestedModule implements Unit
{
    public function __construct(public Module $module, public Span $span)
    {
    }
}
