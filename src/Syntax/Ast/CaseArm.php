<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * One `p -> e` arm.
 */
final readonly class CaseArm implements Node
{
    public function __construct(
        public Expr $condition,
        public Expr $value,
        public Span $span,
    ) {
    }
}
