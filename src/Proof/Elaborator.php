<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\BuiltinOperator;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DeclaredVariable;
use TlaPhp\Eval\DefinedFunction;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\Levels;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\NamedInstance;
use TlaPhp\Eval\Scope;
use TlaPhp\Eval\StandardModules;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoolLiteral;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CartesianProduct;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\NumberLiteral;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Parser;
use TlaPhp\Syntax\Span;

/**
 * Turns expressions into terms. A definition of the module stays an operator
 * about which nothing is known, as in TLAPM, until unfold() replaces it.
 *
 * @phpstan-type Names array<string, Term|Operator|LocalDefinition>
 */
final class Elaborator
{
    private readonly Levels $levels;
    /** @var \WeakMap<Scope, array{string, list<Term>, NamedInstance}> for the scope of an instance, its name and arguments */
    private \WeakMap $instances;
    /** @var array<string, Scope> */
    private array $scopes = [];
    /** @var array<string, array{Entry, Scope}> definitions, by the name of the terms that stand for them */
    private array $definitions = [];
    /** @var array<string, object> the definition that each name of terms stands for */
    private array $owners = [];
    /** @var \WeakMap<Entry, bool> whether a definition uses ENABLED */
    private \WeakMap $enabling;
    private int $fresh = 0;
    private ?Scope $bags = null;

    /** What the operators of Bags mean, which the evaluator has built in: used when a proof cites them after DEF. */
    private const string BAGS = <<<'TLA'
        ---- MODULE Bags ----
        EXTENDS Integers
        IsABag(B) == B \in [DOMAIN B -> {n \in Nat : n > 0}]
        BagToSet(B) == DOMAIN B
        SetToBag(S) == [e \in S |-> 1]
        BagIn(e, B) == e \in DOMAIN B
        EmptyBag == [e \in {} |-> 1]
        CopiesIn(e, B) == IF e \in DOMAIN B THEN B[e] ELSE 0
        B1 (+) B2 == [e \in (DOMAIN B1) \cup (DOMAIN B2) |-> (IF e \in DOMAIN B1 THEN B1[e] ELSE 0) + (IF e \in DOMAIN B2 THEN B2[e] ELSE 0)]
        B1 \sqsubseteq B2 == DOMAIN B1 \subseteq DOMAIN B2 /\ \A e \in DOMAIN B1 : B1[e] <= B2[e]
        ====
        TLA;

    public function __construct(private readonly Model $model)
    {
        $this->levels = new Levels($model->evaluator);
        $this->instances = new \WeakMap();
        $this->enabling = new \WeakMap();
    }

    /** A constant that no other term mentions. */
    public function fresh(string $name = 'c'): Term
    {
        return Term::make('cst', [], $name . '~' . ++$this->fresh);
    }

    /**
     * The value of an expression, as a formula when it is one.
     *
     * @param Names $names
     */
    public function formula(Expr $expr, Scope $scope, array $names): Term
    {
        return self::asFormula($this->elaborate($expr, $scope, $names));
    }

    /** @param Names $names */
    public function value(Expr $expr, Scope $scope, array $names): Term
    {
        return self::asValue($this->elaborate($expr, $scope, $names));
    }

    private static function asFormula(Term $term): Term
    {
        return $term->op === 'ite' && $term->args[1]->op === 'true' && $term->args[2]->op === 'false' ? $term->args[0] : $term;
    }

    /** A formula inside a term stands for TRUE or FALSE. */
    private static function asValue(Term $term): Term
    {
        return $term->isFormula() && !$term->isLiteral() && self::asFormula($term) === $term
            ? Term::make('ite', [$term, Term::true(), Term::false()])
            : $term;
    }

    /**
     * A term with other arguments, some of which became formulas when a definition was replaced by its body.
     *
     * @param list<Term> $args
     */
    private static function rebuild(Term $term, array $args): Term
    {
        if ($args === $term->args || in_array($term->op, ['not', 'and', 'or', 'iff', 'forall', 'exists', 'choose', 'filter', 'always', 'eventually', 'leadsto', 'enabled', 'wf', 'sf'], true)) {
            return $term->with($args);
        }
        if ($term->op === '=' && $args[0]->isFormula() && $args[1]->isFormula()) {
            return Term::iff(self::asFormula($args[0]), self::asFormula($args[1]));
        }
        if ($term->op === 'ite') {
            return $args[1]->isFormula() && $args[2]->isFormula() ? $term->with($args) : Term::ite($args[0], self::asValue($args[1]), self::asValue($args[2]));
        }
        return $term->with(array_map(self::asValue(...), $args));
    }

