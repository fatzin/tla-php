<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `RECURSIVE F(_)`.
 */
final readonly class RecursiveDecl implements Unit
{
    public function __construct(
        /** @var list<OpDecl> */
        public array $operators,
        public Span $span,
    ) {
    }
}
