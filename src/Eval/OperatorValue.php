<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Span;
use TlaPhp\Value\Value;

/** An operator passed as an argument: a LAMBDA, a defined operator or a built-in one. */
abstract class OperatorValue
{
    abstract public function getArity(): int;

    abstract public function getName(): string;

    /** @param list<Value|OperatorValue|LetThunk> $args */
    abstract public function call(Evaluator $evaluator, array $args, Span $span): Value;

    /** With -coverage: this operator passed as the argument at `$span`, which is where TLC counts its evaluations. */
    abstract public function passedAt(Span $span, Coverage $coverage): self;
}
