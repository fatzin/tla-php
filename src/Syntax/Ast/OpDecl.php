<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A declared or parameter operator name with its arity: `x` (0) or `F(_, _)` (2).
 */
final readonly class OpDecl implements Node
{
    public function __construct(
        public string $name,
        public int $arity,
        public Span $span,
    ) {
    }
}
