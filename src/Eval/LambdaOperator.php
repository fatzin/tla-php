<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\Value;

/** A LAMBDA, or an operator defined in a LET. Its locals may include itself, for recursion. */
final class LambdaOperator extends OperatorValue
{
    /**
     * @param list<OpDecl> $params
     * @param array<string, mixed> $locals
     */
    public function __construct(
        private readonly string $name,
        public readonly array $params,
        public readonly Expr $body,
        public readonly Scope $scope,
        public array $locals,
        /** With -coverage, where the body counts; null for the frame of each call. */
        public readonly ?CoverageFrame $frame = null,
    ) {
    }

    public function getArity(): int
    {
        return count($this->params);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function call(Evaluator $evaluator, array $args, Span $span): Value
    {
        return $evaluator->evaluateBody($this->name, $this->params, $args, $this->body, $this->scope, $this->locals, $span, $this->frame);
    }

    public function passedAt(Span $span, Coverage $coverage): self
    {
        return $this->frame !== null
            ? $this
            : new self($this->name, $this->params, $this->body, $this->scope, $this->locals, $coverage->enter($coverage->frame, Coverage::callKey($span), Coverage::key($this->body)));
    }
}
