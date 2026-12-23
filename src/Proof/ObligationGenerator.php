<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\BuiltinOperator;
use TlaPhp\Eval\DefinedFunction;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\NamedInstance;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Proof\Citations;
use TlaPhp\Syntax\Ast\Proof\NewSymbol;
use TlaPhp\Syntax\Ast\Proof\Proof;
use TlaPhp\Syntax\Ast\Proof\Sequent;
use TlaPhp\Syntax\Ast\Proof\Step;
use TlaPhp\Syntax\Ast\Proof\StepName;
use TlaPhp\Syntax\Ast\Proof\UseUnit;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Span;

/**
 * Reads the proofs of a module and lists what must be true for them to be
 * right, following the rules of the TLA+ proof language: what each step
 * assumes and proves, and which facts and definitions it may use.
 */
final class ObligationGenerator
{
    /** Definitions of TLAPS that name a way to prove something, with what they ask of this prover. */
    private const array TEMPORAL_METHODS = ['PTL', 'LS4', 'PropositionalTemporalLogic'];

    public readonly Elaborator $elaborator;
    private readonly Scope $scope;
    /** @var list<Obligation> */
    private array $obligations = [];
    /** @var array<string, Fact|string> theorems of the module proved before the point reached, or why one cannot be used */
    private array $theorems = [];
    private string $theorem = '';

    public function __construct(private readonly Model $model)
    {
        $this->elaborator = new Elaborator($model);
        $this->scope = $model->root;
    }

    /** @return list<Obligation> */
    public function generate(): array
    {
        $context = new Context();
        foreach ($this->scope->assumptions as [$assumption, $scope]) {
            if ($assumption->name === null) {
                $context->usable[] = new Fact($this->elaborator->formula($assumption->body, $scope, []), true);
            }
        }
        $count = 0;
        foreach ($this->model->module->units as $unit) {
            if ($unit instanceof UseUnit) {
                $this->theorem = $unit->isHide ? 'HIDE' : 'USE';
                $this->use($context, $unit->citations, $unit->isHide, $unit->span, '');
            } elseif ($unit instanceof Theorem && $unit->sequent !== null) {
                $count++;
                $this->theorem = $unit->name ?? "theorem {$count}";
                $this->proveTheorem($unit, clone $context);
            }
        }
        return $this->obligations;
    }

    private function proveTheorem(Theorem $theorem, Context $context): void
    {
        $name = $theorem->name ?? "{$theorem->span}";
        try {
            $inner = clone $context;
            [$fact, $assumed] = $this->enter($theorem->sequent, $inner);
        } catch (TlaError $error) {
            $this->theorems[$name] = $error->getMessage();
            $this->report($theorem->span, '', $error->getMessage());
            return;
        }
        array_push($inner->usable, ...$assumed);
        $this->prove($inner, $theorem->proof, $theorem->span, '');
        // Only now: a theorem cannot prove itself.
        $this->theorems[$name] = $fact;
    }

    private function report(Span $span, string $step, string $problem, bool $isOmitted = false): void
    {
        $this->obligations[] = new Obligation(trim("{$this->theorem} {$step}"), $span, [], null, $problem, $isOmitted);
    }

    /**
     * Assumes what a sequent assumes and takes its goal. Returns the fact that
     * the sequent is once proved, and what it assumes; assumptions about new
     * symbols (`NEW x \in S`) are already usable.
     *
     * @return array{Fact, list<Fact>}
     */
    private function enter(Sequent $sequent, Context $context): array
    {
        $isValid = $context->isLasting;
        $assumed = [];
        [$constants, $operators, $formulas] = $this->introduce($sequent, $context, $assumed);
        $goal = $context->goal = $this->elaborator->formula($sequent->goal, $this->scope, $context->names);
        return [$this->close($constants, $operators, $formulas, $goal, $isValid), $assumed];
    }

