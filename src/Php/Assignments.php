<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Finds which variables and properties a piece of code may assign, through the methods it calls. */
final class Assignments
{
    /** Functions that change the array passed first. */
    public const array MUTATING = ['array_push', 'array_pop', 'array_shift', 'array_unshift'];

    /** @var array<string, true> */
    public array $locals = [];
    /** @var array<string, true> */
    public array $properties = [];
    /** @var array<string, true> */
    private array $visited = [];

    /** @param array<Node> $nodes */
    public function __construct(array $nodes, private readonly ClassInfo $class)
    {
        $this->scan($nodes, true);
    }

    /** @param array<Node> $nodes */
    private function scan(array $nodes, bool $withLocals): void
    {
        foreach ((new NodeFinder())->find($nodes, static fn () => true) as $node) {
            foreach (self::getTargets($node) as $target) {
                [$isProperty, $name] = self::getRoot($target) ?? [null, ''];
                if ($isProperty === true) {
                    $this->properties[$name] = true;
                } elseif ($isProperty === false && $withLocals) {
                    $this->locals[$name] = true;
                }
            }
            if (($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier) {
                $method = $this->class->getMethod($node->name->toString());
                if ($method !== null && !isset($this->visited[$method->name])) {
                    $this->visited[$method->name] = true;
                    $this->scan($method->node->stmts ?? [], false);
                }
            }
        }
    }

    /**
     * The expressions a node assigns.
     *
     * @return list<Expr>
     */
    public static function getTargets(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef,
            $node instanceof Expr\PreInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostInc, $node instanceof Expr\PostDec => [$node->var],
            $node instanceof Stmt\Unset_ => $node->vars,
            $node instanceof Stmt\Foreach_ => $node->keyVar === null ? [$node->valueVar] : [$node->keyVar, $node->valueVar],
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->toLowerString(), self::MUTATING, true)
                && ($node->args[0] ?? null) instanceof Node\Arg => [$node->args[0]->value],
            default => [],
        };
    }

    /**
     * The variable or property an assignment to `$x[..]` or `$this->x[..]` changes.
     *
     * @return array{bool, string}|null whether it is a property, and its name
     */
    public static function getRoot(Expr $target): ?array
    {
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            return [false, $target->name];
        }
        if ($target instanceof Expr\PropertyFetch && $target->var instanceof Expr\Variable && $target->var->name === 'this' && $target->name instanceof Node\Identifier) {
            return [true, $target->name->toString()];
        }
        return null;
    }
}
