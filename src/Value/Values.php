<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Randomness;

/**
 * Equality, ordering, construction and printing of values, following TLC.
 *
 * Known deviation from TLC: TLC orders strings (and record fields, and model
 * values) by the order in which it first saw them, not alphabetically. TLA-PHP
 * orders them alphabetically, so sets of strings can print in another order.
 * Set equality and state counts are not affected.
 */
final class Values
{
    /** Prints lazy sets as they are written: -terse. */
    public static bool $isTerse = false;

    /** @param list<Value> $elements */
    public static function makeSet(array $elements): EnumSetValue
    {
        $elements = array_values($elements);
        $count = count($elements);
        try {
            // Most are made from a set, already in order.
            for ($index = 1; $index < $count && self::compare($elements[$index - 1], $elements[$index]) < 0; $index++);
            if ($index >= $count) {
                return new EnumSetValue($elements);
            }
        } catch (TlaEvaluationError) {
            // Sorting finds it again, and says which two cannot be compared.
        }
        $unique = [];
        foreach ($elements as $element) {
            $unique[$element->getKey()] ??= $element;
        }
        return new EnumSetValue(self::sort(array_values($unique)));
    }

    /** `S \cup T` of finite sets. */
    public static function union(SetValue $left, SetValue $right): EnumSetValue
    {
        $leftElements = $left->getElements();
        $rightElements = $right->getElements();
        if ($rightElements === []) {
            return $left->toEnum();
        }
        if ($leftElements === []) {
            return $right->toEnum();
        }
        try {
            if (count($rightElements) === 1) {
                return $left->toEnum()->with($rightElements[0]);
            }
            if (count($leftElements) === 1) {
                return $right->toEnum()->with($leftElements[0]);
            }
            return new EnumSetValue(self::merge($leftElements, $rightElements));
        } catch (TlaEvaluationError) {
            // Sorting them all finds it again, and says which two cannot be compared.
            return self::makeSet([...$leftElements, ...$rightElements]);
        }
    }

    /**
     * @param list<Value> $left in order
     * @param list<Value> $right in order
     * @return list<Value>
     */
    private static function merge(array $left, array $right): array
    {
        $merged = [];
        $at = 0;
        $count = count($right);
        foreach ($left as $element) {
            while ($at < $count && ($order = self::compare($right[$at], $element)) <= 0) {
                if ($order < 0) {
                    $merged[] = $right[$at];
                }
                $at++;
            }
            $merged[] = $element;
        }
        for (; $at < $count; $at++) {
            $merged[] = $right[$at];
        }
        return $merged;
    }

    /**
     * The value with its model values renamed, for symmetry: `map` sends a
     * model value's name to its image.
     *
     * @param array<string, Value> $map
     */
    public static function permute(Value $value, array $map): Value
    {
        return match (true) {
            $value instanceof ModelValue => $map[$value->name] ?? $value,
            $value instanceof IntValue, $value instanceof StringValue, $value instanceof BoolValue => $value,
            $value instanceof TupleValue => new TupleValue(array_map(fn (Value $element) => self::permute($element, $map), $value->elements)),
            $value instanceof RecordValue => new RecordValue(array_map(fn (Value $element) => self::permute($element, $map), $value->fields)),
            $value instanceof FunctionLike => self::makeFunction(
                array_map(fn (Value $element) => self::permute($element, $map), $value->getPairs()[0]),
                array_map(fn (Value $element) => self::permute($element, $map), $value->getPairs()[1]),
            ),
            $value instanceof IntervalValue => $value,
            $value instanceof SetValue && $value->isFinite() => self::makeSet(array_map(fn (Value $element) => self::permute($element, $map), $value->getElements())),
            default => $value,
        };
    }

