<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\InfiniteSetValue;
use TlaPhp\Value\IntervalValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\SeqSetValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\Text;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * The standard modules, implemented in PHP as TLC implements them in Java
 * (tlc2/module/*.java). Error messages follow TLC's.
 */
final class StandardModules
{
    /** @var array<string, array<string, BuiltinOperator>> */
    private static array $cache = [];

    /** @return array<string, BuiltinOperator>|null null when `name` is not a standard module */
    public static function get(string $name): ?array
    {
        if (isset(self::$cache[$name])) {
            return self::$cache[$name];
        }
        $operators = match ($name) {
            'Naturals' => self::naturals(),
            'Integers' => [...self::get('Naturals'), ...self::integers()],
            'Sequences' => self::sequences(),
            'FiniteSets' => self::finiteSets(),
            'TLC' => self::tlc(),
            'Bags' => self::bags(),
            'TLCExt' => self::tlcExt(),
            default => null,
        };
        if ($operators === null) {
            return null;
        }
        return self::$cache[$name] = $operators;
    }

    /** Whether some standard module has an operator with this name. */
    public static function has(string $name): bool
    {
        foreach (['Integers', 'Sequences', 'FiniteSets', 'TLC', 'Bags', 'TLCExt'] as $module) {
            if (isset(self::get($module)[$name])) {
                return true;
            }
        }
        return false;
    }

    /** `BOOLEAN` and `STRING`, which every module has. */
    public static function getCore(string $name): ?BuiltinOperator
    {
        return match ($name) {
            'BOOLEAN' => self::$cache['']['BOOLEAN'] ??= self::op('BOOLEAN', 0, fn () => Values::makeSet([BoolValue::of(false), BoolValue::of(true)])),
            'STRING' => self::$cache['']['STRING'] ??= self::op('STRING', 0, fn () => new InfiniteSetValue('STRING')),
            default => null,
        };
    }

    /** @param \Closure(Evaluator, list<mixed>): Value $implementation */
    public static function op(string $name, int $arity, \Closure $implementation, array $operatorParams = []): BuiltinOperator
    {
        return new BuiltinOperator($name, $arity, $implementation, $operatorParams);
    }

    /** @return array<string, BuiltinOperator> */
    private static function naturals(): array
    {
        $arithmetic = fn (string $symbol, \Closure $compute) => self::op($symbol, 2, function (Evaluator $_evaluator, array $args) use ($symbol, $compute): Value {
            $left = self::toInt($args[0], 'first', $symbol);
            $right = self::toInt($args[1], 'second', $symbol);
            return IntValue::of($compute($left, $right), "{$left}{$symbol}{$right}");
        });
        $comparison = fn (string $symbol, \Closure $compare) => self::op($symbol, 2, function (Evaluator $_evaluator, array $args) use ($symbol, $compare): Value {
            return BoolValue::of($compare(self::toInt($args[0], 'first', $symbol), self::toInt($args[1], 'second', $symbol)));
        });
        return [
            'Nat' => self::op('Nat', 0, fn () => new InfiniteSetValue('Nat')),
            '+' => $arithmetic('+', fn (int $left, int $right) => $left + $right),
            '-' => $arithmetic('-', fn (int $left, int $right) => $left - $right),
            '*' => $arithmetic('*', fn (int $left, int $right) => $left * $right),
            '^' => self::op('^', 2, function (Evaluator $_evaluator, array $args): Value {
                $base = self::toInt($args[0], 'first', '^');
                $exponent = self::toInt($args[1], 'second', '^');
                if ($exponent < 0) {
                    throw self::argumentError('second', '^', 'natural number', $args[1]);
                }
                if ($exponent === 0 && $base === 0) {
                    throw new TlaEvaluationError('0^0 is undefined.');
                }
                $result = 1;
                for ($step = 0; $step < $exponent; $step++) {
                    $result *= $base;
                    if ($result < IntValue::MIN || $result > IntValue::MAX) {
                        throw new TlaEvaluationError("Overflow in {$base}^{$exponent}. TLC integers are 32-bit.");
                    }
                }
                return IntValue::of($result);
            }),
            '<' => $comparison('<', fn (int $left, int $right) => $left < $right),
            '>' => $comparison('>', fn (int $left, int $right) => $left > $right),
            '<=' => $comparison('<=', fn (int $left, int $right) => $left <= $right),
            '>=' => $comparison('>=', fn (int $left, int $right) => $left >= $right),
            '%' => self::op('%', 2, function (Evaluator $_evaluator, array $args): Value {
                $left = self::toInt($args[0], 'first', '%');
                $right = self::toInt($args[1], 'second', '%');
                if ($right <= 0) {
                    throw self::argumentError('second', '%', 'positive number', $args[1]);
                }
                $remainder = $left % $right;
                return IntValue::of($remainder < 0 ? $remainder + $right : $remainder);
            }),
            '\div' => self::op('\div', 2, function (Evaluator $_evaluator, array $args): Value {
                $left = self::toInt($args[0], 'first', '\div');
                $right = self::toInt($args[1], 'second', '\div');
                if ($right === 0) {
                    throw new TlaEvaluationError('The second argument of \div is 0.');
                }
                if ($right < 0) {
                    throw self::argumentError('second', '\div', 'positive number', $args[1]); // as TLC does since December 2026
                }
                return IntValue::of(intdiv($left, $right) - ($left < 0 && $left % $right !== 0 ? 1 : 0));
            }),
            '..' => self::op('..', 2, fn (Evaluator $_evaluator, array $args) => new IntervalValue(
                self::toInt($args[0], 'first', '..'),
                self::toInt($args[1], 'second', '..'),
            )),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function integers(): array
    {
        return [
            'Int' => self::op('Int', 0, fn () => new InfiniteSetValue('Int')),
            '-.' => self::op('-.', 1, function (Evaluator $_evaluator, array $args): Value {
                $value = self::toInt($args[0], 'first', '-');
                return IntValue::of(-$value, "-{$value}");
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function sequences(): array
    {
        return [
            'Seq' => self::op('Seq', 1, fn (Evaluator $evaluator, array $args) => new SeqSetValue($evaluator->toSet($args[0]))),
            'Len' => self::op('Len', 1, function (Evaluator $_evaluator, array $args): Value {
                if ($args[0] instanceof StringValue) {
                    return IntValue::of(Text::getLength($args[0]->value));
                }
                return IntValue::of(count(self::toSeq($args[0], 'first', 'Len')));
            }),
            '\o' => self::op('\o', 2, function (Evaluator $_evaluator, array $args): Value {
                if ($args[0] instanceof StringValue && $args[1] instanceof StringValue) {
                    return new StringValue(Text::append($args[0]->value, $args[1]->value));
                }
                return new TupleValue([...self::toSeq($args[0], 'first', '\o'), ...self::toSeq($args[1], 'second', '\o')]);
            }),
            'Append' => self::op('Append', 2, fn (Evaluator $_evaluator, array $args) => new TupleValue([...self::toSeq($args[0], 'first', 'Append'), $args[1]])),
            'Head' => self::op('Head', 1, function (Evaluator $_evaluator, array $args): Value {
                $elements = self::toSeq($args[0], 'first', 'Head');
                if ($elements === []) {
                    throw new TlaEvaluationError('Attempted to apply Head to the empty sequence.');
                }
                return $elements[0];
            }),
            'Tail' => self::op('Tail', 1, function (Evaluator $_evaluator, array $args): Value {
                $elements = self::toSeq($args[0], 'first', 'Tail');
                if ($elements === []) {
                    throw new TlaEvaluationError('Attempted to apply Tail to the empty sequence.');
                }
                return new TupleValue(array_slice($elements, 1));
            }),
            'SubSeq' => self::op('SubSeq', 3, function (Evaluator $_evaluator, array $args): Value {
                $isString = $args[0] instanceof StringValue;
                $begin = self::toInt($args[1], 'second', 'SubSeq');
                $end = self::toInt($args[2], 'third', 'SubSeq');
                if ($begin > $end) {
                    return $isString ? new StringValue('') : new TupleValue([]);
                }
                $length = $isString ? Text::getLength($args[0]->value) : count(self::toSeq($args[0], 'first', 'SubSeq'));
                if ($begin < 1 || $begin > $length) {
                    throw new TlaEvaluationError('The second argument of SubSeq must be in the domain of its first argument:' . "\n" . Values::format($args[0]) . "\nbut instead it is\n{$begin}");
                }
                if ($end < 1 || $end > $length) {
                    throw new TlaEvaluationError('The third argument of SubSeq must be in the domain of its first argument:' . "\n" . Values::format($args[0]) . "\nbut instead it is\n{$end}");
                }
                return $isString
                    ? new StringValue(Text::cut($args[0]->value, $begin - 1, $end - $begin + 1))
                    : new TupleValue(array_slice(self::toSeq($args[0], 'first', 'SubSeq'), $begin - 1, $end - $begin + 1));
            }),
            'SelectSeq' => self::op('SelectSeq', 2, function (Evaluator $evaluator, array $args): Value {
                $test = $args[1];
                $kept = [];
                foreach (self::toSeq($args[0], 'first', 'SelectSeq') as $element) {
                    if ($evaluator->toBool($test->call($evaluator, [$element], self::span()))) {
                        $kept[] = $element;
                    }
                }
                return new TupleValue($kept);
            }, operatorParams: [1]),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function finiteSets(): array
    {
        return [
            'IsFiniteSet' => self::op('IsFiniteSet', 1, fn (Evaluator $evaluator, array $args) => BoolValue::of($evaluator->toSet($args[0])->isFinite())),
            'Cardinality' => self::op('Cardinality', 1, function (Evaluator $evaluator, array $args): Value {
                $set = $evaluator->toSet($args[0]);
                if (!$set->isFinite()) {
                    throw new TlaEvaluationError('Attempted to compute cardinality of the infinite set ' . Values::format($set));
                }
                return IntValue::of($set->size());
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function tlc(): array
    {
        return [
            'Print' => self::op('Print', 2, function (Evaluator $evaluator, array $args): Value {
                ($evaluator->output)(Values::format($args[0]) . '  ' . Values::format($args[1]));
                return $args[1];
            }),
            'PrintT' => self::op('PrintT', 1, function (Evaluator $evaluator, array $args): Value {
                ($evaluator->output)(Values::format($args[0]));
                return BoolValue::of(true);
            }),
            'Assert' => self::op('Assert', 2, function (Evaluator $evaluator, array $args): Value {
                if (!$evaluator->toBool($args[0])) {
                    throw new TlaAssertionError("The first argument of Assert evaluated to FALSE; the second argument was:\n" . Values::format($args[1]));
                }
                return BoolValue::of(true);
            }),
            'JavaTime' => self::op('JavaTime', 0, fn () => IntValue::of(time() & IntValue::MAX)),
            'TLCGet' => self::op('TLCGet', 1, function (Evaluator $evaluator, array $args): Value {
                $key = $args[0] instanceof IntValue ? $args[0]->value : Values::format($args[0]);
                if ($args[0] instanceof StringValue) {
                    $statistic = $evaluator->statistics === null
                        ? ($args[0]->value === 'level' ? IntValue::of(0) : null)
                        : ($evaluator->statistics)($args[0]->value);
                    if ($statistic !== null) {
                        return $statistic;
                    }
                }
                if ($args[0] instanceof StringValue && $args[0]->value === '-Dtlc2.tool.impl.Tool.cdot') {
                    // A specification asks whether TLC was started with support for \cdot, which is always there here.
                    return new StringValue('true');
                }
                return $evaluator->registers[$key] ?? throw new TlaEvaluationError('TLCGet(' . Values::format($args[0]) . ') has no value; set it with TLCSet first.');
            }),
            'TLCSet' => self::op('TLCSet', 2, function (Evaluator $evaluator, array $args): Value {
                $key = $args[0] instanceof IntValue ? $args[0]->value : Values::format($args[0]);
                if ($args[0] instanceof StringValue && $args[0]->value === 'exit') {
                    $evaluator->isStopRequested = $evaluator->isStopRequested || $evaluator->toBool($args[1]);
                    return BoolValue::of(true);
                }
                $evaluator->registers[$key] = $args[1];
                return BoolValue::of(true);
            }),
            ':>' => self::op(':>', 2, fn (Evaluator $_evaluator, array $args) => Values::makeFunction([$args[0]], [$args[1]])),
            '@@' => self::op('@@', 2, function (Evaluator $_evaluator, array $args): Value {
                [$leftDomain, $leftValues] = self::toFunction($args[0], 'first', '@@')->getPairs();
                [$rightDomain, $rightValues] = self::toFunction($args[1], 'second', '@@')->getPairs();
                $domain = $leftDomain;
                $values = $leftValues;
                $seen = [];
                foreach ($leftDomain as $element) {
                    $seen[$element->getKey()] = true;
                }
                foreach ($rightDomain as $index => $element) {
                    if (!isset($seen[$element->getKey()])) {
                        $domain[] = $element;
                        $values[] = $rightValues[$index];
                    }
                }
                return Values::makeFunction($domain, $values);
            }),
            'Permutations' => self::op('Permutations', 1, function (Evaluator $evaluator, array $args): Value {
                $elements = $evaluator->toSet($args[0])->getElements();
                $permutations = [];
                foreach (self::permute($elements) as $image) {
                    $permutations[] = Values::makeFunction($elements, $image);
                }
                return Values::makeSet($permutations);
            }),
            'SortSeq' => self::op('SortSeq', 2, function (Evaluator $evaluator, array $args): Value {
                $elements = self::toSeq($args[0], 'first', 'SortSeq');
                $less = $args[1];
                usort($elements, function (Value $left, Value $right) use ($evaluator, $less): int {
                    if ($evaluator->toBool($less->call($evaluator, [$left, $right], self::span()))) {
                        return -1;
                    }
                    return $evaluator->toBool($less->call($evaluator, [$right, $left], self::span())) ? 1 : 0;
                });
                return new TupleValue($elements);
            }, operatorParams: [1]),
            'RandomElement' => self::op('RandomElement', 1, function (Evaluator $evaluator, array $args): Value {
                return $evaluator->randomness->pickElement($evaluator->toSet($args[0]))
                    ?? throw new TlaEvaluationError('Attempted to apply RandomElement to the empty set.');
            }),
            'Any' => self::op('Any', 0, fn () => new AnySetValue()),
            'ToString' => self::op('ToString', 1, fn (Evaluator $_evaluator, array $args) => new StringValue(Values::format($args[0]))),
            'TLCEval' => self::op('TLCEval', 1, fn (Evaluator $_evaluator, array $args) => $args[0]),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function tlcExt(): array
    {
        $register = static fn (Value $key) => $key instanceof IntValue ? $key->value : Values::format($key);
        return [
            'AssertEq' => self::op('AssertEq', 2, function (Evaluator $evaluator, array $args): Value {
                if (!Values::equals($args[0], $args[1])) {
                    ($evaluator->output)(Values::format($args[0]) . ' # ' . Values::format($args[1]));
                    return BoolValue::of(false);
                }
                return BoolValue::of(true);
            }),
            'TLCModelValue' => self::op('TLCModelValue', 1, fn (Evaluator $_evaluator, array $args) => new ModelValue(self::toString($args[0], 'first', 'TLCModelValue'))),
            'TLCNoOp' => self::op('TLCNoOp', 1, fn (Evaluator $_evaluator, array $args) => $args[0]),
            // Its second argument is evaluated by Compiler::compileBuiltin, which catches the error.
            'AssertError' => self::op('AssertError', 2, fn () => BoolValue::of(true)),
            'TLCGetOrDefault' => self::op('TLCGetOrDefault', 2, fn (Evaluator $evaluator, array $args) => $evaluator->registers[$register($args[0])] ?? $args[1]),
            'TLCGetAndSet' => self::op('TLCGetAndSet', 4, function (Evaluator $evaluator, array $args) use ($register): Value {
                $key = $register($args[0]);
                $old = $evaluator->registers[$key] ?? $args[3];
                $evaluator->registers[$key] = $args[1]->call($evaluator, [$old, $args[2]], self::span());
                return $old;
            }, operatorParams: [1]),
            'TLCDefer' => self::op('TLCDefer', 1, fn () => BoolValue::of(true)),
            'TLCCache' => self::op('TLCCache', 2, fn (Evaluator $_evaluator, array $args) => $args[0]),
            'TLCFP' => self::op('TLCFP', 1, fn (Evaluator $_evaluator, array $args) => IntValue::of(unpack('l', hash('xxh128', $args[0]->getKey(), true))[1])),
            // TLC asks the user to pick a successor when the argument is FALSE.
            'PickSuccessor' => self::op('PickSuccessor', 1, fn () => BoolValue::of(true)),
            'CounterExample' => self::op('CounterExample', 0, fn (Evaluator $evaluator) => ($evaluator->statistics === null ? null : ($evaluator->statistics)('counterexample'))
                ?? throw new TlaEvaluationError('CounterExample has a value in a POSTCONDITION only.')),
            'ToTrace' => self::op('ToTrace', 1, function (Evaluator $evaluator, array $args): Value {
                $states = self::toFunction($args[0], 'first', 'ToTrace')->apply(new StringValue('state'))
                    ?? throw self::argumentError('first', 'ToTrace', 'counterexample', $args[0]);
                $trace = [];
                foreach ($evaluator->toSet($states)->getElements() as $state) {
                    [$position, $value] = self::toSeq($state, 'first', 'ToTrace');
                    $trace[self::toInt($position, 'first', 'ToTrace')] = $value;
                }
                ksort($trace);
                return new TupleValue(array_values($trace));
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function bags(): array
    {
        $counts = function (Value $bag, string $position, string $operator): array {
            [$domain, $values] = self::toFunction($bag, $position, $operator)->getPairs();
            $counts = [];
            foreach ($domain as $index => $element) {
                $counts[$element->getKey()] = [$element, self::toInt($values[$index], $position, $operator)];
            }
            return $counts;
        };
        $fromCounts = function (array $counts): Value {
            $domain = [];
            $values = [];
            foreach ($counts as [$element, $count]) {
                if ($count > 0) {
                    $domain[] = $element;
                    $values[] = IntValue::of($count);
                }
            }
            return Values::makeFunction($domain, $values);
        };
        return [
            'EmptyBag' => self::op('EmptyBag', 0, fn () => new TupleValue([])),
            'IsABag' => self::op('IsABag', 1, function (Evaluator $_evaluator, array $args): Value {
                if (!$args[0] instanceof FunctionLike) {
                    return BoolValue::of(false);
                }
                foreach ($args[0]->getPairs()[1] as $count) {
                    if (!$count instanceof IntValue || $count->value <= 0) {
                        return BoolValue::of(false);
                    }
                }
                return BoolValue::of(true);
            }),
            'BagToSet' => self::op('BagToSet', 1, fn (Evaluator $_evaluator, array $args) => self::toFunction($args[0], 'first', 'BagToSet')->getDomain()),
            'SetToBag' => self::op('SetToBag', 1, function (Evaluator $evaluator, array $args): Value {
                $elements = $evaluator->toSet($args[0])->getElements();
                return Values::makeFunction($elements, array_fill(0, count($elements), IntValue::of(1)));
            }),
            'BagIn' => self::op('BagIn', 2, fn (Evaluator $_evaluator, array $args) => BoolValue::of(self::toFunction($args[1], 'second', 'BagIn')->apply($args[0]) !== null)),
            'CopiesIn' => self::op('CopiesIn', 2, fn (Evaluator $_evaluator, array $args) => self::toFunction($args[1], 'second', 'CopiesIn')->apply($args[0]) ?? IntValue::of(0)),
            'BagCardinality' => self::op('BagCardinality', 1, function (Evaluator $_evaluator, array $args) use ($counts): Value {
                $total = 0;
                foreach ($counts($args[0], 'first', 'BagCardinality') as [, $count]) {
                    $total += $count;
                }
                return IntValue::of($total, 'BagCardinality');
            }),
            '(+)' => self::op('(+)', 2, function (Evaluator $_evaluator, array $args) use ($counts, $fromCounts): Value {
                $result = $counts($args[0], 'first', '(+)');
                foreach ($counts($args[1], 'second', '(+)') as $key => [$element, $count]) {
                    $result[$key] = [$element, ($result[$key][1] ?? 0) + $count];
                }
                return $fromCounts($result);
            }),
            '(-)' => self::op('(-)', 2, function (Evaluator $_evaluator, array $args) use ($counts, $fromCounts): Value {
                $result = $counts($args[0], 'first', '(-)');
                foreach ($counts($args[1], 'second', '(-)') as $key => [, $count]) {
                    if (isset($result[$key])) {
                        $result[$key][1] -= $count;
                    }
                }
                return $fromCounts($result);
            }),
            'BagUnion' => self::op('BagUnion', 1, function (Evaluator $evaluator, array $args) use ($counts, $fromCounts): Value {
                $result = [];
                foreach ($evaluator->toSet($args[0])->getElements() as $bag) {
                    foreach ($counts($bag, 'first', 'BagUnion') as $key => [$element, $count]) {
                        $result[$key] = [$element, ($result[$key][1] ?? 0) + $count];
                    }
                }
                return $fromCounts($result);
            }),
            '\sqsubseteq' => self::op('\sqsubseteq', 2, function (Evaluator $_evaluator, array $args) use ($counts): Value {
                $right = $counts($args[1], 'second', '\sqsubseteq');
                foreach ($counts($args[0], 'first', '\sqsubseteq') as $key => [, $count]) {
                    if ($count > ($right[$key][1] ?? 0)) {
                        return BoolValue::of(false);
                    }
                }
                return BoolValue::of(true);
            }),
            'SubBag' => self::op('SubBag', 1, function (Evaluator $_evaluator, array $args) use ($counts, $fromCounts): Value {
                $entries = array_values($counts($args[0], 'first', 'SubBag'));
                $choices = array_map(fn (array $entry) => array_map(fn (int $count) => IntValue::of($count), range(0, $entry[1])), $entries);
                $bags = [];
                foreach (Values::product($choices) as $chosen) {
                    $bags[] = $fromCounts(array_map(fn (array $entry, IntValue $count) => [$entry[0], $count->value], $entries, $chosen));
                }
                return Values::makeSet($bags);
            }),
            'BagOfAll' => self::op('BagOfAll', 2, function (Evaluator $evaluator, array $args) use ($counts, $fromCounts): Value {
                $result = [];
                foreach ($counts($args[1], 'second', 'BagOfAll') as [$element, $count]) {
                    $image = $args[0]->call($evaluator, [$element], self::span());
                    $key = $image->getKey();
                    $result[$key] = [$image, ($result[$key][1] ?? 0) + $count];
                }
                return $fromCounts($result);
            }, operatorParams: [0]),
        ];
    }

    // Helpers

    public static function toInt(mixed $value, string $position, string $operator): int
    {
        if (!$value instanceof IntValue) {
            throw self::argumentError($position, $operator, 'integer', $value);
        }
        return $value->value;
    }

    public static function toString(mixed $value, string $position, string $operator): string
    {
        if (!$value instanceof StringValue) {
            throw self::argumentError($position, $operator, 'string', $value);
        }
        return $value->value;
    }

    /** @return list<Value> */
    public static function toSeq(mixed $value, string $position, string $operator): array
    {
        $value = $value instanceof Value ? Values::canonical($value) : $value;
        if (!$value instanceof TupleValue) {
            throw self::argumentError($position, $operator, 'sequence', $value);
        }
        return $value->elements;
    }

    public static function toFunction(mixed $value, string $position, string $operator): FunctionLike
    {
        if (!$value instanceof FunctionLike) {
            throw self::argumentError($position, $operator, 'function', $value);
        }
        return $value;
    }

    public static function argumentError(string $position, string $operator, string $expected, mixed $value): TlaEvaluationError
    {
        $shown = $value instanceof Value ? Values::format($value) : 'an operator';
        $article = $expected === 'integer' ? 'an' : 'a';
        return new TlaEvaluationError("The {$position} argument of {$operator} should be {$article} {$expected}, but instead it is:\n{$shown}");
    }

    /**
     * @param list<Value> $elements
     * @return \Generator<list<Value>>
     */
    public static function permute(array $elements): \Generator
    {
        if (count($elements) <= 1) {
            yield $elements;
            return;
        }
        foreach ($elements as $index => $element) {
            $rest = $elements;
            array_splice($rest, $index, 1);
            foreach (self::permute($rest) as $permutation) {
                yield [$element, ...$permutation];
            }
        }
    }

    public static function span(): Span
    {
        return new Span('<builtin>', 0, 0);
    }
}
