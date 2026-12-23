<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DeclaredVariable;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\LambdaOperator;
use TlaPhp\Eval\LetThunk;
use TlaPhp\Eval\OperatorValue;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\IntervalValue;
use TlaPhp\Value\Value;

/**
 * Writes an action as one PHP function that finds the successors of a state.
 *
 * It follows the rules of Check\StateGenerator, which says what an action
 * means. What comes after `\/`, `\E` or `x' \in S` is written inside it, so at
 * each place it is known which variables have a next value, and these values
 * are PHP variables. An action that does not fit is left to StateGenerator:
 * one that is too long when what follows each `\/` is written again, that
 * calls itself, or whose assigned variables depend on values.
 */
final class ActionWriter extends Writer
{
    protected const int MAX_NODES = 6000;
    protected const int MAX_REPEATED = 200;

    /** @var array<string, Piece> the next values of the variables that have one at this place, in the order they got it */
    private array $assigned = [];
    /** How many variables a complete state has. */
    private int $variables = 0;
    /** @var array<int, true> bodies being written, by object id */
    private array $expanding = [];
    /** @var array<string, true> PHP for names that stand for expressions which are only known at run time */
    private array $hidden = [];
    /** @var array<int, bool> by the id of a Local, whether its value may depend on the next state */
    private array $isPrimed = [];
    /** Whether what is being written may give several successors, or none for reasons that are not a test. */
    private bool $isBranching = false;
    /** Whether it is only written to find that out. */
    private bool $isDry = false;

    /**
     * @param array<string, mixed> $locals the names bound around the action
     * @param int $variables how many variables a complete state has
     * @return \Closure(array<string, mixed>, array<string, Value>, \Closure(array<string, Value>): void): void given
     *     the locals, the state, and what to call with each successor, possibly incomplete
     * @throws CannotWrite
     */
    public function writeAction(Expr $action, Scope $scope, array $locals, int $variables): \Closure
    {
        $this->variables = $variables;
        $visited = [];
        $env = $this->environment($locals, '$l', $visited);
        $this->satisfy($action, $scope, $env, function (): void {
            // An error in what is called has its own place.
            $this->emit('$p = null;');
            $this->emit("\$emit({$this->next()});");
            unset($this->read['states']);
        });
        return $this->load('array $l, array $s, \Closure $emit', '');
    }

    /**
     * Names bound outside, as seen while writing.
     *
     * @param array<string, mixed> $locals
     * @param string|null $code PHP for the array of them, or null when they are always the same
     * @param array<int, true> $visited
     * @return array<string, Local>
     */
    private function environment(array $locals, ?string $code, array &$visited): array
    {
        $env = [];
        foreach ($locals as $name => $local) {
            $slot = $code === null ? $this->constant($local) : "{$code}[{$this->key((string) $name)}]";
            if ($local instanceof Value) {
                $env[$name] = Local::value($code === null ? $this->known($local) : Piece::value($slot));
                continue;
            }
            if ($local instanceof EntryOperator) {
                $env[$name] = Local::entry($local->getName(), $local->entry);
                continue;
            }
            if (!($local instanceof LetThunk && $local->body instanceof Expr) && !$local instanceof LambdaOperator) {
                $env[$name] = Local::slot($slot);
                continue;
            }
            if (isset($visited[spl_object_id($local)])) {
                throw new CannotWrite();
            }
            $visited[spl_object_id($local)] = true;
            $inner = $this->environment($local->locals, $code === null ? null : "{$slot}->locals", $visited);
            unset($visited[spl_object_id($local)]);
            $id = ++$this->counter;
            $this->emit("/*:{$id}:*/");
            $env[$name] = $local instanceof LetThunk
                ? Local::expression($local->body, $local->scope, $inner, false, $id)
                : Local::operator($local->getName(), $local->params, $local->body, $local->scope, $inner, $id);
        }
        return $env;
    }

    // The states

