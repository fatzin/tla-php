<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/** An operator given as an argument, or a new one of a theorem, which gives a term for the terms it is applied to. */
final readonly class Operator
{
    /** @param \Closure(list<Term>): Term $call */
    public function __construct(public int $arity, public \Closure $call)
    {
    }
}
