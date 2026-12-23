<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\BuiltinOperator;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DeclaredVariable;
use TlaPhp\Eval\DefinedFunction;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Eval\Levels;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;

/** What Writer asks about definitions before it writes them in place of a call. */
final class Analysis
{
    /** @var \WeakMap<object, int> */
    private \WeakMap $sizes;
    /** @var \WeakMap<Entry, bool> */
    private \WeakMap $primed;
    /** @var \WeakMap<Entry, true> definitions reached while finding out whether one has primes */
    private \WeakMap $visiting;
    /** @var \WeakMap<Entry, array<int, bool>> */
    private \WeakMap $forced;
    /** See hasEffects and hasFunctions. */
    private ?bool $hasEffects = null;
    private bool $hasFunctions = true;

    public function __construct(private readonly Evaluator $evaluator)
    {
        $this->sizes = new \WeakMap();
        $this->primed = new \WeakMap();
        $this->visiting = new \WeakMap();
        $this->forced = new \WeakMap();
    }

    /** How many expressions an expression is made of. */
    public function sizeOf(object $node): int
    {
        if (!isset($this->sizes[$node])) {
            $size = $node instanceof Expr ? 1 : 0;
            foreach (get_object_vars($node) as $child) {
                $size += $this->sizeOfChild($child);
            }
            $this->sizes[$node] = $size;
        }
        return $this->sizes[$node];
    }

    private function sizeOfChild(mixed $child): int
    {
        if (is_object($child)) {
            return $child instanceof Span ? 0 : $this->sizeOf($child);
        }
        return is_array($child) ? array_sum(array_map($this->sizeOfChild(...), $child)) : 0;
    }

    /** Whether some module of the model defines a function by name, which may be recursive. */
    public function hasFunctions(Scope $scope): bool
    {
        $this->findOut($scope);
        return $this->hasFunctions;
    }

    /** Whether some module of the model calls an operator that does something, or gives another value each time. */
    public function hasEffects(Scope $scope): bool
    {
        $this->findOut($scope);
        return $this->hasEffects;
    }

    private function findOut(Scope $scope): void
    {
        if ($this->hasEffects !== null) {
            return;
        }
        $this->hasEffects = $this->hasFunctions = true;
        for ($root = $scope; $root->model === null && ($root->extender ?? $root->parent) !== null; $root = $root->extender ?? $root->parent);
        if ($root->model !== null) {
            $modules = $root->model->getLoader()->getModules();
            $names = [];
            foreach ($modules as $module) {
                $names += $this->evaluator->getNames($module);
            }
            $this->hasEffects = array_intersect_key($names, array_flip(array_diff([...Levels::IMPURE, 'AssertEq'], ['TLCEval']))) !== [];
            $this->hasFunctions = self::definesFunctions($modules);
        }
    }

    private static function definesFunctions(mixed $node): bool
    {
        if ($node instanceof FunctionDef) {
            return true;
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            if ((is_array($child) || (is_object($child) && !$child instanceof Span)) && self::definesFunctions($child)) {
                return true;
            }
        }
        return false;
    }

    /** Whether a definition may evaluate something in the next state, one of its arguments for example. */
    public function hasPrimes(Entry $entry): bool
    {
        if ($entry instanceof BuiltinOperator || $entry instanceof DeclaredVariable) {
            return false;
        }
        if (!$entry instanceof DefinedOperator && !$entry instanceof DefinedFunction) {
            return true;
        }
        if (isset($this->primed[$entry])) {
            return $this->primed[$entry];
        }
        if (isset($this->visiting[$entry])) {
            // What it does is being found out.
            return false;
        }
        $isFirst = count($this->visiting) === 0;
        $this->visiting[$entry] = true;
        $bound = [];
        foreach ($entry instanceof DefinedOperator ? $entry->definition->params : [] as $param) {
            $bound[$param->name] = true;
        }
        $isPrimed = $this->findsPrimes($entry->definition, $entry->scope, $bound);
        if ($isPrimed) {
            $this->primed[$entry] = true;
        }
        if ($isFirst) {
            if (!$isPrimed) {
                // Nor does any that it calls.
                foreach ($this->visiting as $other => $_) {
                    $this->primed[$other] = false;
                }
            }
            $this->visiting = new \WeakMap();
        }
        return $isPrimed;
    }

