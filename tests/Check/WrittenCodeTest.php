<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Source\Loader;
use TlaPhp\Tests\Support\ChecksSpecifications;
use TlaPhp\Tests\Support\RandomSpecification;

/** A slow check goes on with PHP written for the model: its answers must be those of the closures. */
final class WrittenCodeTest extends TestCase
{
    use ChecksSpecifications;

    protected function tearDown(): void
    {
        putenv('TLA_PHP_WRITE');
    }

    /** @return array{0: int|string, 1: int, 2: int, 3: int, 4: string} */
    private static function answer(string $way, string $source, string $config): array
    {
        putenv("TLA_PHP_WRITE={$way}");
        try {
            [$result, $output] = self::check($source, $config);
        } catch (TlaError $error) {
            // The file is in another directory each time.
            return [$error::class, 0, 0, 0, preg_replace('/\S*tla-php-test-\w+\//', '', $error->getMessage())];
        }
        $output = preg_replace(['/\S*tla-php-test-\w+\//', '/^Finished in .*$/m'], '', $output);
        return [$result->exitCode, $result->generated, $result->distinct, $result->depth, $output];
    }

    /** @param array{int, int, int, int}|null $expected */
    private static function assertBothWays(string $source, string $config, ?array $expected = null): void
    {
        $closures = self::answer('0', $source, $config);
        self::assertSame($closures, self::answer('1', $source, $config), $source);
        if ($expected !== null) {
            self::assertSame($expected, array_slice($closures, 0, 4));
        }
    }

