<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\BuiltinOperator;
use TlaPhp\Eval\Coverage;
use TlaPhp\Eval\CoverageFrame;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DeclaredVariable;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Eval\LambdaOperator;
use TlaPhp\Eval\LetThunk;
use TlaPhp\Eval\OperatorValue;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoolLiteral;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\PowerSetValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Finds the states that satisfy an initial predicate, and the successors of a
 * state under an action, the way TLC's Tool.getInitStates and getNextStates do.
 *
 * Conjuncts are satisfied from left to right. `x = e` assigns x when it has no
 * value yet and checks it otherwise; `x \in S` and `x \subseteq S` enumerate;
 * `\/`, `\E`, IF and CASE branch; definitions are expanded. In an action the
 * same holds for primed variables, and `UNCHANGED x` assigns `x' = x`.
 * Everything else is evaluated and must be TRUE.
 *
 * A predicate is compiled once into Steps. Definitions are expanded where they
 * are called, with their arguments passed lazily, so which variable each
 * equation assigns is known while compiling.
 */
final class StateGenerator
{
    /** @var array<string, Value> the current state, in an action */
    private array $current = [];
    /** How many states `A \cdot B` went through between A and B. */
    public int $intermediates = 0;
    private bool $isComposing = false;
    /** Whether the predicate being compiled is an initial one. */
    private bool $isInit = false;
    /** Compiled steps kept per place, for instances that differ at each evaluation. */
    private const int MAX_STEPS = 1024;

    /** @var array<string, array{Step, Expr, Scope, array<string, mixed>, CoverageFrame|null}> compiled predicates; see prepare */
    private array $steps = [];
    /** What isEnabled throws. */
    private ?FoundState $found = null;
    /** Whether those predicates call written code; see Evaluator::writeWhenSlow. */
    private bool $isWritten = false;
    /** @var array<int, Step> those of nextStates, by place, once nothing is compiled again */
    private array $places = [];
    /** @var array<int, true> bodies being expanded, by object id, to stop at recursive definitions */
    private array $expanding = [];

    /** Counts what is evaluated, with -coverage. */
    private readonly ?Coverage $coverage;
    /** Where the piece being compiled counts. */
    private ?CoverageFrame $frame = null;

    /** @var \WeakMap<Scope, bool> see hasIndependentVariables */
    private \WeakMap $independence;

    /** @param int $variables how many variables a complete state has */
    public function __construct(private readonly Evaluator $evaluator, private readonly int $variables)
    {
        $this->independence = new \WeakMap();
        $this->coverage = $evaluator->coverage;
    }

    /**
     * @param list<array{Expr, Scope, array<string, mixed>}> $conjuncts the initial predicate
     * @param \Closure(array<string, Value>): void $emit called with each state found, possibly incomplete
     */
    public function initStates(array $conjuncts, \Closure $emit): void
    {
        $this->current = [];
        $step = null;
        foreach ($conjuncts as [$expr, $scope, $locals]) {
            if ($this->coverage !== null && $this->coverage->frame !== $this->coverage->off) {
                $this->coverage->frame = $this->coverage->root('init ' . Coverage::key($expr));
            }
            $conjunct = $this->prepare($expr, $scope, $locals, true)->within(static fn () => $locals);
            $step = $step === null ? $conjunct : $step->then($conjunct);
        }
        if ($step === null) {
            $emit([]);
            return;
        }
        $coverage = $this->coverage;
        if ($coverage !== null && $coverage->frame !== $coverage->off) {
            $found = $emit;
            $emit = static function (array $state) use ($coverage, $found): void {
                // Only the last conjunct counts the state, and the predicate it is in.
                $coverage->count($coverage->leaf[1]);
                $coverage->count($coverage->slotOf($coverage->leaf[0]->root(), Coverage::TAKEN));
                $found($state);
            };
        }
        $step->toBranching()([], [], $emit);
    }

    /**
     * @param array<string, Value> $state
     * @param array<string, mixed> $locals
     * @param \Closure(array<string, Value>): void $emit called with each next state found, possibly incomplete
     * @param int|null $place tells apart the actions that are asked for again and again with the same expression, scope and locals
     */
    public function nextStates(Expr $action, Scope $scope, array $locals, array $state, \Closure $emit, ?int $place = null): void
    {
        $coverage = $this->coverage;
        $step = $place !== null && $coverage === null && !$this->evaluator->mayWrite
            ? $this->places[$place] ??= $this->prepare($action, $scope, $locals, false)
            : $this->prepare($action, $scope, $locals, false);
        $frame = $coverage?->frame;
        if ($coverage !== null) {
            $found = $emit;
            $emit = static function (array $next) use ($coverage, $found): void {
                $coverage->emitted++;
                $found($next);
            };
        }
        // ENABLED looks for successors while successors are being generated.
        $current = $this->current;
        $this->current = $state;
        try {
            if ($step->isBranching) {
                ($step->code)($locals, [], $emit);
                return;
            }
            $assigned = ($step->code)($locals, []);
            if ($assigned !== null) {
                $emit($assigned);
            }
        } finally {
            $this->current = $current;
            if ($coverage !== null) {
                $coverage->frame = $frame;
            }
        }
    }

    /**
     * Whether the action has a successor from the state: `ENABLED A`.
     *
     * `ENABLED A` says that there are values for the primed variables of the
     * module of A. In an instance `WITH x <- e`, that is a value for `x'`, and
     * not values for the variables of `e` that give it: the instance's variables
     * then get values of their own.
     *
     * @param array<string, Value> $state
     * @param array<string, mixed> $locals
     */
    public function isEnabled(Expr $action, Scope $scope, array $locals, array $state): bool
    {
        $independent = $this->evaluator->independent;
        if ($this->hasIndependentVariables($scope)) {
            foreach ($scope->entries as $name => $entry) {
                if ($entry instanceof DeclaredVariable && $entry->scope === $scope) {
                    $state[Evaluator::independentName($entry)] = $this->evaluator->callEntry($name, $entry, [], $action->span);
                }
            }
            $this->evaluator->independent = $scope;
        } else {
            $this->evaluator->independent = null;
        }
        try {
            // Always the same: making an exception takes longer than most actions.
            $found = $this->found ??= new FoundState([]);
            $this->nextStates($action, $scope, $locals, $state, static function (array $_next) use ($found): void {
                throw $found;
            });
        } catch (FoundState) {
            return true;
        } finally {
            $this->evaluator->independent = $independent;
        }
        return false;
    }

