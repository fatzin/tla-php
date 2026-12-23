<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `CASE p -> a [] q -> b [] OTHER -> c`.
 */
final readonly class CaseExpr implements Expr
{
    public function __construct(
        /** @var list<CaseArm> */
        public array $arms,
        public ?Expr $other,
        public Span $span,
    ) {
    }
}
