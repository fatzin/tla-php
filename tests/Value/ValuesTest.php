<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Value;

use PHPUnit\Framework\TestCase;
use TlaPhp\Check\Symmetry;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntervalValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\Shape;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\Text;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/** The short ways to compare and to build values, against the plain ones, on values made at random. */
final class ValuesTest extends TestCase
{
    protected function setUp(): void
    {
        mt_srand(1);
    }

    /** @param int $kinds how many kinds of values to mix */
    private static function value(int $depth, int $kinds): Value
    {
        $some = static fn (): array => array_map(static fn () => self::value($depth - 1, $kinds), array_fill(0, mt_rand(0, 3), 0));
        $fields = static fn (array $values): Value => $values === [] ? new TupleValue([]) : new RecordValue(array_combine(array_slice(['a', 'b', 'c'], 0, count($values)), $values));
        while (true) {
            try {
                return match (mt_rand($depth > 0 ? 0 : 5, 4 + $kinds)) {
                    0 => Values::makeSet($some()),
                    1 => new TupleValue($some()),
                    2 => $fields($some()),
                    3 => Values::makeFunction([IntValue::of(5), IntValue::of(7)], [self::value($depth - 1, $kinds), self::value($depth - 1, $kinds)]),
                    4 => new IntervalValue(mt_rand(0, 2), mt_rand(0, 3)),
                    5 => IntValue::of(mt_rand(0, 3)),
                    6 => new ModelValue(['m1', 'm2', 'm3'][mt_rand(0, 2)]),
                    7 => new StringValue(['x', 'y'][mt_rand(0, 1)]),
                    8 => new ModelValue(['p_1', 'p_2', 'q_1'][mt_rand(0, 2)]),
                    9 => BoolValue::of(mt_rand(0, 1) === 1),
                };
            } catch (TlaEvaluationError) {
                // Its elements cannot be in one set.
            }
        }
    }

    /** What a function returns, or the message of its error. */
    private static function outcome(\Closure $function): mixed
    {
        try {
            return $function();
        } catch (TlaEvaluationError $error) {
            return $error->getMessage();
        }
    }

    public function testValuesOfComparableShapesAreComparedWithoutAnError(): void
    {
        $comparable = $errors = 0;
        for ($i = 0; $i < 20000; $i++) {
            [$left, $right] = [self::value(2, 5), self::value(2, 5)];
            $isError = is_string(self::outcome(static fn () => Values::equals($left, $right)));
            if (Shape::areComparable($left->getShape(), $right->getShape())) {
                self::assertFalse($isError, "{$left} and {$right}");
                $comparable++;
            }
            $errors += $isError ? 1 : 0;
        }
        self::assertGreaterThan(1000, $comparable);
        self::assertGreaterThan(1000, $errors);
    }

    public function testMembershipOfSetsAndFunctionsIsAnErrorWhereAComparisonIs(): void
    {
        $answers = [0, 0, 0];
        for ($i = 0; $i < 10000; $i++) {
            $kinds = mt_rand(1, 5);
            $set = Values::makeSet([]);
            while ($set->getElements() === []) {
                $set = self::outcome(static fn () => Values::makeSet([self::value(1, $kinds), self::value(1, $kinds)]));
                $set = $set instanceof EnumSetValue ? $set : Values::makeSet([]);
            }
            do {
                $value = self::value(1, 5);
            } while (!$value instanceof SetValue && !$value instanceof FunctionLike);
            $expected = self::outcome(static function () use ($set, $value): bool {
                foreach ($set->getElements() as $element) {
                    if ($element->getKey() === $value->getKey()) {
                        return true;
                    }
                }
                foreach ($set->getElements() as $element) {
                    Values::equals($value, $element);
                }
                return false;
            });
            $actual = self::outcome(static fn () => $set->contains($value));
            self::assertSame(is_string($expected) ? 'error' : $expected, is_string($actual) ? 'error' : $actual, "{$value} \\in {$set}");
            $answers[is_string($expected) ? 2 : (int) $expected]++;
        }
        self::assertGreaterThan(100, min($answers));
    }

    public function testSetsAndUnionsAreSortedWithoutDuplicates(): void
    {
        $sets = $errors = 0;
        for ($i = 0; $i < 20000; $i++) {
            $kinds = mt_rand(1, 5);
            [$left, $right] = array_map(static function () use ($kinds): SetValue {
                do {
                    $set = self::value(2, $kinds);
                } while (!$set instanceof SetValue);
                return $set;
            }, [0, 1]);
            $all = [...$left->getElements(), ...$right->getElements()];
            $expected = self::outcome(static function () use ($all): string {
                $unique = [];
                foreach ($all as $element) {
                    $unique[$element->getKey()] = $element;
                }
                return implode(' ', array_map(strval(...), count($unique) < 2 ? array_values($unique) : Values::sort(array_values($unique))));
            });
            foreach ([static fn () => Values::union($left, $right), static fn () => Values::makeSet($all)] as $make) {
                $actual = self::outcome($make);
                self::assertSame($expected, $actual instanceof SetValue ? implode(' ', array_map(strval(...), $actual->getElements())) : $actual);
                $actual instanceof SetValue ? $sets++ : $errors++;
            }
        }
        self::assertGreaterThan(1000, $sets);
        self::assertGreaterThan(100, $errors);
    }

    /** Two states have one key exactly when a permutation makes one of the other. */
    public function testSymmetryGivesOneKeyToTheStatesThatPermutationsMapToEachOther(): void
    {
        [$a, $b, $c] = array_map(static fn (string $name) => new ModelValue($name), ['m1', 'm2', 'm3']);
        $group = [];
        foreach ([[$a, $c, $b], [$b, $a, $c], [$b, $c, $a], [$c, $a, $b], [$c, $b, $a]] as $images) {
            $group[] = array_combine(['m1', 'm2', 'm3'], $images);
        }
        $symmetry = new Symmetry($group);
        $text = static fn (array $state): string => implode(' ', array_map(static fn (Value $value) => $value->getKey(), $state));
        $keys = [];
        for ($i = 0; $i < 4000; $i++) {
            $state = ['x' => self::value(2, 2), 'y' => self::value(1, 2)];
            $orbit = [$text($state)];
            foreach ($group as $map) {
                $permuted = array_map(static fn (Value $value) => Values::permute($value, $map), $state);
                $orbit[] = $text($permuted);
                self::assertSame($symmetry->getKey($state), $symmetry->getKey($permuted));
            }
            $keys[$symmetry->getKey($state)][min($orbit)] = true;
        }
        self::assertGreaterThan(500, count($keys));
        self::assertSame([1], array_values(array_unique(array_map(count(...), $keys))));
    }

    public function testStringsAreComparedByTheirUtf16Units(): void
    {
        // U+FF5E is after the first unit of U+1F600, although its bytes are before.
        foreach ([1, 2] as $_) {
            self::assertSame(1, Text::compare("\u{FF5E}", "\u{1F600}"));
            self::assertSame(-1, Text::compare('a', "\u{FF5E}"));
            self::assertSame(-1, Text::compare('10', '9'));
            self::assertSame(0, Text::compare('7', '7'));
        }
    }
}