    /** @param Names $names */
    private function elaborate(Expr $expr, Scope $scope, array $names): Term
    {
        switch ($expr::class) {
            case OpApply::class:
                return $this->apply($expr, $scope, $names);
            case BoolLiteral::class:
                return $expr->value ? Term::true() : Term::false();
            case NumberLiteral::class:
                return $expr->isReal || strlen($expr->value) > 15
                    ? Term::make('cst', [], $expr->value)
                    : Term::number((int) $expr->value);
            case StringLiteral::class:
                return Term::make('str', [], $expr->value);
            case Label::class:
                return $this->elaborate($expr->body, $scope, $names);
            case At::class:
                $current = $names['@'] ?? throw new TlaEvaluationError('`@` has no meaning here', $expr->span);
                return $current instanceof LocalDefinition ? $this->replaceLocal($current, []) : $current;
            case Junction::class:
                $items = array_map(fn (Expr $item) => $this->formula($item, $scope, $names), $expr->items);
                return $expr->operator === '/\\' ? Term::and($items) : Term::or($items);
            case Unary::class:
                return $this->unary($expr, $scope, $names);
            case Binary::class:
                return $this->binary($expr, $scope, $names);
            case Postfix::class:
                if ($expr->operator !== "'") {
                    return $this->callEntry($expr->operator, $this->lookUp($expr->operator, $scope, $expr->span), [$this->value($expr->operand, $scope, $names)], $expr->span);
                }
                return $this->prime($this->elaborate($expr->operand, $scope, $names), $expr->span);
            case Quantified::class:
                return $this->quantify($expr->quantifier === '\A' ? 'forall' : 'exists', $expr->bounds, $scope, $names,
                    fn (array $names) => $this->formula($expr->body, $scope, $names));
            case Choose::class:
                [$variable, $guard, $names] = $this->bindOne([$expr->bound], $scope, $names);
                $body = $this->formula($expr->body, $scope, $names);
                return Term::bind('choose', $variable, $guard === null ? $body : Term::and([Term::make('in', [$variable, $guard]), $body]));
            case SetEnum::class:
                return Term::make('enum', array_map(fn (Expr $element) => $this->value($element, $scope, $names), $expr->elements));
            case SetFilter::class:
                [$variable, $set, $names] = $this->bindOne([$expr->bound], $scope, $names);
                return Term::bind('filter', $variable, $this->formula($expr->predicate, $scope, $names), [$set]);
            case SetMap::class:
                [$variable, $set, $names] = $this->bindOne($expr->bounds, $scope, $names);
                return Term::bind('map', $variable, $this->value($expr->element, $scope, $names), [$set]);
            case FunctionCtor::class:
                [$variable, $set, $names] = $this->bindOne($expr->bounds, $scope, $names);
                return Term::bind('fun', $variable, $this->value($expr->body, $scope, $names), [$set]);
            case FunctionSet::class:
                return Term::make('funset', [$this->value($expr->domain, $scope, $names), $this->value($expr->range, $scope, $names)]);
            case FunctionApply::class:
                return Term::apply($this->value($expr->function, $scope, $names), $this->index($expr->args, $scope, $names));
            case FieldAccess::class:
                return Term::apply($this->value($expr->record, $scope, $names), Term::make('str', [], $expr->field));
            case Except::class:
                $function = $this->value($expr->function, $scope, $names);
                foreach ($expr->updates as $update) {
                    $function = $this->update($function, $update->path, $update->value, $scope, $names);
                }
                return $function;
            case Tuple::class:
                return Term::make('tuple', array_map(fn (Expr $element) => $this->value($element, $scope, $names), $expr->elements));
            case CartesianProduct::class:
                return Term::make('product', array_map(fn (Expr $set) => $this->value($set, $scope, $names), $expr->sets));
            case RecordCtor::class:
            case RecordSet::class:
                $fields = array_map(fn (Expr $value) => $this->value($value, $scope, $names), $expr->fields);
                ksort($fields, SORT_STRING);
                return Term::make($expr instanceof RecordCtor ? 'record' : 'recordset', array_values($fields), implode(',', array_keys($fields)));
            case IfThenElse::class:
                return Term::ite($this->formula($expr->condition, $scope, $names), $this->elaborate($expr->then, $scope, $names), $this->elaborate($expr->else, $scope, $names));
            case CaseExpr::class:
                $arms = [];
                foreach ($expr->arms as $arm) {
                    $arms[] = [$this->formula($arm->condition, $scope, $names), $this->elaborate($arm->value, $scope, $names)];
                }
                $result = $expr->other !== null
                    ? $this->elaborate($expr->other, $scope, $names)
                    // No arm holds: some value about which nothing is known.
                    : Term::make('opr', array_map(static fn (array $arm) => self::asValue($arm[1]), $arms), '0CASE');
                foreach (array_reverse($arms) as [$condition, $value]) {
                    $result = Term::ite($condition, $value, $result);
                }
                return $result;
            case LetIn::class:
                return $this->elaborate($expr->body, $scope, $this->define($expr->definitions, $scope, $names));
            case BoxAction::class:
                return Term::or([$this->formula($expr->action, $scope, $names), $this->unchanged($this->value($expr->subscript, $scope, $names), $expr->span)]);
            case AngleAction::class:
                return Term::and([$this->formula($expr->action, $scope, $names), Term::not($this->unchanged($this->value($expr->subscript, $scope, $names), $expr->span))]);
            case Fairness::class:
                return $this->enabling(Term::make(strtolower($expr->kind), [$this->value($expr->subscript, $scope, $names), $this->formula($expr->action, $scope, $names)]), $scope);
            case TemporalQuantified::class:
                return Term::make('opr', [], '3' . $expr->span);
        }
        throw new TlaUnsupportedError('The prover does not understand this expression', $expr->span);
    }

