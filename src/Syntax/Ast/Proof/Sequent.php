<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Span;

/** `ASSUME a, NEW x \in S PROVE g`, or a formula alone. */
final readonly class Sequent implements Node
{
    /** @param list<NewSymbol|Sequent> $assumptions */
    public function __construct(
        public array $assumptions,
        public Expr $goal,
        public Span $span,
    ) {
    }
}
