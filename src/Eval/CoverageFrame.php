<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

/**
 * Where evaluations are counted: the predicate being checked, or the body of
 * an operator called from it. The same body called from two places has two
 * frames, as TLC counts each call apart. A recursive call goes back to the
 * frame of the first one.
 */
final class CoverageFrame
{
    /** @var array<string, int> the counter of each expression, by Coverage::key */
    public array $slots = [];
    /** @var array<string, self> the frame of each call, by Coverage::callKey */
    public array $children = [];

    public function __construct(
        public readonly int $id,
        public readonly ?self $parent,
        /** Where the call is, or the name of the predicate. */
        public readonly string $call,
        /** The body of the operator called. */
        public readonly string $definition,
    ) {
    }

    public function root(): self
    {
        for ($frame = $this; $frame->parent !== null; $frame = $frame->parent);
        return $frame;
    }
}