    /**
     * @param list<\TlaPhp\Syntax\Ast\Unit> $definitions
     * @param Names $names
     * @return Names
     */
    public function define(array $definitions, Scope $scope, array $names): array
    {
        foreach ($definitions as $definition) {
            if ($definition instanceof OperatorDef) {
                $params = array_map(static fn ($param) => $param->name, $definition->params);
                $names[$definition->name] = new LocalDefinition($params, $definition->body, $scope, $names);
            } elseif ($definition instanceof FunctionDef) {
                $names[$definition->name] = new LocalDefinition([], $definition, $scope, $names);
            } else {
                throw new TlaUnsupportedError('The prover does not support this definition inside a proof or LET', $definition->span);
            }
        }
        return $names;
    }

    /** @param Names $names */
    private function unary(Unary $expr, Scope $scope, array $names): Term
    {
        if (in_array($expr->operator, ['~', '[]', '<>', 'ENABLED'], true)) {
            $operand = $this->formula($expr->operand, $scope, $names);
            return match ($expr->operator) {
                '~' => Term::not($operand),
                '[]' => Term::make('always', [$operand]),
                '<>' => Term::make('eventually', [$operand]),
                'ENABLED' => $operand->level > 1 ? $this->enabling(Term::make('enabled', [$operand]), $scope) : $operand,
            };
        }
        $operand = $this->value($expr->operand, $scope, $names);
        return match ($expr->operator) {
            'SUBSET' => Term::make('subset', [$operand]),
            'UNION' => Term::make('union', [$operand]),
            'DOMAIN' => Term::make('domain', [$operand]),
            'UNCHANGED' => $this->unchanged($operand, $expr->span),
            default => $this->callEntry($expr->operator, $this->lookUp($expr->operator, $scope, $expr->span), [$operand], $expr->span),
        };
    }

    /** @param Names $names */
    private function binary(Binary $expr, Scope $scope, array $names): Term
    {
        $operator = $expr->operator;
        if (isset($names[$operator])) {
            return $this->apply(new OpApply($operator, [$expr->left, $expr->right], [], $expr->span), $scope, $names);
        }
        if (in_array($operator, ['/\\', '\/', '=>', '<=>', '~>'], true)) {
            $left = $this->formula($expr->left, $scope, $names);
            $right = $this->formula($expr->right, $scope, $names);
            return match ($operator) {
                '/\\' => Term::and([$left, $right]),
                '\/' => Term::or([$left, $right]),
                '=>' => Term::implies($left, $right),
                '<=>' => Term::iff($left, $right),
                '~>' => Term::make('leadsto', [$left, $right]),
            };
        }
        $left = $this->elaborate($expr->left, $scope, $names);
        $right = $this->elaborate($expr->right, $scope, $names);
        if (in_array($operator, ['=', '#', '/='], true)) {
            $equal = $left->isFormula() && $right->isFormula()
                ? Term::iff(self::asFormula($left), self::asFormula($right))
                : Term::equal(self::asValue($left), self::asValue($right));
            return $operator === '=' ? $equal : Term::not($equal);
        }
        $left = self::asValue($left);
        $right = self::asValue($right);
        return match ($operator) {
            '\in' => Term::make('in', [$left, $right]),
            '\notin' => Term::not(Term::make('in', [$left, $right])),
            '\cup' => Term::make('cup', [$left, $right]),
            '\cap' => Term::make('cap', [$left, $right]),
            '\\' => Term::make('setminus', [$left, $right]),
            '\subseteq' => self::subset($left, $right),
            '-+->', '\cdot' => Term::make('opr', [$left, $right], '3' . $operator),
            default => $this->callEntry($operator, $this->lookUp($operator, $scope, $expr->span), [$left, $right], $expr->span),
        };
    }

