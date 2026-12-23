<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `IF c THEN a ELSE b`.
 */
final readonly class IfThenElse implements Expr
{
    public function __construct(
        public Expr $condition,
        public Expr $then,
        public Expr $else,
        public Span $span,
    ) {
    }
}