    /**
     * @param list<Fact> $assumed
     * @return array{list<Term>, array<string, int>, list<Term>|null}
     */
    private function introduce(Sequent $sequent, Context $context, array &$assumed, ?Scope $scope = null): array
    {
        $scope ??= $this->scope;
        $constants = [];
        $operators = [];
        $formulas = [];
        foreach ($sequent->assumptions as $assumption) {
            if ($assumption instanceof NewSymbol) {
                $name = $assumption->symbol->name;
                $set = $assumption->set === null ? null : $this->elaborator->value($assumption->set, $scope, $context->names);
                if ($assumption->kind === 'CONSTANT' && $assumption->symbol->arity === 0) {
                    $constants[] = $context->names[$name] = $symbol = $this->elaborator->fresh($name);
                } else {
                    $level = match ($assumption->kind) {
                        'CONSTANT' => 0,
                        'VARIABLE', 'STATE' => 1,
                        'ACTION' => 2,
                        'TEMPORAL' => 3,
                    };
                    $symbol = $level . $this->elaborator->fresh($name)->name;
                    $operators[$symbol] = $level;
                    $symbol = $assumption->symbol->arity === 0
                        ? Term::make('opr', [], $symbol)
                        : new Operator($assumption->symbol->arity, static fn (array $args): Term => Term::make('opr', $args, $symbol));
                    $context->names[$name] = $symbol;
                }
                if ($set !== null && $symbol instanceof Term) {
                    $member = Term::make('in', [$symbol, $set]);
                    if ($formulas !== null) {
                        $formulas[] = $member;
                    }
                    $context->usable[] = $context->assume($member);
                }
                continue;
            }
            if ($assumption->assumptions !== []) {
                $inner = clone $context;
                $ignored = [];
                [$innerConstants, $innerOperators, $innerFormulas] = $this->introduce($assumption, $inner, $ignored, $scope);
                $goal = $this->elaborator->formula($assumption->goal, $scope, $inner->names);
                $fact = $this->close($innerConstants, $innerOperators, $innerFormulas, $goal, false);
                $assumed[] = $fact;
                $context->isLasting = $context->isLasting && $fact->formula?->level === 0;
                if ($formulas === null || $fact->formula === null) {
                    $formulas = null;
                } else {
                    $formulas[] = $fact->formula;
                }
                continue;
            }
            $formula = $this->elaborator->formula($assumption->goal, $scope, $context->names);
            if ($formulas !== null) {
                $formulas[] = $formula;
            }
            $assumed[] = $context->assume($formula);
        }
        return [$constants, $operators, $formulas];
    }

    /**
     * The fact that a sequent is, seen from outside.
     *
     * @param list<Term> $constants
     * @param array<string, int> $operators
     * @param list<Term>|null $assumptions null when one cannot be said by a formula
     */
    private function close(array $constants, array $operators, ?array $assumptions, Term $goal, bool $isValid): Fact
    {
        if ($assumptions === null) {
            return new Fact(null, $isValid);
        }
        if ($operators !== []) {
            return new Fact(null, $isValid, new Schema($constants, $operators, $assumptions, $goal));
        }
        $formula = Term::implies(Term::and($assumptions), $goal);
        foreach (array_reverse($constants) as $constant) {
            $formula = Term::bind('forall', $constant, $formula);
        }
        // Constants also say something as a schema: the goal may give their values where no pattern does.
        return new Fact($formula, $isValid, $constants === [] ? null : new Schema($constants, [], $assumptions, $goal));
    }

    /** Lists what a proof of the context's goal needs. */
    private function prove(Context $context, ?Proof $proof, Span $span, string $step): void
    {
        if ($proof === null || $proof->kind === Proof::OMITTED) {
            $this->report($span, $step, $proof === null ? 'no proof is given' : 'the proof is OMITTED', $proof !== null);
            return;
        }
        if ($proof->kind === Proof::OBVIOUS) {
            $this->oblige($context, $context->usable, $context->visible, $context->goal, $span, $step);
            return;
        }
        if ($proof->kind === Proof::BY) {
            $inner = clone $context;
            $isTemporal = $this->use($inner, $proof->citations, false, $span, $step);
            if ($isTemporal !== null) {
                $this->oblige($inner, $inner->usable, $inner->visible, $context->goal, $span, $step, $isTemporal);
            }
            return;
        }
        $context = clone $context;
        foreach ($proof->steps as $inner) {
            try {
                $this->proveStep($context, $inner);
            } catch (TlaError $error) {
                $this->report($inner->span, $inner->name ?? "<{$inner->level}>", preg_replace('/^\S+:\d+:\d+: /', '', $error->getMessage()));
                if ($inner->name !== null) {
                    $context->steps[$inner->name] = "step {$inner->name} was not understood";
                }
                if (in_array($inner->kind, ['TAKE', 'HAVE', 'WITNESS', 'SUFFICES', 'DEFINE', 'PICK'], true)) {
                    // The steps after it mean nothing without it.
                    return;
                }
            }
        }
    }

