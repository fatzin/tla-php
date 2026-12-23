<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A string literal, unescaped.
 */
final readonly class StringLiteral implements Expr
{
    public function __construct(
        public string $value,
        public Span $span,
    ) {
    }
}
