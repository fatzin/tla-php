<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `CHOOSE x \in S : P` or `CHOOSE x : P`.
 */
final readonly class Choose implements Expr
{
    public function __construct(
        public Bound $bound,
        public Expr $body,
        public Span $span,
    ) {
    }
}
