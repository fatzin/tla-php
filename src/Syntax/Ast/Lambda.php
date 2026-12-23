<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `LAMBDA x, y : e`.
 */
final readonly class Lambda implements Expr
{
    public function __construct(
        /** @var list<string> */
        public array $params,
        public Expr $body,
        public Span $span,
    ) {
    }
}