    /**
     * @param list<Fact> $facts
     * @param array<string, true> $visible
     */
    private function oblige(Context $context, array $facts, array $visible, Term $goal, Span $span, string $step, bool $isTemporal = false): void
    {
        $done = [];
        $goal = $this->elaborator->unfold($goal, $visible, $done);
        $used = [];
        $known = [];
        foreach ($facts as $fact) {
            if ($fact->formula !== null) {
                $formula = $this->elaborator->unfold($fact->formula, $visible, $done);
                $used[$formula->id . ($fact->isValid ? '' : 'now')] = new Fact($formula, $fact->isValid);
                array_push($known, ...($formula->op === 'and' ? $formula->args : [$formula]));
            }
        }
        foreach ($facts as $fact) {
            // What a schema proves is unified with the goal and with the goals inside it.
            $schema = $fact->schema?->map(function (Term $term) use ($visible, &$done): Term {
                return $this->elaborator->unfold($term, $visible, $done);
            });
            foreach ($schema?->instantiate($goal, $known) ?? [] as $instance) {
                $used[$instance->id . ($fact->isValid ? '' : 'now')] = new Fact($instance, $fact->isValid);
            }
        }
        $this->obligations[] = new Obligation(trim("{$this->theorem} {$step}"), $span, array_values($used), $goal, isTemporal: $isTemporal, expandsEnabled: $context->expandsEnabled);
    }

    private function proveStep(Context $context, Step $step): void
    {
        $name = $step->name ?? "<{$step->level}>";
        // `@` is the right side of the step just before, as in `<1>1. a = b  <1>2. @ = c`.
        $names = $context->names;
        unset($context->names['@']);
        switch ($step->kind) {
            case 'QED':
                $this->prove($context, $step->proof, $step->span, $name);
                return;
            case 'ASSERT':
                $inner = clone $context;
                $inner->names = $names;
                [$fact, $assumed] = $this->enter($step->sequent, $inner);
                $this->proveInside($inner, $assumed, $step, $name);
                $this->remember($context, $step->name, [$fact]);
                if ($step->sequent->assumptions === []) {
                    if ($step->name !== null) {
                        $context->names[$step->name] = $this->elaborator->formula($step->sequent->goal, $this->scope, $names);
                    }
                    if ($step->sequent->goal instanceof Binary) {
                        $context->names['@'] = $this->elaborator->value($step->sequent->goal->right, $this->scope, $names);
                    }
                }
                return;
            case 'CASE':
                $inner = clone $context;
                $case = $this->elaborator->formula($step->expressions[0], $this->scope, $context->names);
                $assumed = [$inner->assume($case)];
                $this->proveInside($inner, $assumed, $step, $name);
                $this->remember($context, $step->name, [new Fact(Term::implies($case, $context->goal), $context->isLasting)]);
                return;
            case 'SUFFICES':
                $inner = clone $context;
                [$fact, $assumed] = $this->enter($step->sequent, $inner);
                $outer = clone $context;
                $outer->usable[] = $fact;
                if ($step->name !== null) {
                    $outer->steps[$step->name] = [$fact];
                }
                $this->prove($outer, $step->proof, $step->span, $name);
                $context->names = $inner->names;
                $context->usable = $inner->usable;
                $context->goal = $inner->goal;
                $context->isLasting = $inner->isLasting;
                $this->remember($context, $step->name, $assumed);
                return;
            case 'HAVE':
                $this->have($context, $step, $name);
                return;
            case 'TAKE':
                $this->take($context, $step);
                return;
            case 'WITNESS':
                $this->witness($context, $step, $name);
                return;
            case 'PICK':
                $this->pick($context, $step, $name);
                return;
            case 'DEFINE':
                $context->names = $this->elaborator->define($step->definitions, $this->scope, $context->names);
                return;
            case 'USE':
            case 'HIDE':
                $this->use($context, $step->citations, $step->kind === 'HIDE', $step->span, $name);
                return;
        }
        throw new TlaUnsupportedError("{$step->kind} is not supported inside a proof", $step->span);
    }

