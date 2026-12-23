<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Expr;

/** A state predicate or an action inside a temporal formula, evaluated once per state or step. */
final readonly class Predicate
{
    /** @param array<string, mixed> $locals */
    public function __construct(
        public Expr $expr,
        public Scope $scope,
        public array $locals,
        public bool $isAction,
        /** The position of a state predicate without which the action cannot be taken. */
        public ?int $guard = null,
    ) {
    }
}