    /**
     * Whether an expression may depend on the next state, with what the names in it stand for.
     *
     * @param array<string, Local> $env
     */
    private function mayBePrimed(Expr $expr, Scope $scope, array $env): bool
    {
        foreach (array_intersect_key($env, $this->evaluator->getNames($expr)) as $local) {
            if ($local->slot !== null || ($local->entry !== null && $this->analysis->hasPrimes($local->entry))) {
                return true;
            }
            if ($local->expr !== null && ($this->isPrimed[$local->id] ??= $this->mayBePrimed($local->expr, $local->scope, $local->env))) {
                return true;
            }
        }
        return $this->analysis->findsPrimes($expr, $scope, $env);
    }

    private function isForgotten(int $id): bool
    {
        $local = $this->locals[$id] ?? null;
        return $local === null || ($this->isPrimed[$id] ??= $this->mayBePrimed($local->expr, $local->scope, $local->env));
    }

    /**
     * The value of a name that forgetPrimed forgets gets a variable of its own:
     * a next value or the set of a loop is still used after that.
     */
    protected function expression(Local $local): Piece
    {
        $piece = parent::expression($local);
        if (!str_starts_with($piece->code, '$m') || !$this->isForgotten($local->id)) {
            return $piece;
        }
        $variable = $this->variable('t');
        $this->emit("{$variable} = {$piece->code};");
        if ($piece->kind === Piece::RANGE) {
            $high = $this->variable('t');
            $this->emit("{$high} = {$piece->high};");
            $copy = Piece::range($variable, $high, $piece->constant);
        } else {
            $copy = match ($piece->kind) {
                Piece::INT => Piece::int($variable),
                Piece::BOOL => Piece::bool($variable),
                default => Piece::value($variable, $piece->class),
            };
        }
        return $this->read["m{$local->id}"] = $copy;
    }

    /**
     * Forgets the values kept for names that depend on the next state: another
     * branch may give its variables other values.
     */
    private function forgetPrimed(): void
    {
        foreach ($this->kept as $id => $_) {
            if ($this->isForgotten($id)) {
                $this->emit("\$m{$id} = null;");
                unset($this->read["m{$id}"]);
            }
        }
    }

    protected function prologue(): string
    {
        return '';
    }

    /** PHP for the next state as far as it is known. */
    private function next(): string
    {
        return '[' . $this->items($this->assigned) . ']';
    }

    protected function goOutward(): void
    {
        parent::goOutward();
        // In the next state, primed does it for all its code.
        if (!$this->isNext && !isset($this->read['states'])) {
            $this->emit("\$e->setStates(\$s, {$this->next()});");
            $this->read['states'] = Piece::bool('true');
        }
    }

    protected function readState(string $name, Span $span): Piece
    {
        if (!$this->isNext) {
            return parent::readState($name, $span);
        }
        if (isset($this->assigned[$name])) {
            return $this->assigned[$name];
        }
        $this->emit("\$e->failVariable({$this->constant($name)}, {$this->constant($span)}, true);");
        return Piece::value('$c[0]');
    }

    protected function needNext(TlaEvaluationError $error): void
    {
        // There is one in an action, though not all its variables have a value.
    }

    protected function apart(Expr $expr, Scope $scope, array $env): Piece
    {
        throw new CannotWrite();
    }

    // Predicates

    /**
     * Writes code that runs what `then` writes for each way to satisfy a
     * predicate; as StateGenerator::compile.
     *
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfy(Expr $pred, Scope $scope, array $env, \Closure $then): void
    {
        if (++$this->nodes > self::MAX_NODES) {
            throw new CannotWrite();
        }
        // Once every variable has a value, what is left is only true or false: as
        // in TLC, `\/` and `\E` do not give the same state again.
        if (!$this->isDry && count($this->assigned) === $this->variables
            && $this->tryOut(fn (\Closure $nothing) => $this->satisfyPredicate($pred, $scope, $env, $nothing))[0]) {
            $this->isBranching = true;
            $this->when($this->condition($pred, $scope, $env), $then);
            return;
        }
        $this->satisfyPredicate($pred, $scope, $env, $then);
    }

    /**
     * Writes something without keeping it.
     *
     * @param \Closure(\Closure(): void): void $write
     * @return array{bool, bool} whether it branches, and whether it gives values to variables
     */
    private function tryOut(\Closure $write): array
    {
        $saved = [$this->isBranching, $this->isDry, $this->nodes, $this->assigned, $this->read, $this->kept, $this->repeated, $this->isOutward];
        $this->isBranching = false;
        $this->isDry = true;
        $count = count($this->assigned);
        $assigns = false;
        $then = function () use ($count, &$assigns): void {
            $assigns = $assigns || count($this->assigned) !== $count;
        };
        $this->capture(static fn () => $write($then));
        $isBranching = $this->isBranching;
        [$this->isBranching, $this->isDry, $this->nodes, $this->assigned, $this->read, $this->kept, $this->repeated, $this->isOutward] = $saved;
        return [$isBranching, $assigns];
    }

