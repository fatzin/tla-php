<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `CONSTANTS a, F(_)`.
 */
final readonly class ConstantDecl implements Unit
{
    public function __construct(
        /** @var list<OpDecl> */
        public array $constants,
        public Span $span,
    ) {
    }
}
