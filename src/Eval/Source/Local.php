<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Eval\Entry;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\OpDecl;

/** What a name stands for while a piece of PHP is written. */
final class Local
{
    private function __construct(
        /** The value of a bound variable. */
        public readonly ?Piece $piece = null,
        /** PHP for something only known at run time: a value, a LetThunk, an operator or an instance. */
        public readonly ?string $slot = null,
        /** An expression to evaluate where the name is used, or the body of an operator. */
        public readonly ?Expr $expr = null,
        public readonly ?Scope $scope = null,
        /** @var array<string, self> the names around the expression */
        public readonly array $env = [],
        /** Whether the name was given its meaning in the next state. */
        public readonly bool $isNext = false,
        /** Tells apart the variables that keep its value, unset at the mark where the name is bound. */
        public readonly int $id = 0,
        /** @var list<OpDecl>|null of an operator */
        public readonly ?array $params = null,
        /** The name of an operator, for messages. */
        public readonly string $name = '',
        /** A definition or a built-in operator. */
        public readonly ?Entry $entry = null,
    ) {
    }

    public static function value(Piece $piece): self
    {
        return new self(piece: $piece);
    }

    public static function slot(string $code): self
    {
        return new self(slot: $code);
    }

    /** @param array<string, self> $env */
    public static function expression(Expr $expr, Scope $scope, array $env, bool $isNext, int $id): self
    {
        return new self(expr: $expr, scope: $scope, env: $env, isNext: $isNext, id: $id);
    }

    /**
     * @param list<OpDecl> $params
     * @param array<string, self> $env
     */
    public static function operator(string $name, array $params, Expr $body, Scope $scope, array $env, int $id): self
    {
        return new self(expr: $body, scope: $scope, env: $env, id: $id, params: $params, name: $name);
    }

    public static function entry(string $name, Entry $entry): self
    {
        return new self(name: $name, entry: $entry);
    }

    /** Whether it stands for an expression without parameters. */
    public function isExpression(): bool
    {
        return $this->expr !== null && $this->params === null;
    }
}
