<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** A closure of the interpreted program, or a method or function made one with `(...)`. */
final class Lambda extends Obj
{
    /**
     * @param array<string, mixed> $bound the variables of `use`, or the whole scope of an arrow function
     * @param ClassDef|null $scope the class whose private members it sees
     */
    public function __construct(
        public readonly FunctionDef $function,
        public array $bound = [],
        public ?Obj $object = null,
        public ?ClassDef $scope = null,
        public ?string $static = null,
        /** A function of PHP itself, such as `strlen(...)`. */
        public readonly ?string $native = null,
        /** The closure whose method `__invoke` this is. */
        public readonly ?Lambda $invokes = null,
        /** The class, for a method that only `__call` or `__callStatic` answers for. Its name is that of the function. */
        public readonly ?ClassDef $magic = null,
    ) {
        parent::__construct('Closure');
    }

    /** Whether PHP shows no parameters of it. */
    public bool $isBare = false;

    public function getOwn(): self
    {
        return $this->invokes ?? $this;
    }

    /** Whether it stands for a function or a method that has a name. */
    public function isMade(): bool
    {
        return $this->native !== null || $this->invokes !== null || $this->magic !== null || !$this->function->node instanceof \PhpParser\Node\Expr;
    }
}
