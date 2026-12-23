<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A number. `value` holds its decimal digits.
 */
final readonly class NumberLiteral implements Expr
{
    public function __construct(
        public string $value,
        public bool $isReal,
        public Span $span,
    ) {
    }
}
