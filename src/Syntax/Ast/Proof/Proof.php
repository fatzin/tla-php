<?php

declare(strict_types=1);

namespace TlaPhp\Syntax\Ast\Proof;

use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Span;

/** The proof of a theorem or of a step: `OBVIOUS`, `OMITTED`, `BY ...` or a list of steps. */
final readonly class Proof implements Node
{
    public const string OBVIOUS = 'OBVIOUS';
    public const string OMITTED = 'OMITTED';
    public const string BY = 'BY';
    public const string STEPS = 'STEPS';

    /** @param list<Step> $steps */
    public function __construct(
        public string $kind,
        public ?Citations $citations,
        public array $steps,
        public Span $span,
    ) {
    }
}
