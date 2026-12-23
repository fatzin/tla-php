<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Span;

/** `<2>3` as a fact. */
final readonly class StepName implements Node
{
    public function __construct(public string $name, public Span $span)
    {
    }
}
