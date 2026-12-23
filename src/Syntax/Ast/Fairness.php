<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `WF_v(A)` or `SF_v(A)`.
 */
final readonly class Fairness implements Expr
{
    public function __construct(
        public string $kind,
        public Expr $subscript,
        public Expr $action,
        public Span $span,
    ) {
    }
}