    /**
     * A function from parallel lists, in its canonical form.
     *
     * @param list<Value> $domain no duplicates
     * @param list<Value> $values
     */
    public static function makeFunction(array $domain, array $values, bool $isSorted = false): FunctionLike
    {
        if ($domain === []) {
            return new TupleValue([]);
        }
        $isStrings = true;
        $isInts = true;
        foreach ($domain as $element) {
            $isStrings = $isStrings && $element instanceof StringValue;
            $isInts = $isInts && $element instanceof IntValue;
        }
        if ($isStrings) {
            $fields = [];
            foreach ($domain as $index => $element) {
                /** @var StringValue $element */
                $fields[$element->value] = $values[$index];
            }
            return new RecordValue($fields);
        }
        // The domain usually comes from a set, already in order.
        for ($index = 1, $count = count($domain); !$isSorted && $index < $count; $index++) {
            if (self::compare($domain[$index - 1], $domain[$index]) >= 0) {
                break;
            }
        }
        $isSorted = $isSorted || $index >= $count;
        if ($isSorted) {
            $sortedDomain = array_values($domain);
            $sortedValues = array_values($values);
        } else {
            $order = array_keys($domain);
            usort($order, fn (int $left, int $right) => self::compare($domain[$left], $domain[$right]));
            $sortedDomain = array_map(fn (int $index) => $domain[$index], $order);
            $sortedValues = array_map(fn (int $index) => $values[$index], $order);
        }
        if ($isInts) {
            $isTuple = true;
            foreach ($sortedDomain as $index => $element) {
                /** @var IntValue $element */
                if ($element->value !== $index + 1) {
                    $isTuple = false;
                    break;
                }
            }
            if ($isTuple) {
                return new TupleValue($sortedValues);
            }
        }
        return new FunctionValue($sortedDomain, $sortedValues);
    }

    /**
     * @template T of Value
     * @param list<T> $values
     * @return list<T>
     */
    public static function sort(array $values): array
    {
        usort($values, self::compare(...));
        return $values;
    }

    /** TLC's total order within a family. Comparing across families is an error. */
    public static function compare(Value $left, Value $right): int
    {
        if ($left === $right) {
            return 0;
        }
        if ($left instanceof ModelValue || $right instanceof ModelValue) {
            return self::compareModelValues($left, $right);
        }
        if ($left->getFamily() !== $right->getFamily()) {
            throw new TlaEvaluationError(
                "Attempted to compare {$left->getFamily()->value} " . self::format($left)
                . " with {$right->getFamily()->value} " . self::format($right),
            );
        }
        if ($left instanceof IntValue && $right instanceof IntValue) {
            return $left->value <=> $right->value;
        }
        if ($left instanceof BoolValue && $right instanceof BoolValue) {
            return $left->value <=> $right->value;
        }
        if ($left instanceof StringValue && $right instanceof StringValue) {
            return Text::compare($left->value, $right->value);
        }
        if ($left instanceof SetValue && $right instanceof SetValue) {
            $leftElements = $left->getElements();
            $rightElements = $right->getElements();
            $result = count($leftElements) <=> count($rightElements);
            for ($index = 0; $result === 0 && $index < count($leftElements); $index++) {
                $result = self::compare($leftElements[$index], $rightElements[$index]);
            }
            return $result;
        }
        if ($left instanceof TupleValue && $right instanceof TupleValue) {
            $leftElements = $left->elements;
            $rightElements = $right->elements;
            $result = count($leftElements) <=> count($rightElements);
            for ($index = 0; $result === 0 && $index < count($leftElements); $index++) {
                $result = self::compare($leftElements[$index], $rightElements[$index]);
            }
            return $result;
        }
        if ($left instanceof FunctionLike && $right instanceof FunctionLike) {
            [$leftDomain, $leftValues] = $left->getPairs();
            [$rightDomain, $rightValues] = $right->getPairs();
            $result = count($leftDomain) <=> count($rightDomain);
            for ($index = 0; $result === 0 && $index < count($leftDomain); $index++) {
                $result = self::compare($leftDomain[$index], $rightDomain[$index]);
            }
            for ($index = 0; $result === 0 && $index < count($leftValues); $index++) {
                $result = self::compare($leftValues[$index], $rightValues[$index]);
            }
            return $result;
        }
        throw new TlaEvaluationError('Cannot compare ' . self::format($left) . ' with ' . self::format($right));
    }

    private static function compareModelValues(Value $left, Value $right): int
    {
        if ($left instanceof ModelValue && $right instanceof ModelValue) {
            if ($left->type !== null && $right->type !== null && $left->type !== $right->type) {
                throw new TlaEvaluationError("Attempted to compare the differently-typed model values {$left->name} and {$right->name}");
            }
            return strcmp($left->name, $right->name) <=> 0;
        }
        $model = $left instanceof ModelValue ? $left : $right;
        $other = $left instanceof ModelValue ? $right : $left;
        /** @var ModelValue $model */
        if ($model->type !== null) {
            throw new TlaEvaluationError("Attempted to compare the typed model value {$model->name} and non-model value " . self::format($other));
        }
        return $left instanceof ModelValue ? -1 : 1;
    }

