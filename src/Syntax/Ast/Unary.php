<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A prefix operator: `~`, `-`, `[]`, `<>`, `ENABLED`, `UNCHANGED`, `SUBSET`, `UNION`, `DOMAIN`.
 */
final readonly class Unary implements Expr
{
    public function __construct(
        public string $operator,
        public Expr $operand,
        public Span $span,
    ) {
    }
}
