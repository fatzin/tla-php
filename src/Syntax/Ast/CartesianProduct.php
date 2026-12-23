<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `A \X B \X C`.
 */
final readonly class CartesianProduct implements Expr
{
    public function __construct(
        /** @var list<Expr> */
        public array $sets,
        public Span $span,
    ) {
    }
}