    /**
     * Proves a step whose assumptions its own proof cites by the step's name.
     *
     * @param list<Fact> $assumed
     */
    private function proveInside(Context $context, array $assumed, Step $step, string $name): void
    {
        if ($step->name !== null) {
            $context->steps[$step->name] = $assumed;
        }
        if ($step->name === null || ($step->proof !== null && $step->proof->kind !== Proof::STEPS)) {
            array_push($context->usable, ...$assumed);
        }
        $this->prove($context, $step->proof, $step->span, $name);
    }

    /** @param list<Fact> $facts */
    private function remember(Context $context, ?string $name, array $facts): void
    {
        if ($name === null) {
            array_push($context->usable, ...$facts);
        } else {
            $context->steps[$name] = $facts;
        }
    }

    private function getGoal(Context $context): Term
    {
        $done = [];
        return $this->elaborator->unfold($context->goal, $context->visible, $done);
    }

    private function have(Context $context, Step $step, string $name): void
    {
        $formula = $this->elaborator->formula($step->expressions[0], $this->scope, $context->names);
        $goal = $this->getGoal($context);
        $parts = $goal->op === 'or' ? $goal->args : [];
        $negated = [Term::not($formula)->id => true];
        foreach ($formula->op === 'and' ? [] : [$formula] as $part) {
            $negated[Term::not($part)->id] = true;
        }
        $rest = array_values(array_filter($parts, static fn (Term $part) => !isset($negated[$part->id])));
        if (count($rest) === count($parts)) {
            // The assumption is written in another way: it must follow from that of the goal.
            if (count($parts) < 2) {
                throw new TlaUnsupportedError('HAVE needs a goal of the form P => Q', $step->span);
            }
            $assumption = Term::not($parts[0]);
            $rest = array_slice($parts, 1);
            $this->oblige($context, [...$context->usable, new Fact($assumption, false)], $context->visible, $formula, $step->span, $name);
        }
        $context->goal = Term::or($rest);
        $this->remember($context, $step->name, [$context->assume($formula)]);
        if ($step->name !== null) {
            array_push($context->usable, ...$context->steps[$step->name]);
        }
    }

    private function take(Context $context, Step $step): void
    {
        [$variables, $guards, $names] = $this->elaborator->introduce($step->bounds, $this->scope, $context->names);
        $goal = $this->getGoal($context);
        foreach ($variables as $variable) {
            if ($goal->op !== 'forall') {
                throw new TlaUnsupportedError('TAKE needs a goal of the form \A x : P', $step->span);
            }
            $goal = $goal->open($variable);
        }
        foreach ($guards as $guard) {
            $not = Term::not($guard);
            $both = $goal->op === 'or' ? $goal->args : [$goal];
            $rest = [];
            $isFound = false;
            foreach ($both as $part) {
                if ($part === $not) {
                    $isFound = true;
                } elseif ($part->op === 'not' && $part->args[0]->op === 'and' && in_array($guard, $part->args[0]->args, true)) {
                    $isFound = true;
                    $rest[] = Term::not(Term::and(array_values(array_filter($part->args[0]->args, static fn (Term $other) => $other !== $guard))));
                } else {
                    $rest[] = $part;
                }
            }
            if (!$isFound) {
                throw new TlaUnsupportedError('The set of TAKE is not the one in the goal', $step->span);
            }
            $goal = Term::or($rest);
        }
        $context->names = $names;
        $context->goal = $goal;
        foreach ($guards as $guard) {
            $context->usable[] = $context->assume($guard);
        }
    }

