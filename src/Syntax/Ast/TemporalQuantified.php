<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * `\AA` or `\EE`.
 */
final readonly class TemporalQuantified implements Expr
{
    public function __construct(
        public string $quantifier,
        /** @var list<string> */
        public array $names,
        public Expr $body,
        public Span $span,
    ) {
    }
}
