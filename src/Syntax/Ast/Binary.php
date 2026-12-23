<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * An infix operator.
 */
final readonly class Binary implements Expr
{
    public function __construct(
        public string $operator,
        public Expr $left,
        public Expr $right,
        public Span $span,
    ) {
    }
}