    public static function subset(Term $left, Term $right): Term
    {
        $element = Term::make('cst', [], '~');
        return Term::bind('forall', $element, Term::implies(Term::make('in', [$element, $left]), Term::make('in', [$element, $right])));
    }

    private function prime(Term $term, Span $span): Term
    {
        return $term->prime() ?? throw new TlaEvaluationError('Only an expression about one state can be primed', $span);
    }

    private function unchanged(Term $term, Span $span): Term
    {
        if ($term->op === 'tuple') {
            return Term::and(array_map(fn (Term $part) => $this->unchanged($part, $span), $term->args));
        }
        return Term::equal($this->prime($term, $span), $term);
    }

    /**
     * @param list<Expr> $args
     * @param Names $names
     */
    private function index(array $args, Scope $scope, array $names): Term
    {
        $args = array_map(fn (Expr $arg) => $this->value($arg, $scope, $names), $args);
        return count($args) === 1 ? $args[0] : Term::make('tuple', $args);
    }

    /**
     * @param list<list<Expr>|string> $path
     * @param Names $names
     */
    private function update(Term $function, array $path, Expr $value, Scope $scope, array $names): Term
    {
        if ($path === []) {
            return $this->value($value, $scope, ['@' => $function] + $names);
        }
        $step = array_shift($path);
        $index = is_string($step) ? Term::make('str', [], $step) : $this->index($step, $scope, $names);
        return Term::make('except', [$function, $index, $this->update(Term::apply($function, $index), $path, $value, $scope, $names)]);
    }

    /**
     * Quantifies over all the names of some bounds, given the body with them.
     *
     * @param list<Bound> $bounds
     * @param Names $names
     * @param \Closure(Names): Term $body
     */
    public function quantify(string $op, array $bounds, Scope $scope, array $names, \Closure $body): Term
    {
        [$variables, $guards, $names] = $this->introduce($bounds, $scope, $names);
        $formula = $body($names);
        $formula = $op === 'forall' ? Term::implies(Term::and($guards), $formula) : Term::and([...$guards, $formula]);
        foreach (array_reverse($variables) as $variable) {
            $formula = Term::bind($op, $variable, $formula);
        }
        return $formula;
    }

    /**
     * New constants for the names of some bounds, and what the bounds say of them.
     *
     * @param list<Bound> $bounds
     * @param Names $names
     * @return array{list<Term>, list<Term>, Names}
     */
    public function introduce(array $bounds, Scope $scope, array $names): array
    {
        $variables = [];
        $guards = [];
        $inner = $names;
        foreach ($bounds as $bound) {
            // The sets do not see the names bound beside them.
            $set = $bound->set === null ? null : $this->value($bound->set, $scope, $names);
            $introduced = [];
            foreach ($bound->names as $name) {
                $variables[] = $introduced[] = $inner[$name] = $this->fresh($name);
            }
            if ($set !== null) {
                foreach ($bound->isTuple ? [Term::make('tuple', $introduced)] : $introduced as $member) {
                    $guards[] = Term::make('in', [$member, $set]);
                }
            }
        }
        return [$variables, $guards, $inner];
    }

    /**
     * One new constant for all the names of some bounds: they are the parts of
     * a tuple when there are several.
     *
     * @param list<Bound> $bounds
     * @param Names $names
     * @return array{Term, Term|null, Names} the constant, the set it is in, and the names
     */
    private function bindOne(array $bounds, Scope $scope, array $names): array
    {
        $variable = $this->fresh($bounds[0]->names[0]);
        $sets = [];
        $outer = $names;
        $isOne = count($bounds) === 1 && ($bounds[0]->isTuple || count($bounds[0]->names) === 1);
        foreach ($bounds as $bound) {
            $set = $bound->set === null ? null : $this->value($bound->set, $scope, $outer);
            if ($bound->isTuple) {
                $sets[] = $set;
                $whole = $isOne ? $variable : Term::apply($variable, Term::number(count($sets)));
                foreach ($bound->names as $position => $name) {
                    $names[$name] = Term::apply($whole, Term::number($position + 1));
                }
                continue;
            }
            foreach ($bound->names as $name) {
                $sets[] = $set;
                $names[$name] = $isOne ? $variable : Term::apply($variable, Term::number(count($sets)));
            }
        }
        return [$variable, $isOne ? $sets[0] : Term::make('product', $sets), $names];
    }

    // Names

    /** @param Names $names */
    private function apply(OpApply $expr, Scope $scope, array $names): Term
    {
        if ($expr->prefix === [] && isset($names[$expr->name])) {
            $local = $names[$expr->name];
            if ($local instanceof Term) {
                return $local;
            }
            $args = $this->arguments($expr->args, $scope, $names);
            return $local instanceof Operator ? ($local->call)($args) : $this->replaceLocal($local, $args);
        }
        $expr = $this->joinLabels($expr, $scope, $names);
        $target = $this->enterInstances($expr, $scope, $names);
        return $this->callEntry($expr->name, $this->resolve($expr, $target), $this->arguments($expr->args, $scope, $names), $expr->span);
    }

