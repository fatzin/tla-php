<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `[a : S, b : T]`.
 */
final readonly class RecordSet implements Expr
{
    public function __construct(
        /** @var array<string, Expr> */
        public array $fields,
        public Span $span,
    ) {
    }
}