    /** Whether the variables of an instance are not just other names of different variables. */
    private function hasIndependentVariables(Scope $scope): bool
    {
        if ($scope->model !== null) {
            return false;
        }
        if (!isset($this->independence[$scope])) {
            $independent = $this->evaluator->independent;
            $this->evaluator->independent = null;
            $names = [];
            foreach ($scope->entries as $name => $entry) {
                if ($entry instanceof DeclaredVariable && $entry->scope === $scope) {
                    $names[] = $this->variableOfEntry($name, $entry);
                }
            }
            $this->evaluator->independent = $independent;
            $this->independence[$scope] = in_array(null, $names, true) || count(array_unique($names)) < count($names);
        }
        return $this->independence[$scope];
    }

    // Compiling

    /**
     * The compiled predicate. What its free names stand for is part of the
     * key: an argument that names a variable changes what gets assigned.
     *
     * @param array<string, mixed> $locals
     */
    private function prepare(Expr $expr, Scope $scope, array $locals, bool $isInit): Step
    {
        $visited = [];
        $this->evaluator->writeWhenSlow();
        if ($this->evaluator->compiler->isWriting !== $this->isWritten) {
            $this->isWritten = $this->evaluator->compiler->isWriting;
            $this->steps = [];
        }
        $independent = $this->evaluator->independent === null ? '' : 'E' . spl_object_id($this->evaluator->independent) . ':';
        $frame = $this->coverage?->frame;
        $key = $independent . ($frame === null ? '' : "F{$frame->id}:") . ($isInit ? 'I' : 'N') . spl_object_id($expr) . ':' . spl_object_id($scope) . self::signature($locals, $visited);
        if (!isset($this->steps[$key])) {
            [$savedInit, $savedExpanding, $savedFrame] = [$this->isInit, $this->expanding, $this->frame];
            $this->isInit = $isInit;
            $this->expanding = [];
            $this->frame = $frame;
            try {
                $bindings = [];
                $written = $isInit ? null : $this->evaluator->compiler->makeAction($expr, $scope, $locals, $this->variables);
                $step = $written !== null
                    ? Step::branching(fn (array $locals, array $_assigned, \Closure $continue) => $written($locals, $this->current, $continue))
                    : $this->compile($expr, $scope, self::environment($locals, $bindings));
            } finally {
                $this->isInit = $savedInit;
                $this->expanding = $savedExpanding;
                $this->frame = $savedFrame;
            }
            if (count($this->steps) >= self::MAX_STEPS) {
                $this->steps = [];
            }
            // Keeping the objects in the key alive keeps their ids their own.
            $this->steps[$key] = [$step, $expr, $scope, $locals, $frame];
            return $step;
        }
        return $this->steps[$key][0];
    }

    /**
     * @param array<string, mixed> $locals
     * @param array<int, true> $visited
     */
    private static function signature(array $locals, array &$visited): string
    {
        $signature = '';
        foreach ($locals as $name => $local) {
            if ($local instanceof Value) {
                continue;
            }
            $signature .= "|{$name}=";
            if ($local instanceof EntryOperator) {
                $signature .= 'e' . spl_object_id($local->entry);
            } elseif ($local instanceof LetThunk || $local instanceof LambdaOperator) {
                $signature .= spl_object_id($local->body) . ':' . spl_object_id($local->scope);
                if (!isset($visited[spl_object_id($local)])) {
                    $visited[spl_object_id($local)] = true;
                    $signature .= '(' . self::signature($local->locals, $visited) . ')';
                }
            }
        }
        return $signature;
    }

    /**
     * What is known of the names in `$locals` whatever their values.
     *
     * @param array<string, mixed> $locals
     * @param array<int, Binding> $bindings by object id of the local, as recursive definitions contain themselves
     * @return array<string, Binding|true>
     */
    private static function environment(array $locals, array &$bindings): array
    {
        $env = [];
        foreach ($locals as $name => $local) {
            $env[$name] = self::binding($local, $bindings);
        }
        return $env;
    }

    /** @param array<int, Binding> $bindings */
    private static function binding(mixed $local, array &$bindings): Binding|true
    {
        if ($local instanceof EntryOperator) {
            return Binding::entry($local->getName(), $local->entry, $local->passed[0] ?? null);
        }
        $id = is_object($local) ? spl_object_id($local) : 0;
        if (isset($bindings[$id])) {
            return $bindings[$id];
        }
        if ($local instanceof LetThunk && $local->body instanceof Expr) {
            $binding = Binding::expression($local->body, $local->scope, []);
        } elseif ($local instanceof LambdaOperator) {
            $binding = Binding::operator($local->getName(), $local->params, $local->body, $local->scope, [], $local->frame);
        } else {
            return true;
        }
        $bindings[$id] = $binding;
        $binding->env = self::environment($local->locals, $bindings);
        return $binding;
    }

    /** @param array<string, Binding|true> $env */
    private function compile(Expr $pred, Scope $scope, array $env): Step
    {
        $step = $this->compilePredicate($pred, $scope, $env);
        if (!$step->isBranching) {
            return $step;
        }
        // Once every variable has a value, what is left is only true or false: as
        // in TLC, `\/` and `\E` do not give the same state again.
        $condition = null;
        $wasInit = $this->isInit;
        $frame = $this->frame;
        $test = function (array $locals, array $assigned) use (&$condition, $wasInit, $frame, $pred, $scope, $env): ?array {
            if ($condition === null) {
                [$isInit, $this->isInit, $saved, $this->frame] = [$this->isInit, $wasInit, $this->frame, $frame];
                $condition = $this->condition($pred, $scope, $env);
                [$this->isInit, $this->frame] = [$isInit, $saved];
            }
            if ($condition($locals, $assigned)) {
                return $assigned;
            }
            if ($frame !== null && $wasInit) {
                $this->coverage?->count($this->coverage->slotOf($frame->root(), Coverage::OTHER));
            }
            return null;
        };
        $variables = $this->variables;
        return Step::choice(static fn (array $locals, array $assigned) => count($assigned) === $variables ? 0 : 1, [Step::single($test), $step]);
    }

