<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Span;

/** `NEW x \in S`, `NEW STATE P`, `NEW ACTION A`: a name about which nothing else is known. */
final readonly class NewSymbol implements Node
{
    public function __construct(
        /** CONSTANT, VARIABLE, STATE, ACTION or TEMPORAL */
        public string $kind,
        public OpDecl $symbol,
        public ?Expr $set,
        public Span $span,
    ) {
    }
}
