<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `LET defs IN e`.
 */
final readonly class LetIn implements Expr
{
    public function __construct(
        /** @var list<Unit> */
        public array $definitions,
        public Expr $body,
        public Span $span,
    ) {
    }
}
