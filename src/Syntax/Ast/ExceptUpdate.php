<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * One `!path = value` update. Each path element is a list of index
 * expressions (`![a, b]`) or a field name (`!.f`).
 */
final readonly class ExceptUpdate implements Node
{
    public function __construct(
        /** @var list<list<Expr>|string> */
        public array $path,
        public Expr $value,
        public Span $span,
    ) {
    }
}