    /** Writes code after which the evaluator may be in other states, and that may not run. */
    private function branch(\Closure $write): void
    {
        $this->maybe($write);
        unset($this->read['states']);
    }

    /** @param \Closure(): void $then */
    private function when(string $condition, \Closure $then): void
    {
        $this->emit("if ({$condition}) {");
        $this->branch($then);
        $this->emit('}');
    }

    /**
     * @param \Closure(): void $then
     * @param \Closure(): void $else
     */
    private function either(string $condition, \Closure $then, \Closure $else): void
    {
        $this->emit("if ({$condition}) {");
        $this->branch($then);
        $this->emit('} else {');
        $this->branch($else);
        $this->emit('}');
    }

    /**
     * PHP for whether an expression holds, which must be a boolean.
     *
     * @param array<string, Local> $env
     */
    private function condition(Expr $expr, Scope $scope, array $env): string
    {
        $piece = $this->value($expr, $scope, $env);
        if ($piece->kind === Piece::BOOL) {
            return $piece->code;
        }
        $piece = $this->hold($piece);
        $variable = $this->variable('b');
        $this->emit("{$variable} = {$this->box($piece)} === \$c[0] || Runtime::holds({$this->box($piece)}, {$this->constant($expr->span)});");
        return $variable;
    }

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyPredicate(Expr $pred, Scope $scope, array $env, \Closure $then): void
    {
        switch ($pred::class) {
            case Junction::class:
                $this->satisfyJunction($pred->operator, $pred->items, $scope, $env, $then);
                return;
            case Binary::class:
                switch ($pred->operator) {
                    case '/\\':
                    case '\/':
                        $this->satisfyJunction($pred->operator, [$pred->left, $pred->right], $scope, $env, $then);
                        return;
                    case '=>':
                        $this->either($this->condition($pred->left, $scope, $env), fn () => $this->satisfy($pred->right, $scope, $env, $then), $then);
                        return;
                    case '\cdot':
                        throw new CannotWrite();
                    case '=':
                    case '\in':
                    case '\subseteq':
                        $variable = $this->primedVariableOf($pred->left, $scope, $env);
                        if ($variable !== null) {
                            $this->assign($variable, $pred, $scope, $env, $then);
                            return;
                        }
                }
                break;
            case Quantified::class:
                if ($pred->bounds !== [] && $pred->quantifier === '\E') {
                    $this->satisfySome($pred, $scope, $env, $then);
                    return;
                }
                if ($pred->bounds !== [] && $pred->quantifier === '\A') {
                    $this->satisfyAll($pred, $scope, $env, $then);
                    return;
                }
                break;
            case IfThenElse::class:
                $this->either(
                    $this->condition($pred->condition, $scope, $env),
                    fn () => $this->satisfy($pred->then, $scope, $env, $then),
                    fn () => $this->satisfy($pred->else, $scope, $env, $then),
                );
                return;
            case CaseExpr::class:
                $this->satisfyCase($pred, 0, $scope, $env, $then);
                return;
            case LetIn::class:
                $this->satisfy($pred->body, $scope, $this->letEnvironment($pred, $scope, $env), $then);
                return;
            case Label::class:
                $this->satisfy($pred->body, $scope, $env, $then);
                return;
            case Unary::class:
                if ($pred->operator === 'UNCHANGED') {
                    $this->satisfyUnchanged($pred->operand, $scope, $env, $then);
                    return;
                }
                break;
            case BoxAction::class:
                $this->isBranching = true;
                $this->branch(fn () => $this->satisfy($pred->action, $scope, $env, $then));
                $this->branch(fn () => $this->satisfyUnchanged($pred->subscript, $scope, $env, $then));
                return;
            case AngleAction::class:
                $this->satisfy($pred->action, $scope, $env, fn () => $this->when('!(' . $this->unchanged($pred->subscript, $scope, $env, $pred->subscript->span) . ')', $then));
                return;
            case OpApply::class:
                $this->satisfyCall($pred, $scope, $env, $then);
                return;
        }
        $this->when($this->condition($pred, $scope, $env), $then);
    }

