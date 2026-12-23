<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `TRUE` or `FALSE`.
 */
final readonly class BoolLiteral implements Expr
{
    public function __construct(
        public bool $value,
        public Span $span,
    ) {
    }
}
