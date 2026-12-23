<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `VARIABLES x, y`.
 */
final readonly class VariableDecl implements Unit
{
    public function __construct(
        /** @var list<string> */
        public array $names,
        public Span $span,
    ) {
    }
}
