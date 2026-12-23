<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/**
 * Decides whether a `foreach` over a map gives the same result in any order of
 * the keys. The model does not keep that order, so other loops are refused.
 *
 * Allowed: sums (`$total += ...`, `$count++`), a flag set to one constant,
 * writes to `$map[$key]` of the loop's own key, and leaving the loop from
 * several places as long as they all leave in the same way.
 */
final class MapLoop
{
    private const string ADVICE = '; the order of the keys would matter, and the model does not keep it';

    /** @var list<Node> */
    private readonly array $nodes;
    private readonly ?string $key;

    private function __construct(private readonly Stmt\Foreach_ $loop, private readonly Assignments $assigned)
    {
        $this->nodes = (new NodeFinder())->find($loop->stmts, static fn () => true);
        $this->key = $loop->keyVar instanceof Expr\Variable && is_string($loop->keyVar->name) ? $loop->keyVar->name : null;
    }

    /**
     * Why the loop depends on the order, or null when it does not.
     *
     * @param list<string> $locals variables that hold a value before the loop
     * @param \Closure(bool, string): bool $isMap whether a property (true) or variable is a map
     */
    public static function check(Stmt\Foreach_ $loop, Assignments $assigned, array $locals, \Closure $isMap): ?string
    {
        return (new self($loop, $assigned))->find($locals, $isMap);
    }

    /**
     * @param list<string> $locals
     * @param \Closure(bool, string): bool $isMap
     */
    private function find(array $locals, \Closure $isMap): ?string
    {
        $carried = array_map(static fn (string $name) => [true, $name], array_keys($this->assigned->properties));
        foreach (array_intersect(array_keys($this->assigned->locals), $locals) as $name) {
            $carried[] = [false, $name];
        }
        $loopVariables = array_filter([$this->key, $this->loop->valueVar instanceof Expr\Variable ? $this->loop->valueVar->name : null], is_string(...));
        $flags = [];
        foreach ($carried as [$isProperty, $name]) {
            if (!$isProperty && in_array($name, $loopVariables, true)) {
                continue;
            }
            $label = ($isProperty ? '$this->' : '$') . $name;
            $kind = $this->classify($isProperty, $name, $isMap($isProperty, $name));
            if ($kind === null) {
                return "this loop over a map uses {$label} in a way that depends on the order" . self::ADVICE;
            }
            if ($kind === 'flag') {
                $flags[] = $label;
            }
        }
        foreach ($this->nodes as $node) {
            if ($carried !== [] && ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $this->assigned->properties !== []) {
                return 'this loop over a map changes properties and calls methods that may see them half changed' . self::ADVICE;
            }
        }
        return $this->checkExits(array_diff_key(
            array_combine(array_map(static fn (array $entry) => ($entry[0] ? '$this->' : '$') . $entry[1], $carried), $carried),
            array_flip(array_map(static fn (string $name) => "\${$name}", $loopVariables)),
        ), $flags);
    }

    /** How the loop uses a variable that lives longer than one iteration, or null when the order matters. */
    private function classify(bool $isProperty, string $name, bool $isMap): ?string
    {
        $uses = 0;
        $sums = 0;
        $flags = [];
        $own = 0;
        foreach ($this->nodes as $node) {
            if ($this->isRoot($node, $isProperty, $name)) {
                $uses++;
            }
            if (($node instanceof Expr\AssignOp\Plus || $node instanceof Expr\AssignOp\Minus || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec
                || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec) && $this->isRoot($node->var, $isProperty, $name)) {
                $sums++;
            }
            if ($node instanceof Expr\Assign && $this->isRoot($node->var, $isProperty, $name)
                && ($node->expr instanceof Expr\ConstFetch || $node->expr instanceof Expr\ClassConstFetch || $node->expr instanceof Node\Scalar)) {
                $flags[] = (new Standard())->prettyPrintExpr($node->expr);
            }
            if ($node instanceof Expr\ArrayDimFetch && $this->isRoot($node->var, $isProperty, $name)
                && $this->key !== null && $node->dim instanceof Expr\Variable && $node->dim->name === $this->key) {
                $own++;
            }
        }
        return match (true) {
            $uses === $sums => 'sum',
            $uses === count($flags) && count(array_unique($flags)) === 1 => 'flag',
            $isMap && $uses === $own && !isset($this->assignedInside()[$this->key]) => 'own',
            default => null,
        };
    }

