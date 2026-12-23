<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `Op(a, b) == e`, or an infix, prefix or postfix operator definition.
 */
final readonly class OperatorDef implements Unit
{
    public function __construct(
        public string $name,
        /** @var list<OpDecl> */
        public array $params,
        public Expr $body,
        public bool $isLocal,
        public Span $span,
    ) {
    }
}