    private function witness(Context $context, Step $step, string $name): void
    {
        $goal = $this->getGoal($context);
        $guards = [];
        foreach ($step->expressions as $expression) {
            $set = null;
            if ($expression instanceof Binary && $expression->operator === '\in') {
                $set = $this->elaborator->value($expression->right, $this->scope, $context->names);
                $expression = $expression->left;
            }
            $value = $this->elaborator->value($expression, $this->scope, $context->names);
            if ($goal->op !== 'exists' || !Simplifier::canReplace($goal, $value)) {
                throw new TlaUnsupportedError('WITNESS needs a goal of the form \E x : P', $step->span);
            }
            $goal = $goal->open($value);
            if ($set !== null) {
                $guards[] = Term::make('in', [$value, $set]);
            }
        }
        foreach ($guards as $guard) {
            $this->oblige($context, $context->usable, $context->visible, $guard, $step->span, $name);
            if ($goal->op === 'and') {
                $goal = Term::and(array_values(array_filter($goal->args, static fn (Term $part) => $part !== $guard)));
            } elseif ($goal === $guard) {
                $goal = Term::true();
            }
            $context->usable[] = new Fact($guard, $context->isLasting);
        }
        $context->goal = $goal;
    }

    private function pick(Context $context, Step $step, string $name): void
    {
        $outer = clone $context;
        $outer->goal = $this->elaborator->quantify('exists', $step->bounds, $this->scope, $context->names,
            fn (array $names) => $this->elaborator->formula($step->expressions[0], $this->scope, $names));
        $this->prove($outer, $step->proof, $step->span, $name);
        [, $guards, $context->names] = $this->elaborator->introduce($step->bounds, $this->scope, $context->names);
        foreach ($guards as $guard) {
            $context->usable[] = $context->assume($guard);
        }
        $fact = $context->assume($this->elaborator->formula($step->expressions[0], $this->scope, $context->names));
        $this->remember($context, $step->name, [$fact]);
    }

    /**
     * Makes facts and definitions usable, or not (HIDE).
     *
     * @return bool|null whether temporal logic is asked for; null when something cited is not known, which is reported
     */
    private function use(Context $context, Citations $citations, bool $isHide, Span $span, string $step): ?bool
    {
        $isTemporal = false;
        $isKnown = true;
        foreach ($citations->definitions as $definition) {
            foreach ($this->findDefinitions($definition, $context, $span) as $symbol) {
                if ($isHide) {
                    unset($context->visible[$symbol]);
                } else {
                    $context->visible[$symbol] = true;
                }
            }
        }
        foreach ($citations->definitionModules as $module) {
            foreach ($this->scope->entries as $name => $entry) {
                if (!$isHide && $entry instanceof DefinedOperator && basename($entry->definition->span->file, '.tla') === $module) {
                    $context->visible[$this->elaborator->nameOf($name, $entry, $entry->scope)] = true;
                }
            }
        }
        foreach ($citations->facts as $cited) {
            try {
                $facts = $this->findFacts($cited, $context, $isTemporal);
            } catch (TlaError $error) {
                $this->report($span, $step, preg_replace('/^\S+:\d+:\d+: /', '', $error->getMessage()));
                $isKnown = false;
                continue;
            }
            if ($facts === null) {
                // A formula, which must follow from what is known.
                $formula = $this->elaborator->formula($cited, $this->scope, $context->names);
                $facts = [$isHide ? new Fact($formula, true) : $this->recall($context, $formula, $span, $step)];
            }
            if ($isHide) {
                $context->usable = array_values(array_filter($context->usable, static fn (Fact $fact) => !in_array($fact->formula, array_map(static fn (Fact $hidden) => $hidden->formula, $facts), true)));
            } else {
                array_push($context->usable, ...$facts);
            }
        }
        return $isKnown ? $isTemporal : null;
    }

