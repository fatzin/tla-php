<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\NodeFinder;

/** A function, method or closure as written. */
final readonly class FunctionDef
{
    public bool $takesReferences;
    /** Whether it stands for one of PHP or of a framework. */
    public bool $isStub;
    private int $line;

    /** @param array<Node\Param> $params */
    public function __construct(
        public string $name,
        public Node $node,
        public array $params,
        public ?Node $returnType,
        /** @var array<Node\Stmt>|null null for an abstract method */
        public ?array $body,
        public string $file,
        public bool $isStrict,
        public bool $isGenerator,
        public bool $byRef = false,
        public ?ClassDef $class = null,
        public bool $isStatic = false,
        public string $visibility = 'public',
        /** Whether the class that uses its trait made it final. */
        public bool $isFinal = false,
    ) {
        $takesReferences = false;
        foreach ($params as $param) {
            $takesReferences = $takesReferences || $param->byRef;
        }
        $this->takesReferences = $takesReferences;
        $this->isStub = str_starts_with($file, Program::getStubDirectory());
        $this->line = $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_ ? $node->name->getStartLine() : $node->getStartLine();
    }

    /**
     * The number of the parameter that takes an argument by reference, or null when it takes a copy.
     *
     * @param int|string $key the position or the name of the argument
     */
    public function findReference(int|string $key): ?int
    {
        foreach ($this->params as $index => $param) {
            if ($param->variadic || $index === $key || ($param->var instanceof Node\Expr\Variable && $param->var->name === $key)) {
                return $param->byRef ? $index : null;
            }
        }
        return null;
    }

    public function getLabel(): string
    {
        return $this->class === null ? "{$this->name}()" : "{$this->class->shortName}::{$this->name}()";
    }

    /** What `__METHOD__` says in it: the trait and the name it was written with. */
    public function getMethodName(): string
    {
        return $this->class === null || $this->name === '' || $this->name[0] === '{' ? $this->name : ($this->node->getAttribute('trait') ?? $this->class->name) . "::{$this->getWrittenName()}";
    }

    /** Its name, whatever a class that uses its trait calls it. */
    public function getWrittenName(): string
    {
        return $this->node instanceof Node\Stmt\ClassMethod ? $this->node->name->toString() : $this->name;
    }

    public function getLine(): int
    {
        return $this->line;
    }

    /** Whether a hook uses the value of its own property, `$this->name`. */
    public function readsOwnProperty(string $property): bool
    {
        $known = $this->node->getAttribute('readsOwnProperty');
        if ($known === null) {
            $known = self::reads($this->body ?? [], $property);
            $this->node->setAttribute('readsOwnProperty', $known);
        }
        return $known;
    }

    /**
     * PHP does not look into the functions and classes that are written inside of it.
     *
     * @param Node|array<mixed> $in
     */
    private static function reads(Node|array $in, string $property): bool
    {
        if ($in instanceof Node\FunctionLike || $in instanceof Node\Stmt\ClassLike) {
            return false;
        }
        if (($in instanceof Node\Expr\PropertyFetch || $in instanceof Node\Expr\NullsafePropertyFetch) && $in->var instanceof Node\Expr\Variable && $in->var->name === 'this' && $in->name instanceof Node\Identifier && $in->name->toString() === $property) {
            return true;
        }
        foreach ($in instanceof Node ? $in->getSubNodeNames() : array_keys($in) as $key) {
            $part = $in instanceof Node ? $in->$key : $in[$key];
            if (($part instanceof Node || is_array($part)) && self::reads($part, $property)) {
                return true;
            }
        }
        return false;
    }

    public function usesThis(): bool
    {
        $known = $this->node->getAttribute('usesThis');
        if ($known === null) {
            $known = (new NodeFinder())->findFirst($this->node instanceof Node\Expr\ArrowFunction ? [$this->node->expr] : $this->body ?? [], static fn (Node $node) => $node instanceof Node\Expr\Variable && $node->name === 'this') !== null;
            $this->node->setAttribute('usesThis', $known);
        }
        return $known;
    }

    /** Whether it asks for its arguments with a function such as func_get_args(), so it may take more than it declares, and see which were left out. */
    public function readsAllArguments(): bool
    {
        $known = $this->node->getAttribute('readsAllArguments');
        if ($known === null) {
            $known = (new NodeFinder())->findFirst($this->body ?? [], static fn (Node $node) => $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->toLowerString(), ['func_get_args', 'func_get_arg', 'func_num_args'], true)) !== null;
            $this->node->setAttribute('readsAllArguments', $known);
        }
        return $known;
    }
}