    /**
     * `Inv!P1`, where P1 is a label inside the definition of Inv, as the name of
     * a part of it, which is not a member of an instance; see Selectors.
     *
     * @param Names $names
     */
    private function joinLabels(OpApply $expr, Scope $scope, array $names): OpApply
    {
        foreach ($expr->prefix as $index => $segment) {
            if ($index === 0 && isset($names[$segment->name])) {
                return $expr;
            }
            if (!($scope->entries[$segment->name] ?? null) instanceof DefinedOperator) {
                $scope = $this->enterInstances(new OpApply('', [], [$segment], $expr->span), $scope, $names);
                continue;
            }
            $steps = [...array_slice($expr->prefix, $index), $expr];
            $name = implode('!', array_map(static fn (OpApply $step): string => $step->name, $steps));
            $args = array_merge(...array_map(static fn (OpApply $step): array => $step->args, $steps));
            return new OpApply($name, $args, array_slice($expr->prefix, 0, $index), $expr->span);
        }
        return $expr;
    }

    /**
     * The scope that the instances before a name lead to: that of `J` in `I(x)!J!Op`.
     *
     * @param Names $names
     */
    public function enterInstances(OpApply $expr, Scope $scope, array $names): Scope
    {
        $target = $scope;
        foreach ($expr->prefix as $segment) {
            $instance = $target->entries[$segment->name] ?? null;
            if (!$instance instanceof NamedInstance) {
                throw new TlaEvaluationError("`{$segment->name}` is not an instance of a module", $segment->span);
            }
            $args = [];
            foreach ($segment->args as $arg) {
                $args[] = $this->value($arg, $scope, $names);
            }
            $target = $this->instantiate($instance, $args, $segment->span);
        }
        return $target;
    }

    public function resolve(OpApply $expr, Scope $scope): Entry
    {
        return $this->model->evaluator->resolveGeneric(new OpApply($expr->name, [], [], $expr->span), $scope);
    }

    private function lookUp(string $name, Scope $scope, Span $span): Entry
    {
        return $this->model->evaluator->resolveGeneric(new OpApply($name, [], [], $span), $scope);
    }

    /** @param list<Term> $args */
    public function instantiate(NamedInstance $instance, array $args, Span $span): Scope
    {
        $params = $instance->instance->params;
        if (count($params) !== count($args)) {
            throw new TlaEvaluationError("The instance `{$instance->instance->name}` takes " . count($params) . ' arguments', $span);
        }
        $key = spl_object_id($instance) . ':' . implode(',', array_map(static fn (Term $arg) => $arg->id, $args));
        if (!isset($this->scopes[$key])) {
            $names = [];
            foreach ($params as $position => $param) {
                $names[$param->name] = $args[$position];
            }
            $scope = $this->model->getLoader()->instantiate($instance->instance, $instance->scope, $names);
            [$prefix, $outer] = $this->instances[$instance->scope] ?? ['', [], null];
            $prefix .= $instance->instance->name;
            for ($count = 1; ($this->owners["{$prefix}!"] ??= $instance->instance) !== $instance->instance; $count++) {
                // Another module has an instance of the same name, with LOCAL.
                $prefix = ($count === 1 ? $prefix : substr($prefix, 0, (int) strrpos($prefix, '#'))) . "#{$count}";
            }
            $this->instances[$scope] = ["{$prefix}!", [...$outer, ...$args], $instance];
            $this->scopes[$key] = $scope;
        }
        return $this->scopes[$key];
    }

    /**
     * @param list<Expr> $args
     * @param Names $names
     * @return list<Term|Operator>
     */
    private function arguments(array $args, Scope $scope, array $names): array
    {
        return array_map(function (Expr $arg) use ($scope, $names): Term|Operator {
            if ($arg instanceof Lambda) {
                return new Operator(count($arg->params), function (array $values) use ($arg, $scope, $names): Term {
                    foreach ($arg->params as $position => $param) {
                        $names[$param] = $values[$position];
                    }
                    return $this->elaborate($arg->body, $scope, $names);
                });
            }
            if ($arg instanceof OpApply && $arg->args === []) {
                $operator = $this->asOperator($arg, $scope, $names);
                if ($operator !== null) {
                    return $operator;
                }
            }
            return $this->value($arg, $scope, $names);
        }, $args);
    }

