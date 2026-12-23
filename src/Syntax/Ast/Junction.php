<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A bulleted list of `/\` or `\/` items, aligned in one column.
 */
final readonly class Junction implements Expr
{
    public function __construct(
        public string $operator,
        /** @var list<Expr> */
        public array $items,
        public Span $span,
    ) {
    }
}
