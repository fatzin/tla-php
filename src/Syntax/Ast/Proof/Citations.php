<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Span;

/** What `BY`, `USE` and `HIDE` name: facts, and the definitions after DEF. */
final readonly class Citations implements Node
{
    public function __construct(
        /** @var list<Expr|StepName> */
        public array $facts,
        /** @var list<string> modules whose facts are cited: `MODULE M` */
        public array $factModules,
        /** @var list<string> as written: `Inv`, `I!Next`, `\prec` */
        public array $definitions,
        /** @var list<string> */
        public array $definitionModules,
        public Span $span,
    ) {
    }
}
