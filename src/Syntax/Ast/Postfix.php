<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A postfix operator: `'`, `^+`, `^*`, `^#`.
 */
final readonly class Postfix implements Expr
{
    public function __construct(
        public string $operator,
        public Expr $operand,
        public Span $span,
    ) {
    }
}
