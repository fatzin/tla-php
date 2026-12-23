<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `INSTANCE M WITH a <- e`, or `N(p) == INSTANCE M ...` when `name` is set.
 */
final readonly class Instance implements Unit
{
    public function __construct(
        public string $module,
        /** @var array<string, Expr> */
        public array $substitutions,
        public bool $isLocal,
        public ?string $name,
        /** @var list<OpDecl> */
        public array $params,
        public Span $span,
    ) {
    }
}