    /** @param Names $names */
    private function asOperator(OpApply $expr, Scope $scope, array $names): ?Operator
    {
        if ($expr->prefix === [] && isset($names[$expr->name])) {
            $local = $names[$expr->name];
            return match (true) {
                $local instanceof Operator => $local,
                $local instanceof LocalDefinition && $local->params !== [] => new Operator(count($local->params), fn (array $args) => $this->replaceLocal($local, $args)),
                default => null,
            };
        }
        $expr = $this->joinLabels($expr, $scope, $names);
        $entry = $this->resolve($expr, $this->enterInstances($expr, $scope, $names));
        $arity = match (true) {
            $entry instanceof DefinedOperator => count($entry->definition->params),
            $entry instanceof BuiltinOperator, $entry instanceof DeclaredConstant => $entry->arity,
            default => 0,
        };
        return $arity === 0 ? null : new Operator($arity, fn (array $args) => $this->callEntry($expr->name, $entry, $args, $expr->span));
    }

    /** @param list<Term|Operator> $args */
    private function replaceLocal(LocalDefinition $definition, array $args): Term
    {
        $names = $definition->names;
        foreach ($definition->params as $position => $param) {
            $names[$param] = $args[$position];
        }
        if ($definition->body instanceof FunctionDef) {
            return $this->functionOf($definition->body, $definition->scope, $names);
        }
        return $this->elaborate($definition->body, $definition->scope, $names);
    }

    /** @param Names $names */
    private function functionOf(FunctionDef $definition, Scope $scope, array $names): Term
    {
        // `f[x \in S] == e` is CHOOSE f : f = [x \in S |-> e], which is that function when e has no f.
        $self = $this->fresh($definition->name);
        [$variable, $set, $inner] = $this->bindOne($definition->bounds, $scope, $names);
        $function = Term::bind('fun', $variable, $this->value($definition->body, $scope, [$definition->name => $self] + $inner), [$set]);
        $closed = Term::bind('choose', $self, Term::equal($self, $function));
        return $function->replace([$self->id => $closed]) === $function ? $function : $closed;
    }

    private function prefixOf(Scope $scope): string
    {
        if (isset($this->instances[$scope])) {
            return $this->instances[$scope][0];
        }
        if ($scope->model !== null) {
            return '';
        }
        if ($scope->extender !== null) {
            return $this->prefixOf($scope->extender);
        }
        // An instance without a name, whose definitions become those of the module around it.
        return $scope->moduleName . '#' . spl_object_id($scope) . '!';
    }

    /** @param list<Term|Operator> $args */
    private function callEntry(string $name, Entry $entry, array $args, Span $span): Term
    {
        if ($entry instanceof DefinedOperator) {
            $params = $entry->definition->params;
            if (count($params) !== count($args)) {
                throw new TlaEvaluationError("`{$name}` takes " . count($params) . ' arguments, not ' . count($args), $span);
            }
            if (isset($entry->scope->theorems[$name]) || str_contains($name, '!') || self::isAssumption($name, $entry->scope)) {
                // The name of a theorem or assumption, or of a part of a definition (`Inv!2`), stands for what it says.
                $names = [];
                foreach ($params as $position => $param) {
                    $names[$param->name] = $args[$position];
                }
                return $this->elaborate($entry->definition->body, $entry->scope, $names);
            }
            return $this->opaque($name, $entry, $entry->scope, $args);
        }
        if ($entry instanceof DefinedFunction) {
            return $this->opaque($name, $entry, $entry->scope, []);
        }
        if ($entry instanceof DeclaredVariable || $entry instanceof DeclaredConstant) {
            return $this->declared($entry, $args, $span);
        }
        if ($entry instanceof BuiltinOperator) {
            return $this->builtin($entry->name, $args);
        }
        throw new TlaEvaluationError("`{$name}` is not an operator", $span);
    }

    private static function isAssumption(string $name, Scope $scope): bool
    {
        foreach ($scope->assumptions as [$assumption]) {
            if ($assumption->name === $name) {
                return true;
            }
        }
        return false;
    }