    /** @param array<string, Binding|true> $env */
    private function compilePredicate(Expr $pred, Scope $scope, array $env): Step
    {
        switch ($pred::class) {
            case Junction::class:
                return $this->compileJunction($pred->operator, $pred->items, $scope, $env);
            case Binary::class:
                switch ($pred->operator) {
                    case '/\\':
                    case '\\/':
                        return $this->compileJunction($pred->operator, [$pred->left, $pred->right], $scope, $env);
                    case '=>':
                        $left = $this->condition($pred->left, $scope, $env);
                        return Step::choice(
                            static fn (array $locals, array $assigned) => $left($locals, $assigned) ? 0 : 1,
                            [$this->compile($pred->right, $scope, $env), $this->leaf($pred, self::pass())],
                        );
                    case '\cdot':
                        if (!$this->isInit) {
                            return $this->compileComposition($pred, $scope, $env);
                        }
                        break;
                    case '=':
                    case '\\in':
                    case '\\subseteq':
                        return $this->compileAssignment($pred, $scope, $env);
                }
                break;
            case Quantified::class:
                if ($pred->bounds !== [] && ($pred->quantifier === '\\E' || $pred->quantifier === '\\A')) {
                    return $this->compileQuantified($pred, $scope, $env);
                }
                break;
            case IfThenElse::class:
                $condition = $this->condition($pred->condition, $scope, $env);
                return Step::choice(
                    static fn (array $locals, array $assigned) => $condition($locals, $assigned) ? 0 : 1,
                    [$this->compile($pred->then, $scope, $env), $this->compile($pred->else, $scope, $env)],
                );
            case CaseExpr::class:
                return $this->compileCase($pred, $scope, $env);
            case LetIn::class:
                $evaluator = $this->evaluator;
                $sync = $this->sync();
                return $this->compile($pred->body, $scope, $this->letEnvironment($pred, $scope, $env))
                    ->within(static function (array $locals, array $assigned) use ($evaluator, $sync, $pred, $scope) {
                        $sync($assigned);
                        return $evaluator->bindLet($pred->definitions, $scope, $locals, $evaluator->coverage !== null);
                    });
            case Label::class:
                return $this->compile($pred->body, $scope, $env);
            case Unary::class:
                if ($pred->operator === 'UNCHANGED' && !$this->isInit) {
                    return $this->compileUnchanged($pred->operand, $scope, $env);
                }
                break;
            case BoxAction::class:
                if (!$this->isInit) {
                    return self::either([$this->compile($pred->action, $scope, $env), $this->compileUnchanged($pred->subscript, $scope, $env)]);
                }
                break;
            case AngleAction::class:
                if (!$this->isInit) {
                    return $this->compile($pred->action, $scope, $env)->then($this->leaf($pred, $this->compileKept($pred->subscript, $scope, false)));
                }
                break;
            case OpApply::class:
                return $this->compileCall($pred, $scope, $env);
        }
        return $this->compileTest($pred, $scope, $env);
    }

    /**
     * `A \cdot B`: a step of A to some state, then one of B from it.
     *
     * @param array<string, Binding|true> $env
     */
    private function compileComposition(Binary $pred, Scope $scope, array $env): Step
    {
        $first = $this->compile($pred->left, $scope, $env)->toBranching();
        $second = $this->compile($pred->right, $scope, $env)->toBranching();
        return Step::branching(function (array $locals, array $assigned, \Closure $continue) use ($first, $second): void {
            $current = $this->current;
            $isNested = $this->isComposing;
            $this->isComposing = true;
            $first($locals, [], function (array $middle) use ($second, $locals, $assigned, $continue, $current, $isNested): void {
                $this->current = $middle;
                if (!$isNested) {
                    $this->intermediates++;
                }
                try {
                    $second($locals, [], function (array $next) use ($assigned, $continue, $current): void {
                        foreach ($assigned as $name => $value) {
                            if (isset($next[$name]) && !Values::equals($next[$name], $value)) {
                                return;
                            }
                        }
                        $middle = $this->current;
                        $this->current = $current;
                        try {
                            $continue($next + $assigned);
                        } finally {
                            $this->current = $middle;
                        }
                    });
                } finally {
                    $this->current = $current;
                }
            });
            $this->isComposing = $isNested;
        });
    }

    private static function pass(): Step
    {
        return Step::single(static fn (array $_locals, array $assigned) => $assigned);
    }

    /** A step that cannot be compiled: the error shows when a state gets there. */
    private static function fail(\Exception $error): Step
    {
        return Step::single(static fn (array $_locals, array $_assigned) => throw $error);
    }

    /** @param list<Step> $steps */
    private static function either(array $steps): Step
    {
        $codes = array_map(static fn (Step $step) => $step->toBranching(), $steps);
        return Step::branching(static function (array $locals, array $assigned, \Closure $continue) use ($codes): void {
            foreach ($codes as $code) {
                $code($locals, $assigned, $continue);
            }
        });
    }

    /**
     * With -coverage, counts a conjunct once more each time that a state comes
     * out of what follows it, as TLC does: how often it was satisfied to some end.
     */
    private function leaf(Expr $expr, Step $step): Step
    {
        $coverage = $this->coverage;
        $frame = $this->frame;
        if ($coverage === null || $frame === null || $frame === $coverage->off) {
            return $step;
        }
        $code = $step->toBranching();
        $slot = $coverage->slotOf($frame, Coverage::key($expr));
        $isInit = $this->isInit;
        return Step::branching(static function (array $locals, array $assigned, \Closure $continue) use ($code, $coverage, $frame, $slot, $isInit): void {
            $code($locals, $assigned, static function (array $assigned) use ($continue, $coverage, $frame, $slot, $isInit): void {
                if ($isInit) {
                    $coverage->leaf = [$frame, $slot];
                    $continue($assigned);
                    return;
                }
                $emitted = $coverage->emitted;
                $continue($assigned);
                if ($coverage->emitted > $emitted) {
                    $coverage->count($slot);
                }
            });
        });
    }

