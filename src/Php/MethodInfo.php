<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;

final class MethodInfo
{
    /** @var list<ParameterInfo>|null read when first needed, so that a method nobody uses may have any types */
    private ?array $parameters = null;

    /**
     * @param array<string, array<int|string, Expr>> $attributes the arguments of TLA-PHP's attributes, by short name
     * @param \Closure(): list<ParameterInfo> $readParameters
     * @param \Closure(): ?Type $readReturnType null when it is not declared; Kind::Null for void
     */
    public function __construct(
        public readonly ClassInfo $class,
        public readonly string $name,
        public readonly ClassMethod $node,
        public readonly array $attributes,
        private readonly \Closure $readParameters,
        private readonly \Closure $readReturnType,
    ) {
    }

    /** @return list<ParameterInfo> */
    public function getParameters(): array
    {
        return $this->parameters ??= ($this->readParameters)();
    }

    public function getReturnType(): ?Type
    {
        return ($this->readReturnType)();
    }

    public function getLine(): int
    {
        return $this->node->name->getStartLine();
    }

    public function has(string $attribute): bool
    {
        return isset($this->attributes[$attribute]);
    }

    public function getLabel(): string
    {
        return "{$this->class->shortName}::{$this->name}()";
    }
}