    /**
     * Whether evaluating an expression may look at the next state.
     *
     * @param array<string, mixed> $bound names bound around it, of which nothing is said
     */
    public function findsPrimes(mixed $node, Scope $scope, array $bound): bool
    {
        if (($node instanceof Postfix && $node->operator === "'") || $node instanceof BoxAction || $node instanceof AngleAction
            || $node instanceof Fairness || $node instanceof TemporalQuantified
            || ($node instanceof Unary && in_array($node->operator, ['UNCHANGED', 'ENABLED', '[]', '<>'], true))
            || ($node instanceof Binary && $node->operator === '\cdot')) {
            return true;
        }
        if ($node instanceof LetIn) {
            foreach ($node->definitions as $definition) {
                if (isset($definition->name)) {
                    $bound[$definition->name] = true;
                }
                foreach ($definition->operators ?? [] as $operator) {
                    $bound[$operator->name] = true;
                }
            }
        }
        if ($node instanceof OpApply) {
            if ($node->prefix !== []) {
                foreach ($node->prefix as $segment) {
                    if ($segment->args !== [] || isset($bound[$segment->name])) {
                        return true;
                    }
                }
            }
            if ($node->prefix !== [] || !isset($bound[$node->name])) {
                try {
                    $entry = $this->evaluator->resolve($node, $scope, [])[1];
                    if ($entry instanceof DeclaredConstant ? $entry->arity > 0 : $this->hasPrimes($entry)) {
                        return true;
                    }
                } catch (TlaEvaluationError|TlaUnsupportedError) {
                    // A name bound inside the expression by something other than a LET, or an error for later.
                }
            }
        } elseif (($node instanceof Binary || $node instanceof Unary) && isset($scope->entries[$node->operator]) && $this->hasPrimes($scope->entries[$node->operator])) {
            return true;
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            if ((is_array($child) || (is_object($child) && !$child instanceof Span)) && $this->findsPrimes($child, $scope, $bound)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a call of the operator always evaluates that argument, in the
     * state of the call: evaluating it before is then the same.
     */
    public function forces(DefinedOperator $entry, int $position): bool
    {
        $this->forced[$entry] ??= [];
        if (!isset($this->forced[$entry][$position])) {
            $this->forced[$entry][$position] = false;
            $param = $entry->definition->params[$position];
            $this->forced[$entry][$position] = $param->arity === 0 && $this->isForced($param->name, $entry->definition->body, $entry->scope);
        }
        return $this->forced[$entry][$position];
    }

    private function isForced(string $name, Expr $expr, Scope $scope): bool
    {
        $any = fn (array $exprs): bool => array_filter($exprs, fn (?Expr $one) => $one !== null && $this->isForced($name, $one, $scope)) !== [];
        $sets = static fn (array $bounds): array => array_map(static fn (Bound $bound) => $bound->set, $bounds);
        switch ($expr::class) {
            case OpApply::class:
                if ($expr->prefix !== []) {
                    return false;
                }
                if ($expr->name === $name) {
                    return $expr->args === [];
                }
                try {
                    $entry = $this->evaluator->resolve($expr, $scope, [])[1];
                } catch (TlaEvaluationError|TlaUnsupportedError) {
                    return false;
                }
                if ($entry instanceof BuiltinOperator) {
                    return $entry->operatorParams === [] && $any($expr->args);
                }
                if ($entry instanceof DefinedOperator && count($entry->definition->params) === count($expr->args)) {
                    foreach ($expr->args as $position => $arg) {
                        if ($this->isForced($name, $arg, $scope) && $this->forces($entry, $position)) {
                            return true;
                        }
                    }
                }
                return false;
            case Binary::class:
                $entry = $scope->entries[$expr->operator] ?? null;
                return match (true) {
                    in_array($expr->operator, ['/\\', '\/', '=>'], true) => $any([$expr->left]),
                    in_array($expr->operator, ['~>', '-+->', '\cdot'], true), $entry !== null && !$entry instanceof BuiltinOperator => false,
                    default => $any([$expr->left, $expr->right]),
                };
            case Unary::class:
                return in_array($expr->operator, ['~', 'SUBSET', 'UNION', 'DOMAIN'], true) && $any([$expr->operand]);
            case Junction::class:
                return $any([$expr->items[0]]);
            case IfThenElse::class:
                return $any([$expr->condition]) || ($any([$expr->then]) && $any([$expr->else]));
            case CaseExpr::class:
                return $any([$expr->arms[0]->condition]);
            case FunctionApply::class:
                return $any([$expr->function, ...$expr->args]);
            case FieldAccess::class:
                return $any([$expr->record]);
            case Except::class:
                return $any([$expr->function]);
            case Tuple::class:
            case SetEnum::class:
                return $any($expr->elements);
            case RecordCtor::class:
                return $any($expr->fields);
            case Quantified::class:
            case FunctionCtor::class:
            case SetMap::class:
                return $any($sets($expr->bounds));
            case Choose::class:
            case SetFilter::class:
                return $any($sets([$expr->bound]));
            case LetIn::class:
            case Label::class:
                return $any([$expr->body]);
        }
        return false;
    }

    /**
     * Whether a definition with parameters does so little that looking up an
     * earlier result would take longer.
     */
    public function isSmall(DefinedOperator $entry): bool
    {
        return $this->sizeOf($entry->definition->body) <= 24 && !self::hasLoop($entry->definition->body);
    }

    private static function hasLoop(mixed $node): bool
    {
        if ($node instanceof Bound || $node instanceof FunctionDef || $node instanceof LetIn || $node instanceof Lambda
            || ($node instanceof OpApply && $node->args !== [])) {
            return true;
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            if ((is_array($child) || (is_object($child) && !$child instanceof Span)) && self::hasLoop($child)) {
                return true;
            }
        }
        return false;
    }
}