    /** Points the evaluator at the states being built, and -coverage at the frame of what is being compiled. */
    private function sync(): \Closure
    {
        $evaluator = $this->evaluator;
        if ($this->coverage !== null) {
            [$coverage, $frame, $isInit] = [$this->coverage, $this->frame ?? $this->coverage->off, $this->isInit];
            return function (array $assigned) use ($evaluator, $coverage, $frame, $isInit): void {
                $coverage->frame = $frame;
                $evaluator->setStates($isInit ? $assigned : $this->current, $isInit ? null : $assigned);
            };
        }
        return $this->isInit
            ? static fn (array $assigned) => $evaluator->setStates($assigned, null)
            : fn (array $assigned) => $evaluator->setStates($this->current, $assigned);
    }

    /**
     * An expression that must be a boolean, evaluated in the states being built.
     *
     * @param array<string, Binding|true> $env
     * @return \Closure(array<string, mixed>, array<string, Value>): bool
     */
    private function condition(Expr $expr, Scope $scope, array $env, bool $isCounted = true): \Closure
    {
        $sync = $this->sync();
        $what = $this->what();
        $compiler = $this->evaluator->compiler;
        if ($this->coverage === null && $compiler->isBool($expr, $scope, $env)) {
            $code = $compiler->makeBool($expr, $scope, $env);
            return static function (array $locals, array $assigned) use ($sync, $code) {
                $sync($assigned);
                return $code($locals);
            };
        }
        $code = $isCounted ? $compiler->make($expr, $scope, $env) : $compiler->compileUncounted($expr, $scope, $env);
        $true = BoolValue::of(true);
        $false = BoolValue::of(false);
        return static function (array $locals, array $assigned) use ($sync, $code, $true, $false, $expr, $what) {
            $sync($assigned);
            $value = $code($locals);
            if ($value === $true) {
                return true;
            }
            if ($value === $false) {
                return false;
            }
            if (!$value instanceof BoolValue) {
                throw new TlaEvaluationError("In computing {$what}, TLC expected a boolean expression, but instead found " . Values::format($value) . '.', $expr->span);
            }
            return $value->value;
        };
    }

    /** @param array<string, Binding|true> $env */
    private function compileTest(Expr $expr, Scope $scope, array $env): Step
    {
        $condition = $this->condition($expr, $scope, $env, $this->coverage === null || !$this->isLookedUp($expr, $scope, $env));
        return $this->leaf($expr, Step::single(static fn (array $locals, array $assigned) => $condition($locals, $assigned) ? $assigned : null));
    }

    /**
     * Whether a conjunct is a name, `f[x]` or a call of an operator of the standard modules, such
     * as `x < 2`. TLC looks those up without counting it: such a conjunct only counts when it leads to a state.
     *
     * @param array<string, Binding|true> $env
     */
    private function isLookedUp(Expr $expr, Scope $scope, array $env): bool
    {
        return $expr instanceof OpApply || $expr instanceof BoolLiteral || $expr instanceof FunctionApply || $expr instanceof Binary && !isset($env[$expr->operator]) && ($scope->entries[$expr->operator] ?? null) instanceof BuiltinOperator;
    }

    /**
     * @param list<Expr> $items
     * @param array<string, Binding|true> $env
     */
    private function compileJunction(string $operator, array $items, Scope $scope, array $env): Step
    {
        $steps = array_map(fn (Expr $item) => $this->compile($item, $scope, $env), $items);
        if ($operator === '\\/') {
            return self::either($steps);
        }
        // From the right, so that a run of single steps stays one.
        $step = array_pop($steps);
        while ($steps !== []) {
            $step = array_pop($steps)->then($step);
        }
        return $step;
    }

    /** @param array<string, Binding|true> $env */
    private function compileCase(CaseExpr $pred, Scope $scope, array $env): Step
    {
        $conditions = [];
        $steps = [];
        foreach ($pred->arms as $arm) {
            $conditions[] = $this->condition($arm->condition, $scope, $env);
            $steps[] = $this->compile($arm->value, $scope, $env);
        }
        $steps[] = $pred->other === null
            ? self::fail(new TlaEvaluationError('In computing ' . $this->what() . ', TLC encountered a CASE with no conditions true.', $pred->span))
            : $this->compile($pred->other, $scope, $env);
        return Step::choice(static function (array $locals, array $assigned) use ($conditions) {
            foreach ($conditions as $index => $condition) {
                if ($condition($locals, $assigned)) {
                    return $index;
                }
            }
            return count($conditions);
        }, $steps);
    }

    /** @param array<string, Binding|true> $env */
    private function compileQuantified(Quantified $pred, Scope $scope, array $env): Step
    {
        $evaluator = $this->evaluator;
        $sync = $this->sync();
        $inner = $env;
        foreach ($pred->bounds as $bound) {
            foreach ($bound->names as $name) {
                $inner[$name] = true;
            }
        }
        $body = $this->compile($pred->body, $scope, $inner);
        $code = $body->code;
        if ($pred->quantifier === '\\E') {
            $isBranching = $body->isBranching;
            return Step::branching(static function (array $locals, array $assigned, \Closure $continue) use ($evaluator, $sync, $pred, $scope, $code, $isBranching): void {
                $sync($assigned);
                foreach ($evaluator->enumerateBounds($pred->bounds, $scope, $locals) as $bound) {
                    if ($isBranching) {
                        $code($bound, $assigned, $continue);
                        continue;
                    }
                    $result = $code($bound, $assigned);
                    if ($result !== null) {
                        $continue($result);
                    }
                }
            });
        }
        if (!$body->isBranching) {
            return Step::single(static function (array $locals, array $assigned) use ($evaluator, $sync, $pred, $scope, $code) {
                $sync($assigned);
                foreach (iterator_to_array($evaluator->enumerateBounds($pred->bounds, $scope, $locals), false) as $bound) {
                    $assigned = $code($bound, $assigned);
                    if ($assigned === null) {
                        return null;
                    }
                }
                return $assigned;
            });
        }
        // TLC counts what is satisfied by the last conjunct, which is this one when there is nothing to check.
        $empty = $this->coverage === null ? null : $this->leaf($pred, self::pass())->toBranching();
        return Step::branching(static function (array $locals, array $assigned, \Closure $continue) use ($evaluator, $sync, $pred, $scope, $code, $empty): void {
            $sync($assigned);
            $all = iterator_to_array($evaluator->enumerateBounds($pred->bounds, $scope, $locals), false);
            if ($all === [] && $empty !== null) {
                $empty($locals, $assigned, $continue);
                return;
            }
            self::forEachBinding($all, 0, $assigned, $code, $continue);
        });
    }

