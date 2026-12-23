<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast;

use TlaPhp\Syntax\Span;

/**
 * A parsed module.
 */
final readonly class Module implements Node
{
    public function __construct(
        public string $name,
        /** @var list<string> */
        public array $extends,
        /** @var list<Unit> */
        public array $units,
        public Span $span,
        /** Whether it comes with TLA-PHP, which may have some of its operators in PHP. */
        public bool $isBundled = false,
    ) {
    }

    public function asBundled(): self
    {
        return new self($this->name, $this->extends, $this->units, $this->span, true);
    }
}
