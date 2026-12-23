<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Span;

/**
 * One disjunct of the next-state relation, as TLC splits it: through `\/`,
 * through `\E` over a constant set, and into definitions called with constant
 * arguments. The label is what traces print: `<Name(args) line L, col C of module M>`.
 */
final readonly class Action
{
    /** @param array<string, mixed> $locals */
    public function __construct(
        public string $label,
        public Expr $expr,
        public Scope $scope,
        public array $locals,
        /** The enclosing definition, for TLCGet("action"). */
        public string $name,
        public Span $span,
    ) {
    }
}
