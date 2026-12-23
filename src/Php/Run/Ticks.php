<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Puts a Tick after each statement that declare(ticks=N) counts, as PHP does when it compiles a file. */
final class Ticks
{
    /** What the last declare() said: 0 for no ticks. */
    private int $every = 0;
    /** Whether what comes before ends with an assignment, which PHP 8.6 does not count, nor a class or function after it. */
    private bool $isAssigned = false;

    /**
     * @param array<Stmt> $statements
     * @return array<Stmt>
     */
    public static function add(array $statements): array
    {
        return (new self())->list($statements, true)[0];
    }

    /**
     * @param array<Stmt> $statements
     * @param bool $isTop whether functions and classes in it exist before it runs
     * @param bool $isTicked whether what comes before ends with a tick
     * @return array{list<Stmt>, bool} with the ticks, and whether it ends with one: PHP never writes two in a row
     */
    private function list(array $statements, bool $isTop = false, bool $isTicked = false): array
    {
        $list = [];
        $isLabelled = false; // whether there is only a label after a tick
        foreach (array_merge(...array_map(self::split(...), array_values($statements))) as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                [$statement->stmts, $isTicked] = $this->list($statement->stmts, true, $isTicked);
                $list[] = $statement;
                continue;
            }
            if ($statement instanceof Stmt\Nop || $statement instanceof Stmt\Label || $statement instanceof Stmt\HaltCompiler) {
                $list[] = $statement;
                $isLabelled = $isLabelled || ($isTicked && $statement instanceof Stmt\Label);
                $isTicked = $isTicked && !$statement instanceof Stmt\Label;
                continue;
            }
            $isTicked = $this->enter($statement, $isTop, $isTicked);
            $list[] = $statement;
            if (PHP_VERSION_ID >= 80600 && $statement instanceof Stmt\Expression && ($statement->expr instanceof Expr\Assign || $statement->expr instanceof Expr\AssignRef)) {
                // PHP 8.6 does not count an assignment.
                $isTicked = false;
                $this->isAssigned = true;
                continue;
            }
            if ($isTop && ($this->isAssigned || $isLabelled) && ($statement instanceof Stmt\Function_ || $statement instanceof Stmt\ClassLike)) {
                continue;
            }
            $isLabelled = false;
            $this->isAssigned = $this->isAssigned && $statement instanceof Stmt\Block;
            if ($this->every > 0 && !$isTicked && !$statement instanceof Stmt\Block) {
                $list[] = new Tick($this->every, ['startLine' => $statement->getEndLine(), 'endLine' => $statement->getEndLine()]);
                $isTicked = true;
            }
        }
        return [$list, $isTicked];
    }

    /** Goes through what is in a statement, and says whether its code ends with a tick. */
    private function enter(Stmt $statement, bool $isTop, bool $isTicked): bool
    {
        switch (true) {
            case $statement instanceof Stmt\Declare_:
                $before = $this->every;
                foreach ($statement->declares as $item) {
                    if ($item->key->toLowerString() === 'ticks' && $item->value instanceof Node\Scalar) {
                        $this->every = $item->value instanceof Node\Scalar\Int_ || $item->value instanceof Node\Scalar\Float_ || $item->value instanceof Node\Scalar\String_ ? (int) $item->value->value : 0;
                    }
                }
                if ($statement->stmts !== null) {
                    [$statement->stmts, $isTicked] = $this->list($statement->stmts, false, $isTicked);
                    $this->every = $before;
                }
                return $isTicked;
            case $statement instanceof Stmt\Block:
                [$statement->stmts, $isTicked] = $this->list($statement->stmts, false, $isTicked);
                return $isTicked;
            case $statement instanceof Stmt\If_:
                $this->expressions($statement->cond);
                [$statement->stmts, $isTicked] = $this->list($statement->stmts);
                foreach ($statement->elseifs as $branch) {
                    $this->expressions($branch->cond);
                    [$branch->stmts, $isTicked] = $this->list($branch->stmts);
                }
                if ($statement->else !== null) {
                    [$statement->else->stmts, $isTicked] = $this->list($statement->else->stmts);
                }
                return $isTicked;
            case $statement instanceof Stmt\Switch_:
                $this->expressions($statement->cond);
                $isTicked = false;
                foreach ($statement->cases as $case) {
                    $case->cond === null || $this->expressions($case->cond);
                    [$case->stmts, $isTicked] = $this->list($case->stmts, false, $isTicked);
                }
                return $isTicked && ($statement->cond instanceof Expr\Variable || $statement->cond instanceof Node\Scalar);
            case $statement instanceof Stmt\TryCatch:
                [$statement->stmts, $isTicked] = $this->list($statement->stmts);
                foreach ($statement->catches as $catch) {
                    [$catch->stmts, $isTicked] = $this->list($catch->stmts);
                }
                if ($statement->finally !== null) {
                    [$statement->finally->stmts] = $this->list($statement->finally->stmts);
                    return false;
                }
                return $isTicked;
            case $statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse:
                return $isTicked;
            case $statement instanceof Stmt\Function_:
            case $statement instanceof Stmt\ClassLike:
                $isAssigned = $this->isAssigned;
                $this->expressions($statement);
                $this->isAssigned = $isAssigned;
                return $isTop && $isTicked;
            case $statement instanceof Stmt\Expression && $statement->expr instanceof Node\Scalar && !$statement->expr instanceof Node\Scalar\InterpolatedString:
                return $isTicked; // it does nothing
            default:
                // A loop: what runs it comes after its body.
                $this->expressions($statement);
                return false;
        }
    }

    /** Finds the lists of statements that are anywhere in a node. */
    private function expressions(Node $node): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->{$name};
            if ($name === 'stmts' && is_array($value) && !$node instanceof Stmt\ClassLike) {
                $node->{$name} = $this->list($value)[0];
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $one) {
                if ($one instanceof Node) {
                    $this->expressions($one);
                }
            }
        }
    }

    /**
     * PHP takes `echo 1, 2;` and the like for statements of their own.
     *
     * @return list<Stmt>
     */
    private static function split(Stmt $statement): array
    {
        $name = match (true) {
            $statement instanceof Stmt\Echo_ => 'exprs',
            $statement instanceof Stmt\Unset_, $statement instanceof Stmt\Global_, $statement instanceof Stmt\Static_ => 'vars',
            default => null,
        };
        if ($name === null || count($statement->{$name}) < 2) {
            return [$statement];
        }
        return array_map(static function (Node $one) use ($statement, $name): Stmt {
            $copy = clone $statement;
            $copy->{$name} = [$one];
            return $copy;
        }, array_values($statement->{$name}));
    }
}