    /**
     * @param list<array<string, mixed>> $all
     * @param array<string, Value> $assigned
     */
    private static function forEachBinding(array $all, int $index, array $assigned, \Closure $code, \Closure $continue): void
    {
        if ($index === count($all)) {
            $continue($assigned);
            return;
        }
        $code($all[$index], $assigned, static function (array $assigned) use ($all, $index, $code, $continue): void {
            self::forEachBinding($all, $index + 1, $assigned, $code, $continue);
        });
    }

    // Assignments

    /**
     * `x' = e`, `x' \in S`, `x' \subseteq S` (unprimed in the initial predicate).
     *
     * @param array<string, Binding|true> $env
     */
    private function compileAssignment(Binary $pred, Scope $scope, array $env): Step
    {
        try {
            $variable = $this->isInit
                ? $this->variableOf($pred->left, $scope, $env, null)
                : $this->primedVariableOf($pred->left, $scope, $env, null);
        } catch (DynamicName) {
            return $this->dynamic(
                fn (array $locals) => $this->isInit
                    ? $this->variableOf($pred->left, $scope, $env, $locals)
                    : $this->primedVariableOf($pred->left, $scope, $env, $locals),
                fn (?string $variable) => $variable === null ? $this->compileTest($pred, $scope, $env) : $this->assign($variable, $pred, $scope, $env),
            );
        }
        return $variable === null ? $this->compileTest($pred, $scope, $env) : $this->assign($variable, $pred, $scope, $env);
    }

    /** @param array<string, Binding|true> $env */
    private function assign(string $variable, Binary $pred, Scope $scope, array $env): Step
    {
        $sync = $this->sync();
        if ($pred->operator === '=') {
            $right = $this->evaluator->compiler->make($pred->right, $scope, $env);
            return $this->leaf($pred, Step::single(static function (array $locals, array $assigned) use ($sync, $variable, $right) {
                $sync($assigned);
                $value = $right($locals);
                if (!isset($assigned[$variable])) {
                    $assigned[$variable] = $value;
                    return $assigned;
                }
                return Values::equals($assigned[$variable], $value) ? $assigned : null;
            }));
        }
        $evaluator = $this->evaluator;
        $right = $evaluator->compiler->make($pred->right, $scope, $env);
        $isSubset = $pred->operator === '\\subseteq';
        $what = $this->what();
        return $this->leaf($pred, Step::branching(static function (array $locals, array $assigned, \Closure $continue) use ($evaluator, $sync, $variable, $right, $isSubset, $what, $pred): void {
            $sync($assigned);
            $set = $evaluator->toSet($right($locals), $pred->right);
            if ($isSubset) {
                $set = new PowerSetValue($set);
            }
            if (isset($assigned[$variable])) {
                if ($set->contains($assigned[$variable])) {
                    $continue($assigned);
                }
                return;
            }
            if (!$set->isFinite()) {
                throw new TlaEvaluationError("In computing {$what}, the right side of \\IN is not enumerable.", $pred->span);
            }
            foreach ($set->iterate() as $element) {
                $assigned[$variable] = $element;
                $continue($assigned);
            }
        }));
    }

    /**
     * A step that depends on something found out from the locals at run time,
     * compiled for each answer.
     *
     * @param \Closure(array<string, mixed>): ?string $find
     * @param \Closure(?string): Step $compile
     */
    private function dynamic(\Closure $find, \Closure $compile): Step
    {
        $sync = $this->sync();
        $isInit = $this->isInit;
        $frame = $this->frame;
        $steps = [];
        return Step::branching(function (array $locals, array $assigned, \Closure $continue) use ($find, $compile, $sync, $isInit, $frame, &$steps): void {
            $sync($assigned);
            [$savedInit, $savedFrame] = [$this->isInit, $this->frame];
            [$this->isInit, $this->frame] = [$isInit, $frame];
            try {
                $answer = $find($locals);
                $code = $steps[$answer ?? ''] ??= $compile($answer)->toBranching();
            } finally {
                [$this->isInit, $this->frame] = [$savedInit, $savedFrame];
            }
            $code($locals, $assigned, $continue);
        });
    }

    /**
     * `UNCHANGED e`: a variable is assigned its current value; a tuple and a
     * definition are taken apart; anything else must keep its value.
     *
     * @param array<string, Binding|true> $env
     */
    private function compileUnchanged(Expr $expr, Scope $scope, array $env): Step
    {
        try {
            $variable = $this->variableOf($expr, $scope, $env, null);
        } catch (DynamicName) {
            return $this->dynamic(
                fn (array $locals) => $this->variableOf($expr, $scope, $env, $locals),
                fn (?string $variable) => $variable === null ? $this->leaf($expr, $this->compileKept($expr, $scope, true)) : $this->leaf($expr, $this->keep($variable, $expr->span)),
            );
        }
        if ($variable !== null) {
            return $this->leaf($expr, $this->keep($variable, $expr->span));
        }
        if ($expr instanceof Tuple) {
            $step = $expr->elements === [] ? $this->leaf($expr, self::pass()) : self::pass();
            foreach (array_reverse($expr->elements) as $index => $element) {
                $part = $this->compileUnchanged($element, $scope, $env);
                $step = $index === 0 ? $part : $part->then($step);
            }
            return $step;
        }
        if ($expr instanceof OpApply && $expr->args === []) {
            $local = $expr->prefix === [] ? ($env[$expr->name] ?? null) : null;
            if ($local instanceof Binding && $local->isExpression()) {
                $name = $expr->name;
                return $this->in($local->frame ?? $this->callee($expr, $local->body), fn () => $this->compileUnchanged($local->body, $local->scope, $local->env))
                    ->within(static fn (array $locals) => $locals[$name]->locals);
            }
            if ($local === null) {
                try {
                    [, $entry] = $this->evaluator->resolve($expr, $scope, []);
                } catch (TlaEvaluationError $error) {
                    return self::fail($error);
                }
                return $this->compileUnchangedEntry($expr, $scope, $expr->name, $entry);
            }
        }
        return $this->leaf($expr, $this->compileKept($expr, $scope, true));
    }