    /** @return array<string, true> variables the body itself assigns, the loop's own aside */
    private function assignedInside(): array
    {
        $names = [];
        foreach ($this->nodes as $node) {
            foreach (Assignments::getTargets($node) as $target) {
                $root = Assignments::getRoot($target);
                if ($root !== null && !$root[0]) {
                    $names[$root[1]] = true;
                }
            }
        }
        return $names;
    }

    private function isRoot(Node $node, bool $isProperty, string $name): bool
    {
        return $isProperty
            ? $node instanceof Expr\PropertyFetch && $node->name instanceof Node\Identifier && $node->name->toString() === $name
            : $node instanceof Expr\Variable && $node->name === $name;
    }

    /**
     * @param array<string, array{bool, string}> $carried
     * @param list<string> $flags
     */
    private function checkExits(array $carried, array $flags): ?string
    {
        $exits = [];
        $breaks = false;
        foreach ($this->findExits($this->loop->stmts, 0) as [$node, $siblings]) {
            if ($node instanceof Stmt\Break_) {
                // `$found = true; break;`: what is set just before is part of how the loop is left.
                $breaks = true;
                $exits[(new Standard())->prettyPrint($siblings)] = true;
                foreach ($carried as $label => $entry) {
                    if (!in_array($label, $flags, true) || !$this->isOnlyAssignedBeforeBreaks($entry)) {
                        return "this loop over a map stops with `break` after changing {$label}" . self::ADVICE;
                    }
                }
            } elseif ($node instanceof Stmt\Return_) {
                $exits[(new Standard())->prettyPrint([$node])] = true;
                $names = (new NodeFinder())->find($node->expr === null ? [] : [$node->expr], fn (Node $inner) => $inner instanceof Expr\Variable && $inner->name !== 'this'
                    && (isset($this->assigned->locals[$inner->name]) || $this->isLoopVariable($inner)));
                if ($names !== []) {
                    return 'this loop over a map returns a value that depends on the key it stops at' . self::ADVICE;
                }
            } elseif ($node instanceof Expr\Throw_) {
                $class = $node->expr instanceof Expr\New_ && $node->expr->class instanceof Node\Name ? $node->expr->class->toString() : 'another exception';
                $exits["throw {$class}"] = true;
            }
        }
        if (count($exits) > 1) {
            return 'this loop over a map is left in different ways' . self::ADVICE;
        }
        if ($exits !== [] && !$breaks) {
            foreach ($carried as $label => [$isProperty]) {
                if ($isProperty) {
                    return "this loop over a map may stop after changing {$label} for some keys only" . self::ADVICE;
                }
            }
        }
        return null;
    }

    private function isLoopVariable(Expr\Variable $variable): bool
    {
        return $variable->name === $this->key || ($this->loop->valueVar instanceof Expr\Variable && $variable->name === $this->loop->valueVar->name);
    }

    /** @param array{bool, string} $entry */
    private function isOnlyAssignedBeforeBreaks(array $entry): bool
    {
        $before = 0;
        foreach ($this->findExits($this->loop->stmts, 0) as [$node, $siblings]) {
            if ($node instanceof Stmt\Break_) {
                foreach ($siblings as $sibling) {
                    if ($sibling instanceof Stmt\Expression && $sibling->expr instanceof Expr\Assign && $this->isRoot($sibling->expr->var, ...$entry)) {
                        $before++;
                    }
                }
            }
        }
        $all = array_filter($this->nodes, fn (Node $node) => $node instanceof Expr\Assign && $this->isRoot($node->var, ...$entry));
        return count($all) === $before;
    }

    /**
     * Breaks of this loop, returns and throws, each with the statements around it.
     *
     * @param array<Node> $nodes
     * @return \Generator<array{Node, list<Node>}>
     */
    private function findExits(array $nodes, int $depth): \Generator
    {
        foreach ($nodes as $node) {
            if (($node instanceof Stmt\Break_ && $depth === 0) || $node instanceof Stmt\Return_ || $node instanceof Expr\Throw_) {
                yield [$node, array_values($nodes)];
                continue;
            }
            $inner = $node instanceof Stmt\Foreach_ || $node instanceof Stmt\For_ || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_ ? $depth + 1 : $depth;
            foreach ($node->getSubNodeNames() as $name) {
                $children = $node->{$name};
                $children = array_values(array_filter(is_array($children) ? $children : [$children], static fn (mixed $child) => $child instanceof Node));
                yield from $this->findExits($children, $inner);
            }
        }
    }
}
