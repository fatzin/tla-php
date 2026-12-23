<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `{a, b, c}`.
 */
final readonly class SetEnum implements Expr
{
    public function __construct(
        /** @var list<Expr> */
        public array $elements,
        public Span $span,
    ) {
    }
}