    /** What an instance puts in place of a declared name is taken apart too: it is often a tuple of variables. */
    private function compileUnchangedEntry(Expr $expr, Scope $scope, string $name, Entry $entry): Step
    {
        if ($entry instanceof DefinedOperator && $entry->definition->params === []) {
            return $this->in($this->callee($expr, $entry->definition->body), fn () => $this->compileUnchanged($entry->definition->body, $entry->scope, []))->within(static fn () => []);
        }
        if (($entry instanceof DeclaredVariable || $entry instanceof DeclaredConstant)
            && $entry->scope->model === null && $entry->scope !== $this->evaluator->independent) {
            $substitution = $entry->scope->substitutions[$name] ?? null;
            if ($substitution !== null) {
                $bindings = [];
                $locals = $substitution->locals;
                return $this->in($this->substitutions(), fn () => $this->compileUnchanged($substitution->expr, $substitution->scope, self::environment($locals, $bindings)))
                    ->within(static fn () => $locals);
            }
            $parent = $entry->scope->parent?->entries[$name] ?? null;
            if ($parent !== null) {
                return $this->compileUnchangedEntry($expr, $scope, $name, $parent);
            }
        }
        return $this->leaf($expr, $this->compileKept($expr, $scope, true));
    }

    private function keep(string $variable, Span $span): Step
    {
        return Step::single(function (array $_locals, array $assigned) use ($variable, $span) {
            $value = $this->current[$variable]
                ?? throw new TlaEvaluationError("The variable `{$variable}` has no value", $span);
            if (!isset($assigned[$variable])) {
                $assigned[$variable] = $value;
                return $assigned;
            }
            return Values::equals($assigned[$variable], $value) ? $assigned : null;
        });
    }

    /** Requires that an expression keeps its value, or that it changes. */
    private function compileKept(Expr $expr, Scope $scope, bool $isKept): Step
    {
        $evaluator = $this->evaluator;
        $sync = $this->sync();
        return Step::single(static function (array $locals, array $assigned) use ($evaluator, $sync, $expr, $scope, $isKept) {
            $sync($assigned);
            return $evaluator->isUnchanged($expr, $scope, $locals) === $isKept ? $assigned : null;
        });
    }

    // Definitions

    /**
     * Expands a call of a definition, as TLC does: its body becomes the
     * predicate, with the arguments passed lazily. Anything else is evaluated.
     *
     * @param array<string, Binding|true> $env
     */
    private function compileCall(OpApply $pred, Scope $scope, array $env): Step
    {
        if ($pred->prefix === [] && isset($env[$pred->name])) {
            $local = $env[$pred->name];
            return $local === true ? $this->compileTest($pred, $scope, $env) : $this->compileBinding($local, $pred, $scope, $env);
        }
        if (self::isDynamic($pred, $env)) {
            $steps = [];
            $isInit = $this->isInit;
            $frame = $this->frame;
            $sync = $this->sync();
            return Step::branching(function (array $locals, array $assigned, \Closure $continue) use ($pred, $scope, $env, $sync, $isInit, $frame, &$steps): void {
                $sync($assigned);
                [$name, $entry] = $this->evaluator->resolve($pred, $scope, $locals);
                $id = spl_object_id($entry);
                if (!isset($steps[$id])) {
                    if (count($steps) >= self::MAX_STEPS) {
                        $steps = [];
                    }
                    [$savedInit, $savedFrame] = [$this->isInit, $this->frame];
                    [$this->isInit, $this->frame] = [$isInit, $frame];
                    try {
                        $steps[$id] = [$this->compileEntry($name, $entry, $pred, $scope, $env)->toBranching(), $entry];
                    } finally {
                        [$this->isInit, $this->frame] = [$savedInit, $savedFrame];
                    }
                }
                // The search may come back here and empty the list.
                $code = $steps[$id][0];
                $code($locals, $assigned, $continue);
            });
        }
        try {
            [$name, $entry] = $this->evaluator->resolve($pred, $scope, []);
        } catch (TlaEvaluationError|TlaUnsupportedError $error) {
            return self::fail($error);
        }
        return $this->compileEntry($name, $entry, $pred, $scope, $env);
    }

    /**
     * Whether what the name refers to depends on the locals: `I(x)!Op`, or
     * `I!Op` with I defined in a LET.
     *
     * @param array<string, Binding|true> $env
     */
    private static function isDynamic(OpApply $expr, array $env): bool
    {
        foreach ($expr->prefix as $index => $segment) {
            if ($segment->args !== [] || ($index === 0 && isset($env[$segment->name]))) {
                return true;
            }
        }
        return false;
    }

    /**
     * A name bound around the predicate that stands for an expression or operator.
     *
     * @param array<string, Binding|true> $env
     */
    private function compileBinding(Binding $local, OpApply $pred, Scope $scope, array $env): Step
    {
        $name = $pred->name;
        if ($local->entry !== null) {
            return $this->in($local->frame, fn () => $this->compileEntry($local->name, $local->entry, $pred, $scope, $env));
        }
        if ($local->params === null) {
            if ($pred->args !== []) {
                return $this->compileTest($pred, $scope, $env);
            }
            return $this->in($local->frame ?? $this->callee($pred, $local->body), fn () => $this->expand($local->body, $local->scope, $local->env))
                ->within(static fn (array $locals) => $locals[$name]->locals);
        }
        return $this->expandOperator(
            $local->name,
            $local->params,
            $local->body,
            $local->scope,
            $local->env,
            static fn (array $locals) => $locals[$name]->locals,
            $pred,
            $scope,
            $env,
            $local->frame,
        );
    }

