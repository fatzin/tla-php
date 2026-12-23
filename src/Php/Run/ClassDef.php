<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** A class with everything it inherits and uses, ready to be looked up. */
final class ClassDef
{
    /** @var array<string, FunctionDef> by lowercase name, inherited ones included */
    public array $methods = [];
    /** @var array<string, PropertyDef> instance and static, inherited ones included */
    public array $properties = [];
    /** @var array<string, PropertyDef> those of an object, by their keys in it and in the order PHP keeps them */
    public array $slots = [];
    /** @var array<string, PropertyDef> private properties of parents that a class below declares again, by their keys */
    public array $shadowed = [];
    /** @var array<string, array{Expr, ClassDef, Stmt\ClassConst}> */
    public array $constants = [];
    /** @var array<string, Expr|null> */
    public array $cases = [];
    /** @var array<string, true> every parent and interface, by lowercase name, the class itself included */
    public array $ancestors = [];
    /** @var list<string> the traits it uses, by full name, inherited ones included */
    public array $traits = [];

    public function __construct(
        public readonly string $name,
        public readonly string $shortName,
        public readonly string $file,
        public readonly Stmt\ClassLike $node,
        public readonly ?ClassDef $parent,
        /** Whether TLA-PHP wrote it to stand for a class of PHP or of a framework. */
        public readonly bool $isStub,
        public readonly bool $isStrict,
    ) {
    }

    public function isA(string $name): bool
    {
        return isset($this->ancestors[strtolower(ltrim($name, '\\'))]);
    }

    public function isAbstract(): bool
    {
        return !$this->node instanceof Stmt\Class_ || $this->node->isAbstract();
    }

    /** Whether it is an enum with this method of PHP: only one with values has from() and tryFrom(). */
    public function hasEnumMethod(string $name): bool
    {
        return $this->node instanceof Stmt\Enum_ && in_array(strtolower($name), $this->node->scalarType === null ? ['cases'] : ['cases', 'from', 'tryfrom'], true);
    }

    public function isEnum(): bool
    {
        return $this->node instanceof Stmt\Enum_;
    }

    public function getMethod(string $name): ?FunctionDef
    {
        return $this->methods[strtolower($name)] ?? null;
    }
}
