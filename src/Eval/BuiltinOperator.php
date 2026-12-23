<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Value\Value;

/**
 * An operator implemented in PHP, such as `+` or `Len`.
 *
 * The implementation receives evaluated arguments. Positions listed in
 * `operatorParams` receive an OperatorValue instead, as `Test` in `SelectSeq(s, Test)`.
 */
final readonly class BuiltinOperator implements Entry
{
    /**
     * @param \Closure(Evaluator, list<Value|OperatorValue>): Value $implementation
     * @param list<int> $operatorParams
     */
    public function __construct(
        public string $name,
        public int $arity,
        public \Closure $implementation,
        public array $operatorParams = [],
    ) {
    }
}