    /** TLC's `=`. Comparing across families is an error, except with untyped model values. */
    public static function equals(Value $left, Value $right): bool
    {
        if ($left === $right) {
            return true;
        }
        if ($left instanceof IntValue && $right instanceof IntValue) {
            return $left->value === $right->value;
        }
        if ($left instanceof StringValue && $right instanceof StringValue) {
            return $left->value === $right->value;
        }
        if ($left instanceof ModelValue || $right instanceof ModelValue) {
            if ($left instanceof ModelValue && $right instanceof ModelValue) {
                if ($left->type !== null && $right->type !== null && $left->type !== $right->type) {
                    throw new TlaEvaluationError("Attempted to check equality of the differently-typed model values {$left->name} and {$right->name}");
                }
                return $left->name === $right->name;
            }
            $model = $left instanceof ModelValue ? $left : $right;
            $other = $left instanceof ModelValue ? $right : $left;
            /** @var ModelValue $model */
            if ($model->type !== null) {
                throw new TlaEvaluationError("Attempted to check equality of the typed model value {$model->name} and the non-model value " . self::format($other));
            }
            return false;
        }
        if ($left->getFamily() !== $right->getFamily()) {
            throw new TlaEvaluationError(
                "Attempted to check equality of {$left->getFamily()->value} " . self::format($left)
                . " with {$right->getFamily()->value} " . self::format($right),
            );
        }
        if ($left instanceof SetValue && $right instanceof SetValue && (!$left->isFinite() || !$right->isFinite())) {
            if ($left->isFinite() !== $right->isFinite()) {
                return false;
            }
            if ($left->getKey() === $right->getKey()) {
                return true;
            }
            throw new TlaEvaluationError('TLC cannot decide whether the infinite sets ' . self::format($left) . ' and ' . self::format($right) . ' are equal');
        }
        return $left->getKey() === $right->getKey() || self::equalParts($left, $right);
    }

    /**
     * Compares two values that are known to differ part by part, as TLC does,
     * up to the first difference: `<<1>> = <<"a">>` is an error as `1 = "a"`
     * is, and `<<1>> = <<2, "a">>` is FALSE.
     *
     * @return false
     */
    private static function equalParts(Value $left, Value $right): bool
    {
        if ($left instanceof SetValue && $right instanceof SetValue) {
            if (!($left instanceof IntervalValue && $right instanceof IntervalValue) && $left->size() === $right->size()) {
                self::equalLists($left->getElements(), $right->getElements());
            }
            return false;
        }
        if ($left instanceof RecordValue && $right instanceof RecordValue) {
            if (array_keys($left->fields) === array_keys($right->fields)) {
                self::equalLists(array_values($left->fields), array_values($right->fields));
            }
            return false;
        }
        if ($left instanceof TupleValue && $right instanceof TupleValue) {
            if (count($left->elements) === count($right->elements)) {
                self::equalLists($left->elements, $right->elements);
            }
            return false;
        }
        if ($left instanceof FunctionLike && $right instanceof FunctionLike) {
            [$leftDomain, $leftValues] = $left->getPairs();
            [$rightDomain, $rightValues] = $right->getPairs();
            if (count($leftDomain) === count($rightDomain) && self::equalLists($leftDomain, $rightDomain)) {
                self::equalLists($leftValues, $rightValues);
            }
        }
        return false;
    }

    /**
     * @param list<Value> $left
     * @param list<Value> $right as many
     */
    private static function equalLists(array $left, array $right): bool
    {
        foreach ($left as $index => $value) {
            if (!self::equals($value, $right[$index])) {
                return false;
            }
        }
        return true;
    }

    /** A function in its canonical form: tuple, record or finite function. Lazy functions are enumerated. */
    public static function canonical(Value $value): Value
    {
        if ($value instanceof FunctionLike && !$value instanceof TupleValue && !$value instanceof RecordValue && !$value instanceof FunctionValue) {
            [$domain, $values] = $value->getPairs();
            return self::makeFunction($domain, $values);
        }
        return $value;
    }

    /** For a lazy set's `contains`: TLC refuses most membership tests of a wrong-typed value. */
    public static function failMembership(Value $value, SetValue $set): bool
    {
        if ($value instanceof ModelValue && $value->type === null) {
            return false;
        }
        throw new TlaEvaluationError('Attempted to check if ' . self::format($value) . ' is in ' . self::format($set));
    }

    /**
     * Every combination of one element from each list, in lexicographic order.
     *
     * @param list<list<Value>> $lists
     * @return \Generator<list<Value>>
     */
    public static function product(array $lists): \Generator
    {
        if ($lists === []) {
            yield [];
            return;
        }
        foreach ($lists as $list) {
            if ($list === []) {
                return;
            }
        }
        $count = count($lists);
        $positions = array_fill(0, $count, 0);
        while (true) {
            $combination = [];
            foreach ($positions as $listIndex => $position) {
                $combination[] = $lists[$listIndex][$position];
            }
            yield $combination;
            $listIndex = $count - 1;
            while ($listIndex >= 0) {
                $positions[$listIndex]++;
                if ($positions[$listIndex] < count($lists[$listIndex])) {
                    break;
                }
                $positions[$listIndex] = 0;
                $listIndex--;
            }
            if ($listIndex < 0) {
                return;
            }
        }
    }

