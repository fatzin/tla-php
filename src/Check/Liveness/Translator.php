<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Eval\LambdaOperator;
use TlaPhp\Eval\Levels;
use TlaPhp\Eval\LetThunk;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\Unary;

/**
 * Turns temporal formulas into Formula, as TLC's Liveness.astToLive: it goes
 * through definitions, LET, IF, CASE and quantifiers over constant sets, down
 * to the state predicates and actions, which it collects.
 */
final class Translator
{
    /** @var list<Predicate> what the literals stand for */
    public array $predicates = [];
    /** @var array<string, int> positions in $predicates of those without locals, by node and scope */
    private array $known = [];

    public function __construct(private readonly Evaluator $evaluator, private readonly Levels $levels)
    {
    }

    /**
     * @param array<string, mixed> $locals
     * @param bool $isPositive false to translate the negation
     */
    public function translate(Expr $expr, Scope $scope, array $locals, bool $isPositive = true): Formula
    {
        $level = $this->levels->of($expr, $scope, $this->levels->ofLocals($locals));
        if ($level < Levels::TEMPORAL) {
            if ($level === Levels::CONSTANT) {
                $this->evaluator->setStates(null);
                return Formula::constant($this->evaluator->evaluateBool($expr, $scope, $locals) === $isPositive);
            }
            return $this->literal($expr, $scope, $locals, $level === Levels::ACTION, $isPositive);
        }
        switch ($expr::class) {
            case Label::class:
                return $this->translate($expr->body, $scope, $locals, $isPositive);
            case Junction::class:
                return $this->junction($expr->operator, $expr->items, $scope, $locals, $isPositive);
            case Binary::class:
                return $this->binary($expr, $scope, $locals, $isPositive);
            case Unary::class:
                switch ($expr->operator) {
                    case '~':
                        return $this->translate($expr->operand, $scope, $locals, !$isPositive);
                    case '[]':
                    case '<>':
                        $operand = $this->translate($expr->operand, $scope, $locals, $isPositive);
                        return ($expr->operator === '[]') === $isPositive ? Formula::always($operand) : Formula::eventually($operand);
                }
                break;
            case Fairness::class:
                return $this->fairness($expr, $scope, $locals, $isPositive);
            case Quantified::class:
                $this->evaluator->setStates(null);
                $parts = [];
                foreach (iterator_to_array($this->evaluator->enumerateBounds($expr->bounds, $scope, $locals), false) as $bound) {
                    $parts[] = $this->translate($expr->body, $scope, $bound, $isPositive);
                }
                return ($expr->quantifier === '\A') === $isPositive ? Formula::all($parts) : Formula::any($parts);
            case IfThenElse::class:
                return Formula::any([
                    Formula::all([$this->translate($expr->condition, $scope, $locals), $this->translate($expr->then, $scope, $locals, $isPositive)]),
                    Formula::all([$this->translate($expr->condition, $scope, $locals, false), $this->translate($expr->else, $scope, $locals, $isPositive)]),
                ]);
            case CaseExpr::class:
                return $this->cases($expr, $scope, $locals, $isPositive);
            case LetIn::class:
                $this->evaluator->setStates(null);
                return $this->translate($expr->body, $scope, $this->evaluator->bindLet($expr->definitions, $scope, $locals), $isPositive);
            case OpApply::class:
                return $this->call($expr, $scope, $locals, $isPositive);
        }
        throw new TlaUnsupportedError('TLC cannot handle this temporal formula', $expr->span);
    }

    /** @param array<string, mixed> $locals */
    private function literal(Expr $expr, Scope $scope, array $locals, bool $isAction, bool $isPositive, ?int $guard = null): Formula
    {
        $key = $locals === [] ? spl_object_id($expr) . ':' . spl_object_id($scope) : null;
        $index = $key === null ? null : ($this->known[$key] ?? null);
        if ($index === null) {
            $index = count($this->predicates);
            $this->predicates[] = new Predicate($expr, $scope, $locals, $isAction, $guard);
            if ($key !== null) {
                $this->known[$key] = $index;
            }
        }
        return Formula::literal($index, $isAction, $isPositive);
    }

    /**
     * @param list<Expr> $items
     * @param array<string, mixed> $locals
     */
    private function junction(string $operator, array $items, Scope $scope, array $locals, bool $isPositive): Formula
    {
        $parts = array_map(fn (Expr $item) => $this->translate($item, $scope, $locals, $isPositive), $items);
        return ($operator === '/\\') === $isPositive ? Formula::all($parts) : Formula::any($parts);
    }

