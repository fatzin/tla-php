<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `{x \in S : P}`.
 */
final readonly class SetFilter implements Expr
{
    public function __construct(
        public Bound $bound,
        public Expr $predicate,
        public Span $span,
    ) {
    }
}