    /** @param list<Term|Operator> $args */
    private function declared(DeclaredVariable|DeclaredConstant $entry, array $args, Span $span): Term
    {
        $name = $entry->name;
        $scope = $entry->scope;
        if ($scope->model !== null) {
            if ($args !== []) {
                return Term::make('opr', array_map($this->reify(...), $args), "0{$name}");
            }
            return Term::make($entry instanceof DeclaredVariable ? 'var' : 'cst', [], $name);
        }
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            $isOperator = $entry instanceof DeclaredConstant && $entry->arity > 0;
            [$value] = $isOperator
                ? $this->arguments([$substitution->expr], $substitution->scope, $substitution->locals)
                : [$this->value($substitution->expr, $substitution->scope, $substitution->locals)];
            return $value instanceof Operator ? ($value->call)($args) : $value;
        }
        $outer = $scope->parent?->entries[$name] ?? throw new TlaEvaluationError("The instance of {$scope->moduleName} gives no value to `{$name}`", $span);
        return $this->callEntry($name, $outer, $args, $span);
    }

    /** @param list<Term|Operator> $args */
    private function opaque(string $name, Entry $entry, Scope $scope, array $args): Term
    {
        $args = array_map($this->reify(...), [...($this->instances[$scope][1] ?? []), ...$args]);
        $symbol = $this->nameOf($name, $entry, $scope);
        if ($symbol[0] === '1' && $this->usesEnabled($entry)) {
            foreach ($args as $arg) {
                if ($arg->level > 0) {
                    // Equal arguments cannot replace each other inside an ENABLED.
                    $symbol[0] = '2';
                    break;
                }
            }
        }
        $this->definitions[$symbol] = [$entry, $scope];
        return Term::make('opr', $args, $symbol);
    }

    /** The name of the terms that stand for a definition: its level, the instances it is in, and its own. */
    public function nameOf(string $name, Entry $entry, Scope $scope): string
    {
        $symbol = $this->levels->ofEntry($name, $entry) . $this->prefixOf($scope) . $name;
        // Modules may define the same name in their own ways, with LOCAL, or a name that a built-in module has too.
        $definition = $entry instanceof DefinedOperator || $entry instanceof DefinedFunction ? $entry->definition : $entry;
        $isTaken = StandardModules::has($name) && $symbol === "0{$name}";
        for ($count = $isTaken ? 1 : 0; ; $count++) {
            $unique = $count === 0 ? $symbol : "{$symbol}#{$count}";
            if (($this->owners[$unique] ??= $definition) === $definition) {
                return $unique;
            }
        }
    }

    /** The name of a built-in operator whose definition is known here, or null. */
    public function nameOfBuiltin(BuiltinOperator $operator): ?string
    {
        if ((StandardModules::get('Bags')[$operator->name] ?? null) !== $operator) {
            return null;
        }
        if ($this->bags === null) {
            $this->bags = (new Model(Parser::parseModule(self::BAGS, '<Bags>', true), null, [], null, true))->root;
        }
        $entry = $this->bags->entries[$operator->name] ?? null;
        if ($entry === null) {
            return null;
        }
        $this->definitions["0{$operator->name}"] = [$entry, $this->bags];
        return "0{$operator->name}";
    }

    private function usesEnabled(Entry $entry): bool
    {
        if (!isset($this->enabling[$entry])) {
            $this->enabling[$entry] = false;
            if ($entry instanceof DefinedOperator || $entry instanceof DefinedFunction) {
                $this->enabling[$entry] = $this->findEnabled(get_object_vars($entry->definition), $entry->scope);
            }
        }
        return $this->enabling[$entry];
    }

    /** @param array<mixed> $nodes */
    private function findEnabled(array $nodes, Scope $scope): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Unary && $node->operator === 'ENABLED') {
                return true;
            }
            if ($node instanceof OpApply) {
                try {
                    if ($this->usesEnabled($this->model->evaluator->resolveGeneric($node, $scope))) {
                        return true;
                    }
                } catch (TlaError) {
                    // A name bound around it.
                }
            }
            $children = is_array($node) ? $node : ($node instanceof Node ? get_object_vars($node) : []);
            if ($children !== [] && $this->findEnabled($children, $scope)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Replaces the definitions that are visible by their bodies.
     *
     * @param array<string, true> $visible names of terms, as nameOf gives them
     * @param array<int, Term> $done results for these definitions
     */
    public function unfold(Term $term, array $visible, array &$done): Term
    {
        if (isset($done[$term->id])) {
            return $done[$term->id];
        }
        if ($term->args === [] && $term->op !== 'opr') {
            return $term;
        }
        $args = [];
        if ($term->binds !== 0) {
            $variable = Term::make('cst', [], "&{$term->id}");
            foreach (array_slice($term->args, 0, -1) as $arg) {
                $args[] = $this->unfold($arg, $visible, $done);
            }
            $body = $term->open($variable);
            $unfolded = $this->unfold($body, $visible, $done);
            $result = $unfolded === $body && $args === array_slice($term->args, 0, -1) ? $term : Term::bind($term->op, $variable, in_array($term->op, ['fun', 'map', 'lambda'], true) ? self::asValue($unfolded) : $unfolded, array_map(self::asValue(...), $args));
            return $done[$term->id] = $result;
        }
        foreach ($term->args as $arg) {
            $args[] = $this->unfold($arg, $visible, $done);
        }
        $result = self::rebuild($term, $args);
        if ($term->op === 'opr') {
            $name = rtrim($term->name, "'");
            $isPrimed = $name !== $term->name;
            foreach ([$name, '1' . substr($name, 1)] as $symbol) {
                if (!isset($visible[$symbol], $this->definitions[$symbol])) {
                    continue;
                }
                $body = $this->bodyOf($symbol, $isPrimed ? array_map(static fn (Term $arg) => $arg->unprime(), $args) : $args);
                if ($body !== null) {
                    // A recursive definition is replaced once.
                    $inner = $visible;
                    unset($inner[$symbol]);
                    $innerDone = [];
                    $body = $this->unfold($body, $inner, $innerDone);
                    $result = $isPrimed ? $body->prime() ?? $result : $body;
                }
                break;
            }
        }
        return $done[$term->id] = $result;
    }

    /** @param list<Term|null> $args */
    private function bodyOf(string $symbol, array $args): ?Term
    {
        if (in_array(null, $args, true)) {
            return null;
        }
        [$entry, $scope] = $this->definitions[$symbol];
        $outer = $this->instances[$scope][1] ?? [];
        $given = array_slice($args, 0, count($outer));
        if ($given !== $outer) {
            // The instance was made with other arguments, such as a variable bound since.
            $instance = $this->instances[$scope][2];
            if (count($instance->instance->params) !== count($outer)) {
                return null;
            }
            $scope = $this->instantiate($instance, $given, $instance->instance->span);
            $entry = $scope->entries[$entry->definition->name];
        }
        $args = array_slice($args, count($outer));
        if ($entry instanceof DefinedFunction) {
            return $this->functionOf($entry->definition, $entry->scope, []);
        }
        $names = [];
        foreach ($entry->definition->params as $position => $param) {
            $arg = $args[$position];
            $names[$param->name] = $param->arity === 0 ? $arg : new Operator($param->arity, static function (array $values) use ($arg): Term {
                foreach ($values as $value) {
                    $arg = $arg->open($value);
                }
                return $arg;
            });
        }
        return $this->elaborate($entry->definition->body, $entry->scope, $names);
    }

    /** Whether an instance puts something else than a variable in place of a variable around here. */
    private function replacesVariables(Scope $scope): bool
    {
        for (; $scope !== null && $scope->model === null; $scope = $scope->extender ?? $scope->parent) {
            $seen = [];
            foreach ($scope->entries as $name => $entry) {
                if (!$entry instanceof DeclaredVariable || $entry->scope !== $scope) {
                    continue;
                }
                $term = $this->declared($entry, [], new Span('', 0, 0));
                if ($term->op !== 'var' || isset($seen[$term->id])) {
                    return true;
                }
                $seen[$term->id] = true;
            }
        }
        return false;
    }

    /**
     * An ENABLED or a fairness condition. Inside an instance that replaces
     * variables by expressions it is about the variables of the instance, so
     * nothing is known of it but its name.
     */
    private function enabling(Term $term, Scope $scope): Term
    {
        return $term->level > 0 && $this->replacesVariables($scope)
            ? Term::make('opr', [$term], ($term->op === 'enabled' ? '2' : '3') . 'of instance')
            : $term;
    }

    /** An operator given as an argument, as a term: what it gives for a bound variable. */
    private function reify(Term|Operator $arg): Term
    {
        if ($arg instanceof Term) {
            return $arg;
        }
        $variables = array_map(fn (int $_position) => $this->fresh(), range(1, $arg->arity));
        $term = self::asValue(($arg->call)($variables));
        foreach (array_reverse($variables) as $variable) {
            $term = Term::bind('lambda', $variable, $term);
        }
        return $term;
    }

    /** @param list<Term|Operator> $args */
    private function builtin(string $name, array $args): Term
    {
        if (count($args) === 2 && $args[0] instanceof Term && $args[1] instanceof Term) {
            [$left, $right] = $args;
            switch ($name) {
                case '+':
                case '-':
                case '*':
                case '^':
                    return Term::make($name, $args);
                case '\div':
                    return Term::make('div', $args);
                case '%':
                    return Term::make('mod', $args);
                case '..':
                    return Term::make('range', $args);
                case '<=':
                case '<':
                    return Term::make($name, $args);
                case '>=':
                    return Term::make('<=', [$right, $left]);
                case '>':
                    return Term::make('<', [$right, $left]);
            }
        }
        if ($name === '-.' && $args[0] instanceof Term) {
            return $args[0]->op === 'num' ? Term::number(-(int) $args[0]->name) : Term::make('neg', $args);
        }
        if (in_array($name, ['Int', 'Nat', 'Real', 'STRING', 'BOOLEAN'], true)) {
            return Term::make($name);
        }
        return Term::make('opr', array_map($this->reify(...), $args), "0{$name}");
    }
}