    /** @param array<string, mixed> $locals */
    private function binary(Binary $expr, Scope $scope, array $locals, bool $isPositive): Formula
    {
        $left = fn (bool $isPositive) => $this->translate($expr->left, $scope, $locals, $isPositive);
        $right = fn (bool $isPositive) => $this->translate($expr->right, $scope, $locals, $isPositive);
        switch ($expr->operator) {
            case '/\\':
            case '\/':
                return $this->junction($expr->operator, [$expr->left, $expr->right], $scope, $locals, $isPositive);
            case '=>':
                return $isPositive
                    ? Formula::any([$left(false), $right(true)])
                    : Formula::all([$left(true), $right(false)]);
            case '<=>':
            case '\equiv':
                return Formula::any([
                    Formula::all([$left(true), $right($isPositive)]),
                    Formula::all([$left(false), $right(!$isPositive)]),
                ]);
            case '~>':
                // P ~> Q is [](P => <>Q).
                return $isPositive
                    ? Formula::always(Formula::any([$left(false), Formula::eventually($right(true))]))
                    : Formula::eventually(Formula::all([$left(true), Formula::always($right(false))]));
        }
        throw new TlaUnsupportedError("TLC cannot handle `{$expr->operator}` in a temporal formula", $expr->span);
    }

    /**
     * `WF_v(A)` is `[]<>(~ENABLED <<A>>_v \/ <<A>>_v)`, and `SF_v(A)` is
     * `<>[]~ENABLED <<A>>_v \/ []<><<A>>_v`.
     *
     * @param array<string, mixed> $locals
     */
    private function fairness(Fairness $expr, Scope $scope, array $locals, bool $isPositive): Formula
    {
        $step = new AngleAction($expr->action, $expr->subscript, $expr->span);
        $enabled = $this->literal(new Unary('ENABLED', $step, $expr->span), $scope, $locals, false, true);
        $taken = $this->literal($step, $scope, $locals, true, true, $enabled->predicate);
        $disabled = Formula::literal($enabled->predicate, false, false);
        $notTaken = Formula::literal($taken->predicate, true, false);
        if ($expr->kind === 'WF') {
            return $isPositive
                ? Formula::always(Formula::eventually(Formula::any([$disabled, $taken])))
                : Formula::eventually(Formula::always(Formula::all([$enabled, $notTaken])));
        }
        return $isPositive
            ? Formula::strong($enabled, $taken)
            : Formula::all([Formula::always(Formula::eventually($enabled)), Formula::eventually(Formula::always($notTaken))]);
    }

    /** @param array<string, mixed> $locals */
    private function cases(CaseExpr $expr, Scope $scope, array $locals, bool $isPositive): Formula
    {
        $branches = [];
        $earlier = [];
        foreach ($expr->arms as $arm) {
            $branches[] = Formula::all([...$earlier, $this->translate($arm->condition, $scope, $locals), $this->translate($arm->value, $scope, $locals, $isPositive)]);
            $earlier[] = $this->translate($arm->condition, $scope, $locals, false);
        }
        if ($expr->other !== null) {
            $branches[] = Formula::all([...$earlier, $this->translate($expr->other, $scope, $locals, $isPositive)]);
        }
        return Formula::any($branches);
    }

    /** @param array<string, mixed> $locals */
    private function call(OpApply $expr, Scope $scope, array $locals, bool $isPositive): Formula
    {
        $local = $expr->prefix === [] ? ($locals[$expr->name] ?? null) : null;
        if ($local instanceof LetThunk && $local->body instanceof Expr) {
            return $this->translate($local->body, $local->scope, $local->locals, $isPositive);
        }
        $this->evaluator->setStates(null);
        if ($local instanceof LambdaOperator) {
            [$params, $body, $bodyScope, $bodyLocals, $callee] = [$local->params, $local->body, $local->scope, $local->locals, $local];
        } else {
            if ($local instanceof EntryOperator) {
                $callee = $local;
            } else {
                $callee = new EntryOperator(...$this->evaluator->resolve($expr, $scope, $locals));
            }
            if (!$callee->entry instanceof DefinedOperator) {
                throw new TlaUnsupportedError("TLC cannot handle the temporal formula `{$expr->name}`", $expr->span);
            }
            $definition = $callee->entry->definition;
            [$params, $body, $bodyScope, $bodyLocals] = [$definition->params, $definition->body, $callee->entry->scope, []];
        }
        if (count($params) !== count($expr->args)) {
            throw new TlaConfigError("`{$expr->name}` takes " . count($params) . ' arguments, got ' . count($expr->args));
        }
        foreach ($this->evaluator->makeArguments($callee, $expr->args, $scope, $locals) as $index => $arg) {
            $bodyLocals[$params[$index]->name] = $arg;
        }
        return $this->translate($body, $bodyScope, $bodyLocals, $isPositive);
    }
}
