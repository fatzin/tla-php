<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `lbl :: e` or `lbl(p, q) :: e`. Labels name subexpressions for proofs; they do
 * not change the value.
 */
final readonly class Label implements Expr
{
    public function __construct(
        public string $name,
        /** @var list<string> */
        public array $params,
        public Expr $body,
        public Span $span,
    ) {
    }
}