    /**
     * @param list<Expr> $items
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyJunction(string $operator, array $items, Scope $scope, array $env, \Closure $then): void
    {
        if ($operator === '\/') {
            $this->isBranching = true;
            foreach ($items as $item) {
                $this->branch(fn () => $this->satisfy($item, $scope, $env, $then));
            }
            return;
        }
        $first = array_shift($items);
        $this->satisfy($first, $scope, $env, $items === [] ? $then : fn () => $this->satisfyJunction($operator, $items, $scope, $env, $then));
    }

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyCase(CaseExpr $pred, int $index, Scope $scope, array $env, \Closure $then): void
    {
        if (isset($pred->arms[$index])) {
            $this->either(
                $this->condition($pred->arms[$index]->condition, $scope, $env),
                fn () => $this->satisfy($pred->arms[$index]->value, $scope, $env, $then),
                fn () => $this->satisfyCase($pred, $index + 1, $scope, $env, $then),
            );
        } elseif ($pred->other !== null) {
            $this->satisfy($pred->other, $scope, $env, $then);
        } else {
            $this->fail(new TlaEvaluationError('In computing next states, TLC encountered a CASE with no conditions true.', $pred->span));
        }
    }

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfySome(Quantified $pred, Scope $scope, array $env, \Closure $then): void
    {
        $this->isBranching = true;
        $sets = [];
        foreach ($pred->bounds as $bound) {
            $sets[] = $this->boundSet($bound, $scope, $env, true);
        }
        // An element later, the evaluator may be in other states.
        unset($this->read['states']);
        $this->loops($pred->bounds, $sets, $env, fn (array $inner) => $this->satisfy($pred->body, $scope, $inner, $then));
        unset($this->read['states']);
    }

    /**
     * `\A` is a test, unless its body gives values to variables.
     *
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyAll(Quantified $pred, Scope $scope, array $env, \Closure $then): void
    {
        foreach ($pred->bounds as $bound) {
            if ($bound->isTuple) {
                throw new CannotWrite();
            }
        }
        $sets = [];
        foreach ($pred->bounds as $bound) {
            $sets[] = $this->boundSet($bound, $scope, $env, true);
        }
        unset($this->read['states']);
        [$isBranching, $assigns] = $this->tryOut(function (\Closure $nothing) use ($pred, $sets, $scope, $env): void {
            $this->loops($pred->bounds, $sets, $env, fn (array $inner) => $this->satisfy($pred->body, $scope, $inner, $nothing));
        });
        if ($isBranching || $assigns) {
            throw new CannotWrite();
        }
        $all = $this->variable('b');
        $this->emit("{$all} = true;");
        $this->loops($pred->bounds, $sets, $env, function (array $inner, int $loops) use ($pred, $scope, $all): void {
            $holds = $this->variable('b');
            $this->emit("{$holds} = false;");
            $this->satisfy($pred->body, $scope, $inner, fn () => $this->emit("{$holds} = true;"));
            $this->emit("if (!{$holds}) {");
            $this->emit("{$all} = false;");
            $this->emit("break {$loops};");
            $this->emit('}');
        });
        unset($this->read['states']);
        $this->when($all, $then);
    }

    /**
     * The names around the body of a LET, some of which only bindLet can make.
     *
     * @param array<string, Local> $env
     * @return array<string, Local>
     */
    private function letEnvironment(LetIn $pred, Scope $scope, array $env): array
    {
        $env = $this->let($pred, $scope, $env);
        foreach ($pred->definitions as $definition) {
            if ($definition instanceof OperatorDef && $env[$definition->name]->slot !== null) {
                $this->hidden[$env[$definition->name]->slot] = true;
            }
        }
        return $env;
    }

