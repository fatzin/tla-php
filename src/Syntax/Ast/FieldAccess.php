<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `r.a`.
 */
final readonly class FieldAccess implements Expr
{
    public function __construct(
        public Expr $record,
        public string $field,
        public Span $span,
    ) {
    }
}
