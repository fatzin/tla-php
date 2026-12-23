<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Unit;
use TlaPhp\Syntax\Span;

/** `USE` or `HIDE` between the units of a module. */
final readonly class UseUnit implements Unit
{
    public function __construct(public bool $isHide, public Citations $citations, public Span $span)
    {
    }
}
