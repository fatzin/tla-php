<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `{e : x \in S}`.
 */
final readonly class SetMap implements Expr
{
    public function __construct(
        public Expr $element,
        /** @var list<Bound> */
        public array $bounds,
        public Span $span,
    ) {
    }
}