    /** What a name stands for; not one that StateGenerator can look through and this cannot. */
    private function see(Local $local): Local
    {
        return $local->slot !== null && isset($this->hidden[$local->slot]) ? throw new CannotWrite() : $local;
    }

    // Definitions

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyCall(OpApply $pred, Scope $scope, array $env, \Closure $then): void
    {
        if ($pred->prefix === [] && isset($env[$pred->name])) {
            $local = $this->see($env[$pred->name]);
            if ($local->entry !== null) {
                $this->satisfyEntry($local->name, $local->entry, $pred, $scope, $env, $then);
            } elseif ($local->params !== null) {
                $this->expandOperator($local->name, $local->params, $local->expr, $local->scope, $local->env, $pred, $scope, $env, $then);
            } elseif ($local->expr !== null && $pred->args === []) {
                $this->expand($local->expr, $local->scope, $local->env, $then);
            } else {
                $this->when($this->condition($pred, $scope, $env), $then);
            }
            return;
        }
        if ($this->isDynamic($pred, $env)) {
            throw new CannotWrite();
        }
        try {
            [$name, $entry] = $this->evaluator->resolve($pred, $scope, []);
        } catch (TlaEvaluationError|TlaUnsupportedError $error) {
            $this->fail($error);
            return;
        }
        $this->satisfyEntry($name, $entry, $pred, $scope, $env, $then);
    }

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyEntry(string $name, Entry $entry, OpApply $pred, Scope $scope, array $env, \Closure $then): void
    {
        if ($entry instanceof DefinedOperator) {
            $this->expandOperator($name, $entry->definition->params, $entry->definition->body, $entry->scope, [], $pred, $scope, $env, $then);
            return;
        }
        if ($entry instanceof DeclaredConstant && ($entry->scope->model === null || $entry->arity > 0)) {
            $this->satisfyConstant($name, $entry, $pred, $scope, $env, $then);
            return;
        }
        $this->when($this->condition($pred, $scope, $env), $then);
    }

    /**
     * A constant that a WITH or the configuration may replace with an action,
     * as StateGenerator::constantReplacement.
     *
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyConstant(string $name, DeclaredConstant $entry, OpApply $pred, Scope $scope, array $env, \Closure $then): void
    {
        $substitution = $entry->scope->model === null ? $entry->scope->substitutions[$name] ?? null : null;
        $visited = [];
        if ($substitution !== null && $entry->arity === 0) {
            $this->expand($substitution->expr, $substitution->scope, $this->environment($substitution->locals, null, $visited), $then);
            return;
        }
        $parent = $entry->scope->parent?->entries[$name] ?? null;
        try {
            $operator = match (true) {
                $entry->scope->model !== null => $entry->scope->model->getConstant($name, $pred->span),
                $substitution !== null => $this->evaluator->toOperator($substitution->expr, $substitution->scope, $substitution->locals),
                default => $parent === null ? null : new EntryOperator($name, $parent),
            };
        } catch (TlaEvaluationError|TlaUnsupportedError) {
            throw new CannotWrite();
        }
        if ($operator instanceof EntryOperator) {
            $this->satisfyEntry($operator->getName(), $operator->entry, $pred, $scope, $env, $then);
        } elseif ($operator instanceof LambdaOperator) {
            $inner = $this->environment($operator->locals, null, $visited);
            $this->expandOperator($operator->getName(), $operator->params, $operator->body, $operator->scope, $inner, $pred, $scope, $env, $then);
        } else {
            $this->when($this->condition($pred, $scope, $env), $then);
        }
    }

    /**
     * @param list<OpDecl> $params
     * @param array<string, Local> $bodyEnv
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function expandOperator(string $name, array $params, Expr $body, Scope $bodyScope, array $bodyEnv, OpApply $pred, Scope $scope, array $env, \Closure $then): void
    {
        if (count($params) !== count($pred->args)) {
            $this->fail(new TlaEvaluationError("`{$name}` takes " . count($params) . ' arguments, got ' . count($pred->args), $pred->span));
            return;
        }
        foreach ($params as $index => $param) {
            $bodyEnv[$param->name] = $param->arity > 0
                ? $this->bindOperator($pred->args[$index], $scope, $env) ?? throw new CannotWrite()
                : $this->bind($pred->args[$index], $scope, $env);
        }
        $this->expand($body, $bodyScope, $bodyEnv, $then);
    }

    /**
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function expand(Expr $body, Scope $scope, array $env, \Closure $then): void
    {
        $id = spl_object_id($body);
        if (isset($this->expanding[$id])) {
            throw new CannotWrite();
        }
        $outside = $this->expanding;
        $this->expanding[$id] = true;
        $this->satisfy($body, $scope, $env, function () use ($outside, $then): void {
            // What follows the call is not inside the body.
            $inside = $this->expanding;
            $this->expanding = $outside;
            $then();
            $this->expanding = $inside;
        });
        $this->expanding = $outside;
    }

    // Assignments

    /**
     * Writes what follows with a next value for a variable.
     *
     * @param \Closure(): void $then
     */
    private function with(string $variable, Piece $value, \Closure $then): void
    {
        $assigned = $this->assigned;
        $this->assigned[$variable] = $value;
        unset($this->read['states'], $this->read["n {$variable}"]);
        $then();
        $this->forgetPrimed();
        unset($this->read['states'], $this->read["n {$variable}"]);
        $this->assigned = $assigned;
    }

