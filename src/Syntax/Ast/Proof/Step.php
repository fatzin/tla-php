<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\Unit;
use TlaPhp\Syntax\Span;

/** One step of a proof. */
final readonly class Step implements Node
{
    /**
     * @param string $kind ASSERT, SUFFICES, CASE, HAVE, TAKE, WITNESS, PICK, DEFINE, INSTANCE, USE, HIDE or QED
     * @param string|null $name such as `<2>3`; null for `<2>` and `<2>.`, whose fact is then always in use
     * @param list<Expr> $expressions the formula of CASE, HAVE and PICK, those of WITNESS
     * @param list<Bound> $bounds of TAKE and PICK
     * @param list<Unit> $definitions
     */
    public function __construct(
        public int $level,
        public ?string $name,
        public string $kind,
        public Span $span,
        public ?Sequent $sequent = null,
        public array $expressions = [],
        public array $bounds = [],
        public array $definitions = [],
        public ?Citations $citations = null,
        public ?Proof $proof = null,
    ) {
    }

    public function withProof(?Proof $proof): self
    {
        return new self($this->level, $this->name, $this->kind, $this->span, $this->sequent, $this->expressions, $this->bounds, $this->definitions, $this->citations, $proof);
    }
}
