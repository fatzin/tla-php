<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `ASSUME e` or `ASSUME Name == e`.
 */
final readonly class Assume implements Unit
{
    public function __construct(
        public ?string $name,
        public Expr $body,
        public Span $span,
    ) {
    }
}
