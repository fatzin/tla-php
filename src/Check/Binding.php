<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Eval\CoverageFrame;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\OpDecl;

/**
 * What is known, before any state is generated, of a name bound around an
 * action: that it stands for an expression (a LET definition or an argument),
 * which the generator then looks through, or for an operator.
 *
 * At run time the locals hold a LetThunk or an OperatorValue for it.
 */
final class Binding
{
    /** @param list<OpDecl>|null $params null for an expression */
    private function __construct(
        public readonly ?Expr $body,
        public readonly ?Scope $scope,
        /** @var array<string, self|true> the names bound around the body; true for a plain value */
        public array $env,
        public readonly ?array $params,
        public readonly string $name,
        public readonly ?Entry $entry,
        /** With -coverage, where the body counts; null for the frame of each call. */
        public readonly ?CoverageFrame $frame = null,
    ) {
    }

    /** @param array<string, self|true> $env */
    public static function expression(Expr $body, Scope $scope, array $env, ?CoverageFrame $frame = null): self
    {
        return new self($body, $scope, $env, null, '', null, $frame);
    }

    /**
     * An operator defined in a LET, or a LAMBDA.
     *
     * @param list<OpDecl> $params
     * @param array<string, self|true> $env
     */
    public static function operator(string $name, array $params, Expr $body, Scope $scope, array $env, ?CoverageFrame $frame = null): self
    {
        return new self($body, $scope, $env, $params, $name, null, $frame);
    }

    /** A named operator passed as an argument. */
    public static function entry(string $name, Entry $entry, ?CoverageFrame $frame = null): self
    {
        return new self(null, null, [], null, $name, $entry, $frame);
    }

    public function isExpression(): bool
    {
        return $this->body !== null && $this->params === null;
    }
}