    /** The counts are those of TLC. */
    public function testActionsWithBranchesAndPrimedNames(): void
    {
        self::assertBothWays(<<<'TLA'
            ---- MODULE Sib ----
            EXTENDS Naturals, FiniteSets, Sequences
            VARIABLES x, y, z
            vars == <<x, y, z>>
            Set(v, e) == v' = e
            Init == x = 0 /\ y = 0 /\ z = {}
            A == LET n == x' + 1 IN
                 /\ x < 6
                 /\ \/ x' = x + 1 /\ y' = n
                    \/ x' = x + 2 /\ y' = n
                 /\ UNCHANGED z
            B == LET n == x' + y' IN \E i \in 1..3 : x' = i /\ y' \in {i, x} /\ z' = {n} \cup z /\ Cardinality(z') < 3
            C(k) == /\ Set(x, k) /\ IF k = 1 THEN Set(y, x' + 1) ELSE y' \in {4, 5}
                    /\ z' \subseteq {x', 2}
                    /\ \A j \in 1..3 : j # x' \/ y' > 0 \/ y' = 0
            E1 == x = 3 /\ UNCHANGED <<x, vars>> /\ (x' = 3 => y' = y)
            F == CASE x = 1 -> x' = 2 /\ y' = 0 /\ z' = z
                   [] x = 2 -> \E s \in [1..2 -> 0..1] : y' = s[1] + s[2] /\ x' = s[2] /\ z' = {Len(s)}
                   [] OTHER -> UNCHANGED vars
            Next == A \/ B \/ (\E k \in {1, 2} : C(k)) \/ E1 \/ F
            Inv == x < 8
            ====
            TLA, "INIT Init\nNEXT Next\nINVARIANT Inv\nCHECK_DEADLOCK FALSE\n", [0, 7864, 580, 10]);
    }

    /** A name used for a next value must keep that value while what follows branches. */
    public function testAPrimedNameIsStillKnownInTheNextBranch(): void
    {
        self::assertBothWays(<<<'TLA'
            ---- MODULE Kept ----
            EXTENDS Naturals
            VARIABLES x, y, z
            Init == x = 0 /\ y = 0 /\ z = 0
            Same(p) == IF x = 9 THEN 0 ELSE p
            Next == /\ x' = (x + 1) % 3
                    /\ LET n == Same(x' + 1) IN y' = n
                    /\ z' \in 0..2
            ====
            TLA, "INIT Init\nNEXT Next\n", [0, 31, 10, 4]);
    }

    /** The set of an inner loop is used again after its body gave variables other values. */
    public function testASetThatDependsOnTheNextStateIsUsedByEachTurnOfALoop(): void
    {
        self::assertBothWays(<<<'TLA'
            ---- MODULE Turns ----
            EXTENDS Naturals
            VARIABLES x, y
            Init == x = 0 /\ y = 0
            Next == /\ x' \in 1..2
                    /\ LET S == {x', x' + 1}
                           T == x'..(x' + 1)
                       IN \E i \in 1..2, j \in S, k \in T : y' = i * 100 + j * 10 + k
            ====
            TLA, "INIT Init\nNEXT Next\n", [0, 273, 17, 2]);
    }

    /** A constant LET is evaluated once: not one that asks for the level, and only when it is used. */
    public function testAConstantNameIsEvaluatedOnce(): void
    {
        $module = static fn (string $last): string => <<<TLA
            ---- MODULE Constant ----
            EXTENDS Integers, FiniteSets, TLC
            VARIABLES x, y
            Init == x = 0 /\\ y = 0
            Near(n) == LET around == {-1, 0, 1} \\ {0}
                           level == TLCGet("level") + 0
                           wrong == CHOOSE i \\in 1..3 : i > 5
                       IN Cardinality({n + d : d \\in around}) + level + (IF n > {$last} THEN wrong ELSE 0)
            Next == x < 3 /\\ x' = x + 1 /\\ y' = Near(x)
            Inv == y = 0 \\/ y = x + 2
            ====
            TLA;
        $config = "INIT Init\nNEXT Next\nINVARIANT Inv\nCHECK_DEADLOCK FALSE\n";
        self::assertBothWays($module('9'), $config, [0, 4, 4, 4]);
        self::assertBothWays($module('1'), $config);
        self::assertStringContainsString('CHOOSE', self::answer('1', $module('1'), $config)[4]);
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        for ($first = 0; $first < 300; $first += 50) {
            yield "from {$first}" => [$first];
        }
    }

    /** Errors included: the same message at the same place, with the same trace. */
    #[DataProvider('seeds')]
    public function testRandomSpecificationsHaveTheSameAnswer(int $first): void
    {
        for ($seed = $first; $seed < $first + 50; $seed++) {
            self::assertBothWays(RandomSpecification::make($seed), "CONSTANT N = 2\nINIT Init\nNEXT Next\nCONSTRAINT Bound\nINVARIANT Inv\nPROPERTY Step\nCHECK_DEADLOCK FALSE\n");
        }
    }

    /** Names of fields and strings are data: they never become PHP. */
    public function testStringsAreNotPartOfTheText(): void
    {
        self::assertBothWays(<<<'TLA'
            ---- MODULE Quotes ----
            VARIABLES x, y
            Init == x = "a" /\ y = [a |-> "'];exit(1);//"]
            Next == /\ x' = IF x = "a" THEN "\\'.$c[0].\"${x}" ELSE "a"
                    /\ y' = [y EXCEPT !["a"] = IF @ = "?><?php" THEN "'];exit(1);//" ELSE "?><?php"]
            Inv == y["a"] \in {"'];exit(1);//", "?><?php"}
            ====
            TLA, "INIT Init\nNEXT Next\nINVARIANT Inv\n", [0, 3, 2, 2]);
    }

    /** OPcache takes files only; both ways to load must give the same function. */
    public function testTheTextIsLoadedFromAFileOrEvaluated(): void
    {
        $usesFiles = new \ReflectionProperty(Loader::class, 'usesFiles');
        $before = $usesFiles->getValue();
        $files = static fn (): array => glob(sys_get_temp_dir() . '/tla-php-' . str_repeat('[0-9a-f]', 32) . '.php') ?: [];
        $there = $files();
        try {
            foreach ([true, false] as $way) {
                $usesFiles->setValue(null, $way);
                $function = Loader::load('return static fn (int $n) => [$n + 1, __FILE__];');
                [$value, $file] = $function(41);
                self::assertSame(42, $value);
                self::assertSame($way, !str_contains($file, "eval()'d code"));
                self::assertFileDoesNotExist($file);
            }
            self::assertSame([], array_diff($files(), $there));
        } finally {
            $usesFiles->setValue(null, $before);
        }
    }
}
