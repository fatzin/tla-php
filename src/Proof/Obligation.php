<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Syntax\Span;

/** Something that must be true for a proof to be right. */
final readonly class Obligation
{
    /**
     * @param string $name of the theorem and the step, as `Safety <1>2`
     * @param list<Fact> $facts
     * @param Term|null $goal null when nothing is to be proved: see $problem
     * @param string|null $problem why it cannot be checked: the proof is missing or OMITTED, or uses something not supported
     */
    public function __construct(
        public string $name,
        public Span $span,
        public array $facts,
        public ?Term $goal,
        public ?string $problem = null,
        public bool $isOmitted = false,
        /** Whether the proof asks for temporal logic (PTL). */
        public bool $isTemporal = false,
        public bool $expandsEnabled = false,
    ) {
    }
}
