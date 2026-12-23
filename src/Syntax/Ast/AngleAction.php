<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `<<A>>_v`.
 */
final readonly class AngleAction implements Expr
{
    public function __construct(
        public Expr $action,
        public Expr $subscript,
        public Span $span,
    ) {
    }
}
