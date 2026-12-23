<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `f[x \in S] == e`.
 */
final readonly class FunctionDef implements Unit
{
    public function __construct(
        public string $name,
        /** @var list<Bound> */
        public array $bounds,
        public Expr $body,
        public bool $isLocal,
        public Span $span,
    ) {
    }
}
