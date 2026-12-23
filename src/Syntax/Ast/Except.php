<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `[f EXCEPT ![a] = e, !.b = e2]`.
 */
final readonly class Except implements Expr
{
    public function __construct(
        public Expr $function,
        /** @var list<ExceptUpdate> */
        public array $updates,
        public Span $span,
    ) {
    }
}
