<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Value\Value;

/**
 * A LET definition without parameters or the argument of an operator, evaluated
 * on first use, as TLC's LazyValue: `v'` in the body of `Op(v)` is the next
 * value of what was passed. A function definition `f[x \in S] == e` becomes a
 * lazy function that may call itself.
 */
final class LetThunk
{
    public ?Value $value = null;
    /** The states the value was computed in; see Evaluator. */
    public int $stateNumber = -1;
    public int $nextNumber = -1;
    /** @var array<string, Value>|null the state the value was computed in, with -coverage */
    public ?array $state = null;
    /** @var array<string, Value>|null the next state the value was computed in, with -coverage */
    public ?array $next = null;

    /**
     * @param array<string, mixed> $locals
     * @param (\Closure(array<string, mixed>): Value)|null $code the compiled body, when the caller has it
     * @param bool $isSimple whether the body calls no recursive operator, so that evaluating it early cannot recurse forever
     */
    public function __construct(
        public readonly Expr|FunctionDef $body,
        public readonly Scope $scope,
        public array $locals,
        public ?\Closure $code = null,
        public readonly bool $isSimple = false,
        /** Evaluated anew, and counted, at each use: a LET of an action or initial predicate, with -coverage. */
        public readonly bool $isPerUse = false,
    ) {
    }
}
