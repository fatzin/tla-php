<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Value\Value;

final class DefinedOperator implements Entry
{
    /**
     * The value of a definition without parameters whose level is constant:
     * TLC evaluates those once, before checking starts.
     */
    public ?Value $constantValue = null;
    /**
     * Results of calls with constant arguments, when the body is constant:
     * a PHP-side speedup that TLC does not need. Capped, see Evaluator.
     *
     * @var array<string, Value>
     */
    public array $results = [];
    /** @var (\Closure(array<string, mixed>): Value)|null the compiled body, given the parameters */
    public ?\Closure $code = null;
    /** The level of a definition without parameters, as SANY computes it. */
    public ?int $level = null;
    /** Whether a definition without parameters has one value in each state; see Evaluator::isStateFunction. */
    public ?bool $isStateFunction = null;
    /** That value, in the state with this number. */
    public ?Value $stateValue = null;
    public int $stateNumber = -1;
    /** Whether results of calls can be remembered: see Evaluator::callConstantOperator. */
    public ?bool $isMemoizable = null;

    public function __construct(public readonly OperatorDef $definition, public readonly Scope $scope)
    {
    }
}