    /**
     * `x' = e`, `x' \in S`, `x' \subseteq S`
     *
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function assign(string $variable, Binary $pred, Scope $scope, array $env, \Closure $then): void
    {
        if ($pred->operator === '=') {
            $value = $this->hold($this->value($pred->right, $scope, $env));
            if (isset($this->assigned[$variable])) {
                $this->when($this->equal($this->assigned[$variable], $value), $then);
                return;
            }
            $this->with($variable, $value, $then);
            return;
        }
        $this->isBranching = true;
        $set = $this->set($pred->right, $scope, $env);
        if ($pred->operator === '\subseteq') {
            $set = $this->hold(Piece::value("new PowerSetValue({$this->box($set)})", \TlaPhp\Value\PowerSetValue::class));
        }
        if (isset($this->assigned[$variable])) {
            $this->when($this->member($this->assigned[$variable], $set), $then);
            return;
        }
        if ($set->kind === Piece::VALUE && $set->class !== EnumSetValue::class && $set->class !== IntervalValue::class) {
            $error = new TlaEvaluationError('In computing next states, the right side of \IN is not enumerable.', $pred->span);
            $this->emit("if (!{$set->code}->isFinite()) {");
            $this->fail($error);
            $this->emit('}');
        }
        unset($this->read['states']);
        $this->branch(function () use ($set, $variable, $then): void {
            $this->with($variable, $this->loop($set), $then);
        });
        $this->emit('}');
    }

    /**
     * `UNCHANGED e`, as StateGenerator::compileUnchanged.
     *
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyUnchanged(Expr $expr, Scope $scope, array $env, \Closure $then): void
    {
        if (++$this->nodes > self::MAX_NODES) {
            throw new CannotWrite();
        }
        $variable = $this->variableOf($expr, $scope, $env);
        if ($variable !== null) {
            $value = $this->read["s {$variable}"] ??= $this->readState($variable, $expr->span);
            if (isset($this->assigned[$variable])) {
                $this->when($this->equal($this->assigned[$variable], $value), $then);
                return;
            }
            $this->with($variable, $value, $then);
            return;
        }
        if ($expr instanceof Tuple) {
            $this->satisfyUnchangedAll($expr->elements, $scope, $env, $then);
            return;
        }
        if ($expr instanceof OpApply && $expr->args === []) {
            $local = $expr->prefix === [] ? ($env[$expr->name] ?? null) : null;
            if ($local !== null && $this->see($local)->isExpression()) {
                $this->satisfyUnchanged($local->expr, $local->scope, $local->env, $then);
                return;
            }
            if ($local === null) {
                try {
                    [, $entry] = $this->evaluator->resolve($expr, $scope, []);
                } catch (TlaEvaluationError $error) {
                    $this->fail($error);
                    return;
                }
                $inner = $this->lookInside($expr->name, $entry);
                if ($inner !== null) {
                    $this->satisfyUnchanged(...[...$inner, $then]);
                    return;
                }
            }
        }
        $this->when($this->unchanged($expr, $scope, $env, $expr->span), $then);
    }

    /**
     * @param list<Expr> $elements
     * @param array<string, Local> $env
     * @param \Closure(): void $then
     */
    private function satisfyUnchangedAll(array $elements, Scope $scope, array $env, \Closure $then): void
    {
        if ($elements === []) {
            $then();
            return;
        }
        $first = array_shift($elements);
        $this->satisfyUnchanged($first, $scope, $env, fn () => $this->satisfyUnchangedAll($elements, $scope, $env, $then));
    }

