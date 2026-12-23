<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaError;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Unary;

/**
 * The level of an expression, as SANY computes it: 0 constant, 1 state
 * (variables), 2 action (primes), 3 temporal. TLC uses it to sort the parts of
 * a specification and of the properties to check.
 */
final class Levels
{
    public const CONSTANT = 0;
    public const STATE = 1;
    public const ACTION = 2;
    public const TEMPORAL = 3;

    /** Built-in operators whose result is not a function of their arguments. */
    public const IMPURE = ['Print', 'PrintT', 'TLCGet', 'TLCSet', 'RandomElement', 'JavaTime', 'TLCEval', 'Any',
        'RandomSubset', 'RandomSetOfSubsets', 'TLCGetOrDefault', 'TLCGetAndSet', 'TLCDefer', 'CounterExample', 'CSVWrite', 'CSVWriteRecord', 'CSVRecords',
        'JsonSerialize', 'ndJsonSerialize', 'Serialize'];

    /** Those that TLC gives state level, so that a definition such as `n == TLCGet("level")` is evaluated each time. */
    private const STATEFUL = ['TLCGet', 'TLCGetAndSet', 'CounterExample'];

    /** @var \WeakMap<Entry, int> level of each definition's body */
    private \WeakMap $definitions;
    /** @var \WeakMap<Entry, int> definitions whose level is not final yet, with the position of the first one that they call */
    private \WeakMap $open;
    /** The first open definition reached from the one being looked at. */
    private int $lowest = PHP_INT_MAX;

    /**
     * @param bool $strict take operators whose result is not a function of
     *     their arguments (Print, RandomElement, TLCSet, ...) as state-level, so
     *     that calls to definitions using them are never memoized. TLC itself
     *     gives most of them constant level, and evaluates constant definitions once.
     * @param bool $areEffects tell instead whether evaluating it again in the same states may give something else, or
     *     do something: CONSTANT when it cannot, whatever its variables and primes
     */
    public function __construct(private readonly Evaluator $evaluator, private readonly bool $strict = false, private readonly bool $areEffects = false)
    {
        $this->definitions = new \WeakMap();
        $this->open = new \WeakMap();
    }

    /**
     * The levels of names bound at run time: a value is constant, a LET
     * definition or an argument has the level of its expression.
     *
     * @param array<string, mixed> $locals
     * @param array<int, true> $visiting
     * @return array<string, int>
     */
    public function ofLocals(array $locals, array $visiting = []): array
    {
        $levels = [];
        foreach ($locals as $name => $local) {
            $levels[$name] = self::CONSTANT;
            if ((!$local instanceof LetThunk && !$local instanceof LambdaOperator) || isset($visiting[spl_object_id($local)])) {
                if ($local instanceof EntryOperator) {
                    $levels[$name] = $this->ofEntry($local->getName(), $local->entry);
                }
                continue;
            }
            if (!$local->body instanceof Expr) {
                $levels[$name] = self::STATE;
                continue;
            }
            $inner = $this->ofLocals($local->locals, $visiting + [spl_object_id($local) => true]);
            foreach ($local instanceof LambdaOperator ? $local->params : [] as $param) {
                $inner[$param->name] = self::CONSTANT;
            }
            $levels[$name] = $this->of($local->body, $local->scope, $inner);
        }
        return $levels;
    }

    /** @param array<string, int> $locals levels of the names bound around the expression */
    public function of(Expr $expr, Scope $scope, array $locals = []): int
    {
        if ($this->areEffects && ($expr instanceof Postfix || $expr instanceof Unary || $expr instanceof BoxAction || $expr instanceof AngleAction)) {
            return $this->ofChildren($expr, $scope, $locals);
        }
        switch ($expr::class) {
            case OpApply::class:
                return $this->ofApply($expr, $scope, $locals);
            case Postfix::class:
                return $expr->operator === "'" ? self::ACTION : $this->of($expr->operand, $scope, $locals);
            case Unary::class:
                return match ($expr->operator) {
                    '[]', '<>' => self::TEMPORAL,
                    'UNCHANGED' => self::ACTION,
                    'ENABLED' => self::STATE,
                    default => $this->of($expr->operand, $scope, $locals),
                };
            case Binary::class:
                if (in_array($expr->operator, ['~>', '-+->'], true)) {
                    return self::TEMPORAL;
                }
                return max($this->of($expr->left, $scope, $locals), $this->of($expr->right, $scope, $locals));
            case BoxAction::class:
            case AngleAction::class:
                return max(self::ACTION, $this->of($expr->action, $scope, $locals));
            case Fairness::class:
            case TemporalQuantified::class:
                return self::TEMPORAL;
            case LetIn::class:
                foreach ($expr->definitions as $definition) {
                    if ($definition instanceof OperatorDef) {
                        $inner = $locals;
                        foreach ($definition->params as $param) {
                            $inner[$param->name] = self::CONSTANT;
                        }
                        $locals[$definition->name] = $this->of($definition->body, $scope, $inner);
                    } elseif ($definition instanceof FunctionDef) {
                        $locals[$definition->name] = self::CONSTANT;
                        $locals[$definition->name] = $this->ofChildren($definition, $scope, $locals);
                    }
                }
                return $this->of($expr->body, $scope, $locals);
            case Lambda::class:
                foreach ($expr->params as $param) {
                    $locals[$param] = self::CONSTANT;
                }
                return $this->of($expr->body, $scope, $locals);
            case Label::class:
                return $this->of($expr->body, $scope, $locals);
        }
        return $this->ofChildren($expr, $scope, $locals);
    }

