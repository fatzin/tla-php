<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A name, with arguments when it is an operator applied with parentheses.
 * Built-in sets `BOOLEAN` and `STRING` are names too. `prefix` holds instance
 * segments of `M!N!Op`, outermost first.
 */
final readonly class OpApply implements Expr
{
    public function __construct(
        public string $name,
        /** @var list<Expr> */
        public array $args,
        /** @var list<OpApply> */
        public array $prefix,
        public Span $span,
    ) {
    }
}