    /**
     * The expression that a definition or a declared name of an instance stands for.
     *
     * @return array{Expr, Scope, array<string, Local>}|null
     */
    private function lookInside(string $name, Entry $entry): ?array
    {
        $entry = self::outermost($name, $entry);
        if ($entry instanceof DefinedOperator && $entry->definition->params === []) {
            return [$entry->definition->body, $entry->scope, []];
        }
        if (($entry instanceof DeclaredVariable || $entry instanceof DeclaredConstant) && $entry->scope->model === null) {
            $substitution = $entry->scope->substitutions[$name] ?? null;
            if ($substitution !== null) {
                $visited = [];
                return [$substitution->expr, $substitution->scope, $this->environment($substitution->locals, null, $visited)];
            }
        }
        return null;
    }

    /** What a declared name of an instance without a WITH for it is: that name where the instance is. */
    private static function outermost(string $name, Entry $entry): Entry
    {
        while (($entry instanceof DeclaredVariable || $entry instanceof DeclaredConstant) && $entry->scope->model === null
            && !isset($entry->scope->substitutions[$name]) && isset($entry->scope->parent?->entries[$name])) {
            $entry = $entry->scope->parent->entries[$name];
        }
        return $entry;
    }

    // Variables

    /**
     * The state variable that an expression names, as StateGenerator::variableOf.
     *
     * @param array<string, Local> $env
     */
    private function variableOf(Expr $expr, Scope $scope, array $env): ?string
    {
        if ($expr instanceof Label) {
            return $this->variableOf($expr->body, $scope, $env);
        }
        if (!$expr instanceof OpApply || $expr->args !== []) {
            return null;
        }
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            $local = $this->see($env[$expr->name]);
            return $local->isExpression() ? $this->variableOf($local->expr, $local->scope, $local->env) : null;
        }
        $entry = $this->resolveName($expr, $scope, $env);
        return $entry === null ? null : $this->variableOfEntry($expr->name, $entry);
    }

    /** @param array<string, Local> $env */
    private function resolveName(OpApply $expr, Scope $scope, array $env): ?Entry
    {
        if ($this->isDynamic($expr, $env)) {
            throw new CannotWrite();
        }
        try {
            return $this->evaluator->resolve($expr, $scope, [])[1];
        } catch (TlaEvaluationError) {
            return null;
        }
    }

    private function variableOfEntry(string $name, Entry $entry): ?string
    {
        $entry = self::outermost($name, $entry);
        if ($entry instanceof DeclaredVariable && $entry->scope->model !== null) {
            return $name;
        }
        if ($entry instanceof DeclaredConstant && $entry->arity > 0) {
            return null;
        }
        $inner = $this->lookInside($name, $entry);
        return $inner === null ? null : $this->variableOf(...$inner);
    }

    /**
     * The variable of `x'`, as StateGenerator::primedVariableOf.
     *
     * @param array<string, Local> $env
     */
    private function primedVariableOf(Expr $expr, Scope $scope, array $env): ?string
    {
        if ($expr instanceof Postfix && $expr->operator === "'") {
            return $this->variableOf($expr->operand, $scope, $env);
        }
        if ($expr instanceof Label) {
            return $this->primedVariableOf($expr->body, $scope, $env);
        }
        if (!$expr instanceof OpApply || $expr->args !== []) {
            return null;
        }
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            $local = $this->see($env[$expr->name]);
            return $local->isExpression() ? $this->primedVariableOf($local->expr, $local->scope, $local->env) : null;
        }
        $entry = $this->resolveName($expr, $scope, $env);
        return $entry instanceof DefinedOperator && $entry->definition->params === []
            ? $this->primedVariableOf($entry->definition->body, $entry->scope, [])
            : null;
    }
}