    /** @param array<string, int> $locals */
    private function ofApply(OpApply $expr, Scope $scope, array $locals): int
    {
        $level = self::CONSTANT;
        foreach ($expr->args as $arg) {
            $level = max($level, $this->of($arg, $scope, $locals));
        }
        foreach ($expr->prefix as $segment) {
            foreach ($segment->args as $arg) {
                $level = max($level, $this->of($arg, $scope, $locals));
            }
        }
        if ($expr->prefix === [] && array_key_exists($expr->name, $locals)) {
            return max($level, $locals[$expr->name]);
        }
        try {
            return max($level, $this->ofEntry($expr->name, $this->evaluator->resolveGeneric($expr, $scope)));
        } catch (TlaError) {
            return max($level, self::STATE);
        }
    }

    public function ofEntry(string $name, Entry $entry): int
    {
        if (isset($this->definitions[$entry])) {
            if (isset($this->open[$entry])) {
                // What is known so far of a definition that is being looked at.
                $this->lowest = min($this->lowest, $this->open[$entry]);
            }
            return $this->definitions[$entry];
        }
        $position = count($this->open);
        $saved = $this->lowest;
        $this->lowest = $position;
        $this->definitions[$entry] = self::CONSTANT;
        $this->open[$entry] = $position;
        $level = match (true) {
            $entry instanceof DefinedOperator => $this->ofDefinition($entry),
            $entry instanceof DefinedFunction => $this->ofChildren($entry->definition, $entry->scope, [$entry->definition->name => self::CONSTANT]),
            $entry instanceof DeclaredVariable => $this->ofDeclared($name, $entry->scope, $this->areEffects ? self::CONSTANT : self::STATE),
            $entry instanceof DeclaredConstant => $this->ofDeclared($name, $entry->scope, self::CONSTANT),
            $entry instanceof BuiltinOperator => in_array($entry->name, self::STATEFUL, true) || (($this->strict || $this->areEffects) && in_array($entry->name, self::IMPURE, true))
                || ($this->areEffects && $entry->name === 'AssertEq')
                ? self::STATE
                : self::CONSTANT,
            default => self::CONSTANT,
        };
        $this->definitions[$entry] = $level;
        if ($this->lowest < $position) {
            // It calls one that is still open: they all have one level, known when the first is done.
            $this->open[$entry] = $this->lowest;
            $this->lowest = min($this->lowest, $saved);
            return $level;
        }
        $this->lowest = $saved;
        $isDone = [];
        foreach ($this->open as $other => $at) {
            if ($at >= $position) {
                $isDone[] = $other;
            }
        }
        foreach ($isDone as $other) {
            $this->definitions[$other] = $level;
            unset($this->open[$other]);
        }
        return $level;
    }

    private function ofDefinition(DefinedOperator $entry): int
    {
        $locals = [];
        foreach ($entry->definition->params as $param) {
            $locals[$param->name] = self::CONSTANT;
        }
        return $this->of($entry->definition->body, $entry->scope, $locals);
    }

    private function ofDeclared(string $name, Scope $scope, int $root): int
    {
        if ($scope->model !== null) {
            return $root;
        }
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            $locals = array_map(fn () => self::CONSTANT, $substitution->locals);
            return $this->of($substitution->expr, $substitution->scope, $locals);
        }
        $parent = $scope->parent?->entries[$name] ?? null;
        return $parent === null ? $root : $this->ofEntry($name, $parent);
    }

    /**
     * The highest level among the expressions inside a node, with the names its
     * bounds introduce taken as constants.
     *
     * @param array<string, int> $locals
     */
    private function ofChildren(Node|FunctionDef $node, Scope $scope, array $locals): int
    {
        $children = [];
        foreach (get_object_vars($node) as $property) {
            $this->collect($property, $children, $locals);
        }
        $level = self::CONSTANT;
        foreach ($children as $child) {
            $level = max($level, $this->of($child, $scope, $locals));
            if ($level === self::TEMPORAL) {
                break;
            }
        }
        return $level;
    }

    /**
     * @param list<Expr> $children
     * @param array<string, int> $locals
     */
    private function collect(mixed $property, array &$children, array &$locals): void
    {
        if ($property instanceof Expr) {
            $children[] = $property;
        } elseif ($property instanceof Bound) {
            foreach ($property->names as $name) {
                $locals[$name] = self::CONSTANT;
            }
            if ($property->set !== null) {
                $children[] = $property->set;
            }
        } elseif ($property instanceof Node) {
            foreach (get_object_vars($property) as $inner) {
                $this->collect($inner, $children, $locals);
            }
        } elseif (is_array($property)) {
            foreach ($property as $item) {
                $this->collect($item, $children, $locals);
            }
        }
    }
}
