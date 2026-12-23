<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\TestCase;
use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\Simulation;
use TlaPhp\Tests\Support\ChecksSpecifications;

final class CoverageTest extends TestCase
{
    use ChecksSpecifications;

    private const string LIGHTS = <<<'TLA'
        ---- MODULE Lights ----
        EXTENDS Naturals, TLC
        VARIABLES color, count
        vars == <<color, count>>
        Init == color = "red" /\ count = 0
        Change(from, to) ==
          /\ color = from
          /\ color' = to
          /\ UNCHANGED count
        Count ==
          /\ count < 3
          /\ count' = count + 1
          /\ UNCHANGED color
        Reset ==
          /\ count > 5
          /\ count' = 0
          /\ UNCHANGED color
        Twice(n) == LET double == n + n IN double + double
        Next ==
          \/ Change("red", "green") \/ Change("green", "red")
          \/ Count
          \/ Reset
        Spec == Init /\ [][Next]_vars
        TypeOK == /\ color \in {"red", "green"}
                  /\ count \in 0..3
        Even == \A n \in 0..count : Twice(n) >= n
        Bound == count < 3
        Forward == [][count' >= count]_vars
        ====
        TLA;
    private const string CONFIG = "SPECIFICATION Spec\nINVARIANT TypeOK Even\nCONSTRAINT Bound\nPROPERTY Forward\n";

    private static function report(string $output): string
    {
        self::assertSame(1, preg_match('/^The coverage statistics at .*\n((?:.*\n)*?)End of statistics\.$/m', $output, $match));
        return $match[1];
    }

    /** All of this is what TLC prints, except the times of the header. */
    public function testPrintsWhatTlcPrints(): void
    {
        [$result, $output] = self::check(self::LIGHTS, self::CONFIG, options: new CheckOptions(coverage: 1));
        self::assertCounts([0, 13, 6, 4], $result);
        self::assertSame(<<<'TEXT'
            <color line 3, col 11 to line 3, col 15 of module Lights>: 2
            <count line 3, col 18 to line 3, col 22 of module Lights>: 3
            <Init line 5, col 1 to line 5, col 4 of module Lights>: 1:1
              line 5, col 9 to line 5, col 34 of module Lights: 1
            <Change line 6, col 1 to line 6, col 16 of module Lights>: 1:6
              line 7, col 6 to line 7, col 17 of module Lights: 18
              |line 7, col 6 to line 7, col 10 of module Lights: 12
              |line 7, col 14 to line 7, col 17 of module Lights: 12
              line 8, col 6 to line 8, col 16 of module Lights: 6
              line 9, col 6 to line 9, col 20 of module Lights: 6
            <Count line 10, col 1 to line 10, col 5 of module Lights>: 4:6
              line 11, col 6 to line 11, col 14 of module Lights: 6
              line 12, col 6 to line 12, col 23 of module Lights: 6
              line 13, col 6 to line 13, col 20 of module Lights: 6
            <Reset line 14, col 1 to line 14, col 5 of module Lights>: 0:0
              line 15, col 6 to line 15, col 14 of module Lights: 6
              line 16, col 6 to line 16, col 15 of module Lights: 0
              line 17, col 6 to line 17, col 20 of module Lights: 0
            <TypeOK line 24, col 1 to line 24, col 6 of module Lights>
              line 24, col 11 to line 25, col 27 of module Lights: 8
            <Even line 26, col 1 to line 26, col 4 of module Lights>
              line 26, col 9 to line 26, col 41 of module Lights: 8
              |line 26, col 29 to line 26, col 41 of module Lights: 20
              |line 26, col 18 to line 26, col 25 of module Lights: 8
            <Bound line 27, col 1 to line 27, col 5 of module Lights>: 11:13
              line 27, col 10 to line 27, col 18 of module Lights: 13
            <Action line 28, col 14 to line 28, col 35 of module Lights>
              line 28, col 14 to line 28, col 35 of module Lights: 12

            TEXT, self::report($output));
    }

    public function testSaysWhichActionNeverHappenedAndWhy(): void
    {
        [, $output] = self::check(self::LIGHTS, self::CONFIG, options: new CheckOptions(coverage: 1));
        self::assertStringContainsString('Warning: The action <Reset line 14, col 1 to line 14, col 5 of module Lights> never happened. This was never true when it was evaluated: line 15, col 6 to line 15, col 14 of module Lights.', $output);
        self::assertSame(1, substr_count($output, 'never happened'));
        [, $output] = self::check(self::LIGHTS, self::CONFIG, options: new CheckOptions(coverage: 1, hasWarnings: false));
        self::assertStringNotContainsString('never happened', $output);
    }

    public function testNamesTheConditionThatStopsAnAction(): void
    {
        $source = <<<'TLA'
            ---- MODULE Never ----
            EXTENDS Naturals, Sequences
            VARIABLES x, q
            Init == x = 0 /\ q = <<>>
            Big(n) == n > 7
            A == Big(x) /\ x' = 0 /\ UNCHANGED q
            B == \E m \in {} : x' = m /\ UNCHANGED q
            C == x < 3 /\ Len(q) > 0 /\ q' = Tail(q) /\ UNCHANGED x
            D == (\E m \in 1..2 : m > 4) /\ x' = 1 /\ UNCHANGED q
            Up == x < 3 /\ x' = x + 1 /\ UNCHANGED q
            Next == A \/ B \/ C \/ D \/ Up
            ====
            TLA;
        [, $output] = self::check($source, "INIT Init\nNEXT Next\nCHECK_DEADLOCK FALSE\n", options: new CheckOptions(coverage: 1));
        preg_match_all('/The action <(\w+) .* never happened\. (.*)/', $output, $matches);
        self::assertSame(['A', 'B', 'C', 'D'], $matches[1]);
        self::assertSame([
            'This was never true when it was evaluated: line 6, col 6 to line 6, col 11 of module Never.',
            'The set of \E at line 7, col 6 to line 7, col 40 of module Never was always empty.',
            'This was never true when it was evaluated: line 8, col 15 to line 8, col 24 of module Never.',
            'This was never true when it was evaluated: line 9, col 7 to line 9, col 27 of module Never.',
        ], $matches[2]);
    }

    public function testIsTheSameWithSeveralWorkers(): void
    {
        $source = <<<'TLA'
            ---- MODULE Grid ----
            EXTENDS Naturals
            VARIABLES x, y, z
            vars == <<x, y, z>>
            Init == x = 0 /\ y = 0 /\ z = {}
            Right == x < 40 /\ x' = x + 1 /\ UNCHANGED <<y, z>>
            Up == \E d \in 1..2 : y + d < 40 /\ y' = y + d /\ UNCHANGED <<x, z>>
            Mark == x = y /\ z' = {x % 3} \cup z /\ UNCHANGED <<x, y>>
            Next == Right \/ Up \/ Mark
            Spec == Init /\ [][Next]_vars
            Square(n) == n * n
            Inv == Square(x) >= x /\ \A e \in z : e < 3
            ====
            TLA;
        $config = "SPECIFICATION Spec\nINVARIANT Inv\nCHECK_DEADLOCK FALSE\n";
        [$one, $first] = self::check($source, $config, options: new CheckOptions(coverage: 1));
        [$many, $second] = self::check($source, $config, options: new CheckOptions(coverage: 1), workers: 3);
        self::assertEquals($one, $many);
        self::assertSame(self::report($first), self::report($second));
    }

    public function testCountsASimulation(): void
    {
        [, $output] = self::check(self::LIGHTS, "SPECIFICATION Spec\n", new Simulation(5, 10), options: new CheckOptions(coverage: 1));
        self::assertStringContainsString('<Reset line 14, col 1 to line 14, col 5 of module Lights>: 0:0', self::report($output));
    }

    public function testIsNotPrintedWithoutTheOption(): void
    {
        [, $output] = self::check(self::LIGHTS, self::CONFIG);
        self::assertStringNotContainsString('coverage', $output);
        self::assertStringNotContainsString('never happened', $output);
    }
}