    public static function format(Value $value): string
    {
        return match (true) {
            $value instanceof IntValue => (string) $value->value,
            $value instanceof BoolValue => $value->value ? 'TRUE' : 'FALSE',
            $value instanceof StringValue => '"' . strtr(Text::show($value->value), ['"' => '\"', '\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\f" => '\f', "\r" => '\r']) . '"',
            $value instanceof ModelValue => $value->name,
            $value instanceof TupleValue => '<<' . implode(', ', array_map(self::format(...), $value->elements)) . '>>',
            $value instanceof RecordValue => self::formatRecord($value),
            $value instanceof FunctionLike => self::formatFunction($value),
            $value instanceof IntervalValue => $value->low > $value->high ? '{}' : "{$value->low}..{$value->high}",
            $value instanceof InfiniteSetValue => $value->name,
            $value instanceof PowerSetValue && self::isExpanded($value, 7) => self::formatEnumerated($value),
            $value instanceof PowerSetValue => 'SUBSET ' . self::formatOperand($value->base),
            ($value instanceof FunctionSetValue || $value instanceof RecordSetValue || $value instanceof ProductSetValue)
                && self::isExpanded($value, 2000) => self::formatEnumerated($value),
            $value instanceof FunctionSetValue => '[' . self::format($value->domain) . ' -> ' . self::format($value->range) . ']',
            $value instanceof RecordSetValue => self::formatRecordSet($value),
            $value instanceof ProductSetValue => '(' . implode(' \X ', array_map(self::format(...), $value->sets)) . ')',
            $value instanceof SeqSetValue => 'Seq(' . self::format($value->base) . ')',
            $value instanceof SetOperationValue && !$value->isFinite() => '(' . self::format($value->left) . " {$value->operator} " . self::format($value->right) . ')',
            $value instanceof UnionSetValue && !$value->isFinite() => 'UNION ' . self::formatOperand($value->sets),
            $value instanceof \TlaPhp\Eval\AnySetValue => 'Any',
            $value instanceof SetValue && !$value->isFinite() => '{x \\in ' . (property_exists($value, 'base') ? self::format($value->base) : '?') . ' : ...}',
            $value instanceof SetValue => self::formatEnumerated($value),
            default => $value::class,
        };
    }

    /**
     * TLC prints a lazy set by its elements when it is small: SUBSET S when S has
     * fewer than 7 elements, other sets when they have fewer than 2000.
     */
    private static function isExpanded(SetValue $set, int $limit): bool
    {
        if (self::$isTerse || !$set->isFinite()) {
            return false;
        }
        return ($set instanceof PowerSetValue ? $set->base->size() : Randomness::estimateSize($set)) < $limit;
    }

    private static function formatEnumerated(SetValue $set): string
    {
        return '{' . implode(', ', array_map(self::format(...), $set->getElements())) . '}';
    }

    private static function formatOperand(Value $value): string
    {
        $text = self::format($value);
        return preg_match('/^[^{\[(].*( |\.\.)/', $text) === 1 ? "({$text})" : $text;
    }

    private static function formatRecord(RecordValue $value): string
    {
        $fields = [];
        foreach ($value->fields as $name => $field) {
            $fields[] = "{$name} |-> " . self::format($field);
        }
        return '[' . implode(', ', $fields) . ']';
    }

    private static function formatRecordSet(RecordSetValue $value): string
    {
        $fields = [];
        foreach ($value->fields as $name => $set) {
            $fields[] = "{$name}: " . self::format($set);
        }
        return '[' . implode(', ', $fields) . ']';
    }

    private static function formatFunction(FunctionLike $value): string
    {
        if (!$value instanceof FunctionValue) {
            $canonical = self::canonical($value);
            if (!$canonical instanceof FunctionValue) {
                return self::format($canonical);
            }
        }
        [$domain, $values] = $value->getPairs();
        if ($domain === []) {
            return '<<>>';
        }
        $pairs = [];
        foreach ($domain as $index => $element) {
            $pairs[] = self::format($element) . ' :> ' . self::format($values[$index]);
        }
        return '(' . implode(' @@ ', $pairs) . ')';
    }
}