    /** @param array<string, Binding|true> $env */
    private function compileEntry(string $name, Entry $entry, OpApply $pred, Scope $scope, array $env): Step
    {
        if ($entry instanceof DefinedOperator) {
            $definition = $entry->definition;
            return $this->expandOperator($name, $definition->params, $definition->body, $entry->scope, [], static fn () => [], $pred, $scope, $env);
        }
        if ($entry instanceof DeclaredConstant) {
            $replacement = $this->constantReplacement($name, $entry, $pred);
            $bindings = [];
            if ($replacement instanceof Expr) {
                $substitution = $entry->scope->substitutions[$name];
                $locals = $substitution->locals;
                return $this->in($this->substitutions(), fn () => $this->expand($replacement, $substitution->scope, self::environment($locals, $bindings)))
                    ->within(static fn () => $locals);
            }
            if ($replacement instanceof EntryOperator) {
                return $this->compileEntry($replacement->getName(), $replacement->entry, $pred, $scope, $env);
            }
            if ($replacement instanceof LambdaOperator) {
                $locals = $replacement->locals;
                return $this->expandOperator(
                    $replacement->getName(),
                    $replacement->params,
                    $replacement->body,
                    $replacement->scope,
                    self::environment($locals, $bindings),
                    static fn () => $locals,
                    $pred,
                    $scope,
                    $env,
                );
            }
        }
        return $this->compileTest($pred, $scope, $env);
    }

