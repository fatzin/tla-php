<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CaseArm;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;

/**
 * Names of subexpressions: `Inv!2` is the second conjunct of `Inv`, and
 * `Inv!2!(p)!1` a part of it with the bound variable replaced by `p`.
 *
 * The parser joins the steps to the name of the definition ("Inv!2!()!1") and
 * their arguments to its arguments. Such a name stands for an operator, made
 * here: its body is the subexpression, and its parameters those of the
 * definition followed by the names bound on the way.
 */
final class Selectors
{
    /** Steps that are not names, so that a name with one is a selector and not an operator of an instance. */
    public const array SYMBOLS = [':', '<<', '>>', '@', '()'];

    public static function isStep(string $name): bool
    {
        return ctype_digit($name) || in_array($name, self::SYMBOLS, true);
    }

    /** @param list<string> $steps */
    public static function select(string $name, OperatorDef $definition, array $steps, Span $span): OperatorDef
    {
        $params = $definition->params;
        $lets = [];
        $node = $definition->body;
        foreach ($steps as $step) {
            if ($step === ':') {
                continue;
            }
            while ($node instanceof Label && $node->name !== $step) {
                $node = $node->body;
            }
            if ($step === '()' || $step === '@') {
                [$names, $body] = self::binder($node) ?? throw self::error($name, $step, $node, $span);
                array_push($params, ...array_map(static fn (string $bound) => new OpDecl($bound, 0, $span), $names));
                $node = $body;
                continue;
            }
            if ($node instanceof LetIn) {
                $lets[] = $node->definitions;
            }
            if (!self::isStep($step)) {
                [$node, $labelParams] = self::named($node, $step) ?? throw self::error($name, $step, $node, $span);
                array_push($params, ...$labelParams);
                continue;
            }
            $index = match ($step) {
                '<<' => 0,
                '>>' => 1,
                default => (int) $step - 1,
            };
            $node = self::parts($node)[$index] ?? throw self::error($name, $step, $node, $span);
        }
        if (!$node instanceof Expr) {
            throw new TlaEvaluationError("`{$name}` does not name an expression", $span);
        }
        foreach (array_reverse($lets) as $definitions) {
            $node = new LetIn($definitions, $node, $node->span);
        }
        return new OperatorDef($name, $params, $node, false, $definition->span);
    }

    private static function error(string $name, string $step, Node $node, Span $span): TlaEvaluationError
    {
        $kind = strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', (string) preg_replace('/^.*\\\\/', '', $node::class)));
        return new TlaEvaluationError("`{$name}` names nothing: there is no `!{$step}` in an expression of kind {$kind}", $span);
    }

    /** @return array{list<string>, Node}|null the names an expression binds and what it binds them in */
    private static function binder(Node $node): ?array
    {
        [$bounds, $body] = match (true) {
            $node instanceof Quantified, $node instanceof FunctionCtor => [$node->bounds, $node->body],
            $node instanceof Choose => [[$node->bound], $node->body],
            $node instanceof SetFilter => [[$node->bound], $node->predicate],
            $node instanceof SetMap => [$node->bounds, $node->element],
            default => [null, null],
        };
        if ($node instanceof Lambda) {
            return [$node->params, $node->body];
        }
        return $bounds === null ? null : [array_merge(...array_map(static fn (Bound $bound) => $bound->names, $bounds)), $body];
    }

    /** @return array{Expr, list<OpDecl>}|null what a label, or a definition of a LET, names */
    private static function named(Node $node, string $name): ?array
    {
        if ($node instanceof LetIn) {
            foreach ($node->definitions as $definition) {
                if ($definition instanceof OperatorDef && $definition->name === $name) {
                    return [$definition->body, $definition->params];
                }
            }
        }
        return self::label($node, $name);
    }

    /** @return array{Expr, list<OpDecl>}|null */
    private static function label(mixed $node, string $name): ?array
    {
        if ($node instanceof Label) {
            return $node->name === $name
                ? [$node->body, array_map(static fn (string $param) => new OpDecl($param, 0, $node->span), $node->params)]
                : null;
        }
        if (!is_array($node) && !$node instanceof Node) {
            return null;
        }
        foreach (is_array($node) ? $node : get_object_vars($node) as $child) {
            $found = self::label($child, $name);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /** @return list<?Node> */
    private static function parts(Node $node): array
    {
        $sets = static fn (array $bounds) => array_map(static fn (Bound $bound) => $bound->set, $bounds);
        return match (true) {
            $node instanceof Junction => $node->items,
            $node instanceof Binary => [$node->left, $node->right],
            $node instanceof Unary, $node instanceof Postfix => [$node->operand],
            $node instanceof OpApply => $node->args,
            $node instanceof IfThenElse => [$node->condition, $node->then, $node->else],
            $node instanceof CaseExpr => $node->other === null ? $node->arms : [...$node->arms, $node->other],
            $node instanceof CaseArm => [$node->condition, $node->value],
            $node instanceof SetEnum, $node instanceof Tuple => $node->elements,
            $node instanceof Quantified, $node instanceof FunctionCtor, $node instanceof SetMap => $sets($node->bounds),
            $node instanceof Choose, $node instanceof SetFilter => $sets([$node->bound]),
            $node instanceof FunctionApply => [$node->function, count($node->args) === 1 ? $node->args[0] : new Tuple($node->args, $node->span)],
            $node instanceof FunctionSet => [$node->domain, $node->range],
            $node instanceof RecordCtor, $node instanceof RecordSet => array_values($node->fields),
            $node instanceof FieldAccess => [$node->record],
            $node instanceof Except => [$node->function],
            $node instanceof LetIn => [$node->body],
            $node instanceof BoxAction, $node instanceof AngleAction => [$node->action, $node->subscript],
            $node instanceof Fairness => [$node->subscript, $node->action],
            $node instanceof Assume => [$node->body],
            default => [],
        };
    }
}
