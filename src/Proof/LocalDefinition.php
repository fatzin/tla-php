<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionDef;

/** A definition made in a proof or in a LET. It is replaced by its body wherever it is used. */
final readonly class LocalDefinition
{
    /**
     * @param list<string> $params
     * @param array<string, Term|Operator|LocalDefinition> $names the names around it
     */
    public function __construct(
        public array $params,
        public Expr|FunctionDef $body,
        public Scope $scope,
        public array $names,
    ) {
    }
}
