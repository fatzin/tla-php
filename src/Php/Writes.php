<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node;
use PhpParser\NodeFinder;

/** Where a method plainly changes a property of its own object. */
final class Writes
{
    /** Functions that change the array they are given first. */
    private const array CHANGING = ['array_push', 'array_pop', 'array_shift', 'array_unshift', 'array_splice', 'sort', 'rsort', 'usort', 'ksort', 'krsort', 'uksort', 'asort', 'arsort', 'uasort', 'shuffle'];

    /**
     * The line of the first change, in the method or in one of its own object that it calls, or null.
     *
     * @param \Closure(string): ?Node\Stmt\ClassMethod $find a method of the object by its name
     * @param array<string, true> $seen methods that were looked at
     */
    public static function find(Node\Stmt\ClassMethod $method, \Closure $find, array &$seen = []): ?int
    {
        $seen[$method->name->toLowerString()] = true;
        $written = (new NodeFinder())->findFirst($method->stmts ?? [], static fn (Node $node) => match (true) {
            $node instanceof Node\Expr\Assign, $node instanceof Node\Expr\AssignRef, $node instanceof Node\Expr\AssignOp,
            $node instanceof Node\Expr\PreInc, $node instanceof Node\Expr\PreDec, $node instanceof Node\Expr\PostInc, $node instanceof Node\Expr\PostDec => self::isOwn($node->var),
            $node instanceof Node\Stmt\Unset_ => array_filter($node->vars, self::isOwn(...)) !== [],
            $node instanceof Node\Expr\FuncCall => $node->name instanceof Node\Name && in_array($node->name->toLowerString(), self::CHANGING, true)
                && ($node->args[0] ?? null) instanceof Node\Arg && self::isOwn($node->args[0]->value),
            default => false,
        });
        if ($written !== null) {
            return $written->getStartLine();
        }
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Node\Expr\MethodCall::class) as $call) {
            if ($call->var instanceof Node\Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier && !isset($seen[$call->name->toLowerString()])) {
                $called = $find($call->name->toString());
                $line = $called === null ? null : self::find($called, $find, $seen);
                if ($line !== null) {
                    return $line;
                }
            }
        }
        return null;
    }

    /** Whether it is a property of `$this`, or something in one: `$this->rows[1]['name']`. */
    private static function isOwn(Node\Expr $target): bool
    {
        if ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null && self::isOwn($item->value)) {
                    return true;
                }
            }
            return false;
        }
        while ($target instanceof Node\Expr\ArrayDimFetch) {
            $target = $target->var;
        }
        return $target instanceof Node\Expr\PropertyFetch && $target->var instanceof Node\Expr\Variable && $target->var->name === 'this';
    }
}