    /** The fact that a formula is, proving it when it is not one already known. */
    private function recall(Context $context, Term $formula, Span $span, string $step): Fact
    {
        $known = [$context->usable, ...array_filter($context->steps, is_array(...))];
        foreach ($known as $facts) {
            foreach ($facts as $fact) {
                if ($fact->formula === $formula) {
                    return $fact;
                }
            }
        }
        $this->oblige($context, array_merge(...array_values($known)), $context->visible, $formula, $span, $step);
        return new Fact($formula, $context->isLasting);
    }

    /** @return list<Fact>|null null for a formula */
    private function findFacts(Expr|StepName $cited, Context $context, bool &$isTemporal): ?array
    {
        if ($cited instanceof StepName) {
            $facts = $context->steps[$cited->name] ?? "there is no step {$cited->name} here";
            return is_string($facts) ? throw new TlaUnsupportedError($facts, $cited->span) : $facts;
        }
        if (!$cited instanceof OpApply || isset($context->names[$cited->name])) {
            return null;
        }
        if ($cited->prefix === [] && isset($this->theorems[$cited->name])) {
            $fact = $this->theorems[$cited->name];
            return is_string($fact) ? throw new TlaUnsupportedError("{$cited->name} was not understood", $cited->span) : [$fact];
        }
        $scope = $this->elaborator->enterInstances($cited, $this->scope, $context->names);
        if (isset($scope->theorems[$cited->name])) {
            [$theorem, $home] = $scope->theorems[$cited->name];
            if ($home === $this->scope && $theorem->span->file === $this->model->module->span->file) {
                throw new TlaUnsupportedError("{$cited->name} comes after its use, or proves itself", $cited->span);
            }
            $inner = new Context();
            $ignored = [];
            [$constants, $operators, $formulas] = $this->introduce($theorem->sequent, $inner, $ignored, $home);
            if ($cited->prefix !== [] && $formulas !== null) {
                // The theorems of an instance hold when its assumptions do.
                foreach ($scope->assumptions as [$assumption, $where]) {
                    array_unshift($formulas, $this->elaborator->formula($assumption->body, $where, []));
                }
            }
            return [$this->close($constants, $operators, $formulas, $this->elaborator->formula($theorem->sequent->goal, $home, $inner->names), true)];
        }
        foreach ($scope->assumptions as [$assumption, $where]) {
            if ($assumption->name === $cited->name) {
                if ($cited->prefix !== []) {
                    return null;
                }
                return [new Fact($this->elaborator->formula($assumption->body, $where, []), true)];
            }
        }
        $entry = $this->elaborator->resolve($cited, $scope);
        if ($entry instanceof DefinedOperator && basename($entry->definition->span->file) === 'TLAPS.tla') {
            $isTemporal = $isTemporal || in_array($cited->name, self::TEMPORAL_METHODS, true);
            if ($cited->name === 'ExpandENABLED') {
                $context->expandsEnabled = true;
            }
            return [];
        }
        return null;
    }

    /** @return list<string> the terms that DEF makes visible; none for a definition of the proof, which always is */
    private function findDefinitions(string $definition, Context $context, Span $span): array
    {
        $steps = explode('!', $definition);
        $name = array_pop($steps);
        if ($steps === [] && (isset($context->names[$name]) || isset($this->theorems[$name]))) {
            return [];
        }
        $scope = $this->scope;
        foreach ($steps as $step) {
            $instance = $scope->entries[$step] ?? null;
            if (!$instance instanceof NamedInstance) {
                return [];
            }
            $args = array_map(fn ($_param) => $this->elaborator->fresh(), $instance->instance->params);
            $scope = $this->elaborator->instantiate($instance, $args, $span);
        }
        $entry = $scope->entries[$name] ?? null;
        if ($entry instanceof NamedInstance) {
            return [];
        }
        if ($entry instanceof BuiltinOperator) {
            $symbol = $this->elaborator->nameOfBuiltin($entry);
            return $symbol === null ? [] : [$symbol];
        }
        if (!$entry instanceof DefinedOperator && !$entry instanceof DefinedFunction) {
            // A constant, or a mistake: nothing to unfold.
            return [];
        }
        return [$this->elaborator->nameOf($name, $entry, $entry->scope)];
    }
}
