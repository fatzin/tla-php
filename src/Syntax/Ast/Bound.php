<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * Bound names: `x, y \in S`, `<<x, y>> \in S`, or unbounded `x`.
 * `set` is null when unbounded.
 */
final readonly class Bound implements Node
{
    public function __construct(
        /** @var list<string> */
        public array $names,
        public bool $isTuple,
        public ?Expr $set,
        public Span $span,
    ) {
    }
}
