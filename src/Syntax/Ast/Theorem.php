<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Ast\Proof\Proof;
use TlaPhp\Syntax\Ast\Proof\Sequent;
use TlaPhp\Syntax\Span;

/**
 * `THEOREM e` or `THEOREM Name == e`.
 */
final readonly class Theorem implements Unit
{
    public function __construct(
        public ?string $name,
        /** The formula, or the goal of an ASSUME ... PROVE. */
        public Expr $body,
        public Span $span,
        /** Only when the module was read with its proofs; see Parser::parseModule. */
        public ?Sequent $sequent = null,
        public ?Proof $proof = null,
    ) {
    }
}
