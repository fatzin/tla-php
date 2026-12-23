<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `f[a]` or `f[a, b]`.
 */
final readonly class FunctionApply implements Expr
{
    public function __construct(
        public Expr $function,
        /** @var list<Expr> */
        public array $args,
        public Span $span,
    ) {
    }
}
