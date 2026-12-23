<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `[a |-> 1, b |-> 2]`.
 */
final readonly class RecordCtor implements Expr
{
    public function __construct(
        /** @var array<string, Expr> */
        public array $fields,
        public Span $span,
    ) {
    }
}
