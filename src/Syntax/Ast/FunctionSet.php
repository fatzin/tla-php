<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `[S -> T]`.
 */
final readonly class FunctionSet implements Expr
{
    public function __construct(
        public Expr $domain,
        public Expr $range,
        public Span $span,
    ) {
    }
}
