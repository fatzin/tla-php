<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `[x \in S |-> e]`.
 */
final readonly class FunctionCtor implements Expr
{
    public function __construct(
        /** @var list<Bound> */
        public array $bounds,
        public Expr $body,
        public Span $span,
    ) {
    }
}
