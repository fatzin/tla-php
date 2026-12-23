<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `@` inside an EXCEPT update.
 */
final readonly class At implements Expr
{
    public function __construct(
        public Span $span,
    ) {
    }
}
