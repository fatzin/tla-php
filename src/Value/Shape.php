<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/**
 * What kinds of values a value is made of, as a short text: enough to tell
 * that comparing it with another cannot be an error, whatever the two are.
 *
 * TLC refuses to compare values of different kinds, such as 1 and "a", also
 * inside others. So when a value is not in a set, it has to be compared with
 * each element to know whether that is FALSE or an error. Most sets hold values
 * of one or two shapes, and then their shapes are compared instead.
 *
 * `i`, `b`, `s` and `m` are an integer, a boolean, a string and an untyped
 * model value, and `mx` a model value of type x. `{..}` is a set and `<..>` a
 * tuple, with the shapes of the elements once each; `[a:..]` is a record and
 * `(..|..)` another function, with the shapes of its domain and its values.
 */
final class Shape
{
    /** Longer ones are not worth comparing: nothing is known then. */
    private const int MAX_LENGTH = 300;
    public const string UNKNOWN = '?';
    private const int MAX_PAIRS = 20000;

    /** @var array<string, bool> by two shapes, whether values of them can be compared */
    private static array $comparable = [];

    public static function of(Value $value): string
    {
        $shape = match (true) {
            $value instanceof IntValue => 'i',
            $value instanceof StringValue => 's',
            $value instanceof BoolValue => 'b',
            $value instanceof ModelValue => 'm' . $value->type,
            $value instanceof TupleValue => '<' . self::ofAll($value->elements) . '>',
            $value instanceof RecordValue => self::ofRecord($value),
            $value instanceof FunctionValue => '(' . self::ofAll($value->domain) . '|' . self::ofAll($value->values) . ')',
            $value instanceof IntervalValue => $value->low > $value->high ? '{}' : '{i}',
            $value instanceof EnumSetValue => '{' . self::ofAll($value->getElements()) . '}',
            default => self::UNKNOWN,
        };
        return strlen($shape) > self::MAX_LENGTH || str_contains($shape, self::UNKNOWN) ? self::UNKNOWN : $shape;
    }

    /** @param list<Value> $values */
    private static function ofAll(array $values): string
    {
        $shapes = [];
        foreach ($values as $value) {
            $shapes[$value->getShape()] = true;
        }
        ksort($shapes);
        return implode(',', array_keys($shapes));
    }

    private static function ofRecord(RecordValue $record): string
    {
        $shape = '[';
        foreach ($record->fields as $name => $value) {
            if (preg_match('/^\w+$/D', (string) $name) !== 1) {
                return self::UNKNOWN;
            }
            $shape .= "{$name}:{$value->getShape()};";
        }
        return $shape . ']';
    }

    /**
     * Whether two values of these shapes can always be compared for equality.
     * A false answer only means that this does not know.
     */
    public static function areComparable(string $left, string $right): bool
    {
        if ($left === self::UNKNOWN || $right === self::UNKNOWN) {
            return false;
        }
        $pair = "{$left} {$right}";
        if (!isset(self::$comparable[$pair])) {
            if (count(self::$comparable) >= self::MAX_PAIRS) {
                self::$comparable = [];
            }
            self::$comparable[$pair] = self::compare($left, $right);
        }
        return self::$comparable[$pair];
    }

    private static function compare(string $left, string $right): bool
    {
        if ($left === 'm' || $right === 'm') {
            // An untyped model value differs from anything else.
            return true;
        }
        if ($left[0] !== $right[0]) {
            return false;
        }
        switch ($left[0]) {
            case '{':
            case '<':
                return self::areAllComparable(self::split(substr($left, 1, -1), ','), self::split(substr($right, 1, -1), ','));
            case '[':
                $leftFields = self::fields($left);
                $rightFields = self::fields($right);
                if (array_keys($leftFields) !== array_keys($rightFields)) {
                    // Two records with other fields are different, as TLC says without looking at their values.
                    return true;
                }
                foreach ($leftFields as $name => $shape) {
                    if (!self::areComparable($shape, $rightFields[$name])) {
                        return false;
                    }
                }
                return true;
            case '(':
                [$leftDomain, $leftValues] = self::split(substr($left, 1, -1), '|');
                [$rightDomain, $rightValues] = self::split(substr($right, 1, -1), '|');
                return self::areAllComparable(self::split($leftDomain, ','), self::split($rightDomain, ','))
                    && self::areAllComparable(self::split($leftValues, ','), self::split($rightValues, ','));
        }
        return $left === $right;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function areAllComparable(array $left, array $right): bool
    {
        foreach ($left as $one) {
            foreach ($right as $other) {
                if (!self::areComparable($one, $other)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return array<string, string> */
    private static function fields(string $record): array
    {
        $fields = [];
        foreach (self::split(substr($record, 1, -1), ';') as $field) {
            [$name, $shape] = explode(':', $field, 2);
            $fields["={$name}"] = $shape;
        }
        return $fields;
    }

    /**
     * The parts between separators that are not inside brackets.
     *
     * @return list<string> without empty ones at the end
     */
    private static function split(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        for ($at = 0, $length = strlen($text); $at < $length; $at++) {
            if (str_contains('{<[(', $text[$at])) {
                $depth++;
            } elseif (str_contains('}>])', $text[$at])) {
                $depth--;
            } elseif ($depth === 0 && $text[$at] === $separator) {
                $parts[] = substr($text, $start, $at - $start);
                $start = $at + 1;
            }
        }
        if ($start < $length) {
            $parts[] = substr($text, $start);
        }
        return $parts;
    }
}