    /**
     * What a constant stands for when it is replaced by a definition: the
     * substitution of an instance (an expression, or an operator when the
     * constant has parameters) or a `<-` in the configuration.
     */
    private function constantReplacement(string $name, DeclaredConstant $entry, OpApply $pred): Expr|OperatorValue|null
    {
        $scope = $entry->scope;
        if ($scope->model !== null) {
            if ($entry->arity === 0) {
                return null;
            }
            $value = $scope->model->getConstant($name, $pred->span);
            return $value instanceof OperatorValue ? $value : null;
        }
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            return $entry->arity === 0
                ? $substitution->expr
                : $this->evaluator->toOperator($substitution->expr, $substitution->scope, $substitution->locals);
        }
        $parent = $scope->parent?->entries[$name] ?? null;
        return $parent instanceof Entry ? new EntryOperator($name, $parent) : null;
    }

    /**
     * The body of an operator, with its parameters bound to lazy arguments, and
     * its operator parameters to operators.
     *
     * @param list<OpDecl> $params
     * @param array<string, Binding|true> $bodyEnv names bound around the body
     * @param \Closure(array<string, mixed>): array<string, mixed> $bodyLocals their run-time counterparts
     * @param array<string, Binding|true> $env
     * @param CoverageFrame|null $bodyFrame where the body counts, when not in the frame of this call
     */
    private function expandOperator(string $name, array $params, Expr $body, Scope $bodyScope, array $bodyEnv, \Closure $bodyLocals, OpApply $pred, Scope $scope, array $env, ?CoverageFrame $bodyFrame = null): Step
    {
        if (count($params) !== count($pred->args)) {
            return self::fail(new TlaEvaluationError("`{$name}` takes " . count($params) . ' arguments, got ' . count($pred->args), $pred->span));
        }
        $evaluator = $this->evaluator;
        $coverage = $this->coverage;
        $frame = $this->frame;
        $passed = [];
        foreach ($params as $index => $param) {
            $arg = $pred->args[$index];
            $isName = $arg instanceof OpApply && $arg->args === [] && $arg->prefix === [] && isset($env[$arg->name]) && ($coverage === null || $param->arity > 0);
            if ($isName) {
                // Passing on a bound name passes on what it stands for.
                $bodyEnv[$param->name] = $env[$arg->name];
                $passed[$param->name] = [$arg->name, null];
                continue;
            }
            if ($param->arity > 0) {
                $bodyEnv[$param->name] = $this->operatorBinding($arg, $scope, $env);
                $passed[$param->name] = [null, $coverage === null
                    ? static fn (array $locals) => $evaluator->toOperator($arg, $scope, $locals)
                    : static fn (array $locals) => $coverage->within($frame ?? $coverage->off, static fn () => $evaluator->toOperator($arg, $scope, $locals))];
                continue;
            }
            $bodyEnv[$param->name] = Binding::expression($arg, $scope, $env, $frame);
            $passed[$param->name] = [null, $coverage === null
                ? static fn (array $locals) => new LetThunk($arg, $scope, $locals)
                : static fn (array $locals) => $coverage->within($frame ?? $coverage->off, static fn () => $evaluator->makeThunk($arg, $scope, $locals))];
        }
        $step = $this->in($bodyFrame ?? $this->callee($pred, $body), fn () => $this->expand($body, $bodyScope, $bodyEnv));
        if ($passed === []) {
            return $step->within($bodyLocals);
        }
        return $step->within(static function (array $locals) use ($bodyLocals, $passed) {
            $bound = $bodyLocals($locals);
            foreach ($passed as $param => [$name, $make]) {
                $bound[$param] = $name !== null ? $locals[$name] : $make($locals);
            }
            return $bound;
        });
    }

    /** @param array<string, Binding|true> $env */
    private function operatorBinding(Expr $arg, Scope $scope, array $env): Binding|true
    {
        if ($arg instanceof Lambda) {
            $params = array_map(static fn (string $name) => new OpDecl($name, 0, $arg->span), $arg->params);
            return Binding::operator('LAMBDA', $params, $arg->body, $scope, $env, $this->frame);
        }
        if ($arg instanceof OpApply && $arg->args === [] && !self::isDynamic($arg, $env)) {
            try {
                return Binding::entry(...[...$this->evaluator->resolve($arg, $scope, []), $this->frame]);
            } catch (TlaEvaluationError|TlaUnsupportedError) {
                // Reported when the argument is passed.
            }
        }
        return true;
    }

    /**
     * Compiles the body of a definition. One that contains itself is compiled
     * a level at a time, when a state gets there.
     *
     * @param array<string, Binding|true> $env
     */
    private function expand(Expr $body, Scope $scope, array $env): Step
    {
        $id = spl_object_id($body);
        if (isset($this->expanding[$id])) {
            $code = null;
            $isInit = $this->isInit;
            $frame = $this->frame;
            return Step::branching(function (array $locals, array $assigned, \Closure $continue) use (&$code, $body, $scope, $env, $isInit, $frame): void {
                if ($code === null) {
                    [$savedInit, $savedExpanding, $savedFrame] = [$this->isInit, $this->expanding, $this->frame];
                    $this->isInit = $isInit;
                    $this->frame = $frame;
                    $this->expanding = [];
                    try {
                        $code = $this->expand($body, $scope, $env)->toBranching();
                    } finally {
                        $this->isInit = $savedInit;
                        $this->expanding = $savedExpanding;
                        $this->frame = $savedFrame;
                    }
                }
                $code($locals, $assigned, $continue);
            });
        }
        $this->expanding[$id] = true;
        try {
            return $this->compile($body, $scope, $env);
        } finally {
            unset($this->expanding[$id]);
        }
    }

    /**
     * Compiles in another frame, with -coverage.
     *
     * @param \Closure(): Step $compile
     */
    private function in(?CoverageFrame $frame, \Closure $compile): Step
    {
        if ($frame === null) {
            return $compile();
        }
        $saved = $this->frame;
        $this->frame = $frame;
        try {
            return $compile();
        } finally {
            $this->frame = $saved;
        }
    }

    /** The frame of a call, with -coverage. */
    private function callee(Expr $call, Expr $body): ?CoverageFrame
    {
        return $this->frame === null ? null : $this->coverage?->enter($this->frame, Coverage::callKey($call->span), Coverage::key($body));
    }

    private function substitutions(): ?CoverageFrame
    {
        return $this->frame === null ? null : $this->coverage?->substitutions($this->frame);
    }

    /**
     * The names around the body of a LET, matching Evaluator::bindLet.
     *
     * @param array<string, Binding|true> $env
     * @return array<string, Binding|true>
     */
    private function letEnvironment(LetIn $let, Scope $scope, array $env): array
    {
        $recursive = [];
        $hasRecursion = false;
        foreach ($let->definitions as $definition) {
            if ($definition instanceof RecursiveDecl) {
                $hasRecursion = true;
            } elseif ($definition instanceof OperatorDef) {
                $binding = $definition->params === []
                    ? Binding::expression($definition->body, $scope, $env)
                    : Binding::operator($definition->name, $definition->params, $definition->body, $scope, $env);
                $env[$definition->name] = $binding;
                if ($hasRecursion) {
                    $recursive[] = $binding;
                }
            } elseif (isset($definition->name)) {
                $env[$definition->name] = true;
            }
        }
        foreach ($recursive as $binding) {
            $binding->env = $env;
        }
        return $env;
    }

    // Variables

    /**
     * The state variable an expression names: a variable, or a definition, LET
     * or argument that stands for one (TLC's getVar).
     *
     * @param array<string, Binding|true> $env
     * @param array<string, mixed>|null $locals run-time locals, or null while compiling
     * @throws DynamicName when it cannot be told while compiling
     */
    private function variableOf(Expr $expr, Scope $scope, array $env, ?array $locals): ?string
    {
        if ($expr instanceof Label) {
            return $this->variableOf($expr->body, $scope, $env, $locals);
        }
        if (!$expr instanceof OpApply || $expr->args !== []) {
            return null;
        }
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            $local = $env[$expr->name];
            return $local instanceof Binding && $local->isExpression()
                ? $this->variableOf($local->body, $local->scope, $local->env, $locals === null ? null : $locals[$expr->name]->locals)
                : null;
        }
        $resolved = $this->resolveName($expr, $scope, $env, $locals);
        return $resolved === null ? null : $this->variableOfEntry(...$resolved);
    }

    /**
     * @param array<string, Binding|true> $env
     * @param array<string, mixed>|null $locals
     * @return array{string, Entry}|null
     */
    private function resolveName(OpApply $expr, Scope $scope, array $env, ?array $locals): ?array
    {
        if ($locals === null && self::isDynamic($expr, $env)) {
            throw new DynamicName();
        }
        try {
            return $this->evaluator->resolve($expr, $scope, $locals ?? []);
        } catch (TlaEvaluationError) {
            return null;
        }
    }

    private function variableOfEntry(string $name, Entry $entry): ?string
    {
        if ($entry instanceof DefinedOperator) {
            return $entry->definition->params === []
                ? $this->variableOf($entry->definition->body, $entry->scope, [], [])
                : null;
        }
        if (!$entry instanceof DeclaredVariable && !($entry instanceof DeclaredConstant && $entry->arity === 0)) {
            return null;
        }
        $scope = $entry->scope;
        if ($scope->model !== null) {
            return $entry instanceof DeclaredVariable ? $name : null;
        }
        if ($this->evaluator->independent === $scope && $entry instanceof DeclaredVariable) {
            return Evaluator::independentName($entry);
        }
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            $bindings = [];
            return $this->variableOf($substitution->expr, $substitution->scope, self::environment($substitution->locals, $bindings), $substitution->locals);
        }
        $parent = $scope->parent?->entries[$name] ?? null;
        return $parent === null ? null : $this->variableOfEntry($name, $parent);
    }

    /**
     * The variable of `x'`, also through definitions and lazy arguments that
     * stand for `x'` (TLC's getPrimedVar).
     *
     * @param array<string, Binding|true> $env
     * @param array<string, mixed>|null $locals
     * @throws DynamicName when it cannot be told while compiling
     */
    private function primedVariableOf(Expr $expr, Scope $scope, array $env, ?array $locals): ?string
    {
        if ($expr instanceof Postfix && $expr->operator === "'") {
            return $this->variableOf($expr->operand, $scope, $env, $locals);
        }
        if ($expr instanceof Label) {
            return $this->primedVariableOf($expr->body, $scope, $env, $locals);
        }
        if (!$expr instanceof OpApply || $expr->args !== []) {
            return null;
        }
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            $local = $env[$expr->name];
            return $local instanceof Binding && $local->isExpression()
                ? $this->primedVariableOf($local->body, $local->scope, $local->env, $locals === null ? null : $locals[$expr->name]->locals)
                : null;
        }
        $resolved = $this->resolveName($expr, $scope, $env, $locals);
        if ($resolved === null || !$resolved[1] instanceof DefinedOperator || $resolved[1]->definition->params !== []) {
            return null;
        }
        return $this->primedVariableOf($resolved[1]->definition->body, $resolved[1]->scope, [], []);
    }

    private function what(): string
    {
        return $this->isInit ? 'initial states' : 'next states';
    }
}
