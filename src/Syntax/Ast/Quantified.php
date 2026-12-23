<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `\A` or `\E`, bounded or not.
 */
final readonly class Quantified implements Expr
{
    public function __construct(
        public string $quantifier,
        /** @var list<Bound> */
        public array $bounds,
        public Expr $body,
        public Span $span,
    ) {
    }
}
