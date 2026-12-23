<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Compiler;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/** What written code calls for the cases that it does not settle itself, errors above all. */
final class Runtime
{
    /** `f[x]` */
    public static function apply(Value $function, Value $arg, Span $span): Value
    {
        if (!$function instanceof FunctionLike) {
            throw new TlaEvaluationError('Attempted to apply the non-function ' . Values::format($function) . ' to an argument', $span);
        }
        return $function->apply($arg) ?? throw new TlaEvaluationError(
            'Attempted to apply function: ' . Values::format($function) . "\nto argument " . Values::format($arg)
            . ', which is not in the domain of the function.',
            $span,
        );
    }

    /** `r.name` */
    public static function field(Value $record, StringValue $name, Span $span): Value
    {
        if (!$record instanceof FunctionLike) {
            throw new TlaEvaluationError("Attempted to access field `{$name->value}` of the non-record " . Values::format($record), $span);
        }
        return $record->apply($name)
            ?? throw new TlaEvaluationError("Attempted to access nonexistent field `{$name->value}` of record " . Values::format($record), $span);
    }

    /** `DOMAIN f` */
    public static function domain(Value $function, Span $span): SetValue
    {
        if (!$function instanceof FunctionLike) {
            throw new TlaEvaluationError('Attempted to compute the domain of the non-function ' . Values::format($function), $span);
        }
        return $function->getDomain();
    }

    public static function isSubset(SetValue $left, SetValue $right): bool
    {
        foreach ($left->getElements() as $element) {
            if (!$right->contains($element)) {
                return false;
            }
        }
        return true;
    }

    /** A set to enumerate. */
    public static function finite(SetValue $set, Span $span): SetValue
    {
        if (!$set->isFinite()) {
            throw new TlaEvaluationError('TLC cannot enumerate the infinite set ' . Values::format($set), $span);
        }
        return $set;
    }

    /**
     * The parts of an element bound to `<<a, b>>`.
     *
     * @return list<Value>
     */
    public static function parts(Evaluator $evaluator, Bound $bound, Value $value): array
    {
        return $value instanceof TupleValue && count($value->elements) === count($bound->names)
            ? $value->elements
            : array_values($evaluator->bindBound($bound, $value, []));
    }

    /** What EXCEPT changes: the old value, or null after a warning when the argument is not in the domain. */
    public static function old(Value $function, Value $arg, Span $span, \Closure $onMissing): ?Value
    {
        if (!$function instanceof FunctionLike) {
            throw new TlaEvaluationError('Attempted to apply EXCEPT to the non-function ' . Values::format($function), $span);
        }
        $old = $function->apply($arg);
        if ($old === null) {
            $onMissing($function, $arg);
        }
        return $old;
    }

    /** Whether a conjunct of an action holds; anything but a boolean is an error. */
    public static function holds(Value $value, Span $span): bool
    {
        if (!$value instanceof BoolValue) {
            throw new TlaEvaluationError('In computing next states, TLC expected a boolean expression, but instead found ' . Values::format($value) . '.', $span);
        }
        return $value->value;
    }

    /** The function with a new value for an argument in its domain. */
    public static function with(FunctionLike $function, Value $arg, Value $value): Value
    {
        return Compiler::replace($function, $arg, $value);
    }

    /** `[x \in S |-> e]` from the elements of a finite S and the values. */
    public static function func(array $elements, array $values): FunctionLike
    {
        return Values::makeFunction($elements, $values, isSorted: true);
    }

    /** An int from an operator that gives one, such as `+`. */
    public static function int(Value $value): int
    {
        /** @var IntValue $value */
        return $value->value;
    }
}
