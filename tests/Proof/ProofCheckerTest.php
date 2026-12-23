<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Proof;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Eval\Model;
use TlaPhp\Proof\ObligationGenerator;
use TlaPhp\Proof\ProofChecker;
use TlaPhp\Proof\Term;
use TlaPhp\Proof\Verdict;
use TlaPhp\Syntax\Parser;

final class ProofCheckerTest extends TestCase
{
    private const string PETERSON = __DIR__ . '/../fixtures/proofs/Peterson.tla';

    protected function tearDown(): void
    {
        Term::reset();
    }

    public function testProvesPetersonsAlgorithm(): void
    {
        self::assertSame([], self::getUnproved((string) file_get_contents(self::PETERSON)));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function provideMistakes(): iterable
    {
        yield 'a wait that is skipped' => ['IF turn = Not(self) THEN', 'IF turn # Not(self) THEN', ['Safety <3>2']];
        yield 'an invariant that does not hold at first' => ['/\ turn = 0', '/\ turn = 2', ['Safety <1>1']];
        yield 'a definition that is not cited' => ['BY <1>1, <1>2, <1>3, PTL DEF Spec', 'BY <1>1, <1>2, <1>3, PTL', ['Safety <1>4']];
        yield 'a fact that is not cited' => ['BY <1>1, <1>2, <1>3, PTL DEF Spec', 'BY <1>1, <1>3, PTL DEF Spec', ['Safety <1>4']];
        yield 'a case that is left out' => ['<3>. QED BY <3>1, <3>2 DEF Next', '<3>. QED BY <3>2 DEF Next', ['Safety <3>']];
    }

    /** @param list<string> $unproved */
    #[DataProvider('provideMistakes')]
    public function testFindsTheStepWithAMistake(string $right, string $wrong, array $unproved): void
    {
        $source = str_replace($right, $wrong, (string) file_get_contents(self::PETERSON), $count);
        self::assertSame(1, $count);
        self::assertSame($unproved, array_keys(self::getUnproved($source)));
    }

    public function testProvesWhatIsTrueAndNothingElse(): void
    {
        $directory = dirname(self::PETERSON);
        self::assertSame([], array_keys(self::getUnproved((string) file_get_contents("{$directory}/Valid.tla"))));

        $invalid = (string) file_get_contents("{$directory}/Invalid.tla");
        $theorems = preg_match_all('/^THEOREM (w\d+)/m', $invalid, $matches);
        self::assertGreaterThan(60, $theorems);
        $unproved = array_unique(array_map(static fn (string $name) => explode(' ', $name)[0], array_keys(self::getUnproved($invalid))));
        self::assertSame([], array_values(array_diff($matches[1], $unproved)));
    }

    /** A definition must not get the meaning that another one of the same name has. */
    public function testKeepsDefinitionsOfTheSameNameApart(): void
    {
        self::assertSame(['a', 'b', 'c', 'd'], array_keys(self::getUnproved(<<<'TLA'
            ---- MODULE Own ----
            EXTENDS Integers
            Len(s) == 7
            Cardinality(S) == 3
            IsFiniteSet(S) == FALSE
            Tail(s) == s
            THEOREM a == Len(<<1>>) = 1 OBVIOUS
            THEOREM b == IsFiniteSet({1}) OBVIOUS
            THEOREM c == Cardinality({1}) = 1 OBVIOUS
            THEOREM d == Tail(<<1, 2>>) = <<2>> OBVIOUS
            THEOREM e == Len(<<1>>) = 7 BY DEF Len
            ====
            TLA)));
        $directory = sys_get_temp_dir() . '/tla-php-' . getmypid();
        mkdir($directory);
        try {
            file_put_contents("{$directory}/One.tla", "---- MODULE One ----\nEXTENDS Integers\nLOCAL F(x) == 1\nG(x) == F(x)\nLOCAL I == INSTANCE Param WITH c <- 1\nH == I!Value\n====");
            file_put_contents("{$directory}/Param.tla", "---- MODULE Param ----\nCONSTANT c\nValue == c\n====");
            $source = <<<'TLA'
                ---- MODULE Two ----
                EXTENDS One
                F(x) == 2
                I == INSTANCE Param WITH c <- 2
                THEOREM wrong == G(5) = F(5) BY DEF G
                THEOREM wrongInstance == H = I!Value BY DEF H
                THEOREM right == F(5) = 2 /\ I!Value = 2 BY DEF F, I!Value
                ====
                TLA;
            self::assertSame(['wrong', 'wrongInstance'], array_keys(self::getUnproved($source, $directory)));
        } finally {
            array_map(unlink(...), glob("{$directory}/*") ?: []);
            rmdir($directory);
        }
    }

    public function testReadsReferencesToOtherSteps(): void
    {
        self::assertSame(['Wrong <1>2', 'WrongName <1>2'], array_keys(self::getUnproved(<<<'TLA'
            ---- MODULE References ----
            EXTENDS Integers
            CONSTANTS a, b, c, P(_)
            AXIOM AB == a = b
            AXIOM BC == b = c
            THEOREM Chain == a = c
            <1>1. a = b BY AB
            <1>2. @ = c BY BC
            <1> QED BY <1>1, <1>2
            THEOREM Wrong == TRUE
            <1>1. a = b BY AB
            <1>2. @ = a + 1 BY AB, BC
            <1> QED OBVIOUS
            THEOREM Named == P(a) => P(b)
            <1>1. P(a) => P(b) BY AB
            <1>2. <1>1 <=> (P(a) => P(b)) OBVIOUS
            <1> QED BY <1>1, <1>2
            THEOREM WrongName == TRUE
            <1>1. a = b BY AB
            <1>2. <1>1 <=> P(a) OBVIOUS
            <1> QED OBVIOUS
            THEOREM Enough == P(a) => P(b)
            <1>1. SUFFICES ASSUME P(a) PROVE P(b) BY <1>1
            <1> QED BY <1>1, AB
            ====
            TLA)));
    }

    public function testUsesDefinitionsAndTheoremsForAnyOperator(): void
    {
        self::assertSame(['wrongBag', 'wrongSum', 'hidden', 'wrongInduction', 'wrongValue'], array_keys(self::getUnproved(<<<'TLA'
            ---- MODULE Uses ----
            EXTENDS Integers, FiniteSetTheorems, Bags
            CONSTANTS S, T, a, f, Sum(_)
            Same(x, y) == x = y
            F == [x \in S |-> Same(x, a)]
            THEOREM bag == (DOMAIN EmptyBag = {}) /\ SetToBag({a})[a] = 1 BY DEF EmptyBag, SetToBag
            THEOREM wrongBag == SetToBag({a})[a] = 2 BY DEF SetToBag
            THEOREM bagSum == (SetToBag({a}) (+) SetToBag({a}))[a] = 2 BY DEF SetToBag, (+)
            THEOREM wrongSum == (SetToBag({a}) (+) SetToBag({a}))[a] = 1 BY DEF SetToBag, (+)
            THEOREM hidden == SetToBag({a})[a] = 1 OBVIOUS
            THEOREM image == IsFiniteSet(S) => IsFiniteSet({f[x] : x \in S}) BY FS_Image
            THEOREM induction == ASSUME IsFiniteSet(S), Sum({}) = 0,
                ASSUME NEW U \in SUBSET S, IsFiniteSet(U), Sum(U) = 0, NEW x \in S \ U PROVE Sum(U \cup {x}) = 0
              PROVE Sum(S) = 0
              BY FS_Induction
            THEOREM wrongInduction == ASSUME Sum({}) = 0,
                ASSUME NEW U \in SUBSET S, IsFiniteSet(U), Sum(U) = 0, NEW x \in S \ U PROVE Sum(U \cup {x}) = 0
              PROVE Sum(S) = 0
              BY FS_Induction
            THEOREM value == a \in S => F[a] = TRUE BY DEF F, Same
            THEOREM wrongValue == a \in S => F[a] = FALSE BY DEF F, Same
            ====
            TLA)));
    }

    public function testKnowsThatFairnessDoesNotChange(): void
    {
        self::assertSame(['wrongAlways', 'wrongEach', 'wrongLater'], array_keys(self::getUnproved(<<<'TLA'
            ---- MODULE Fair ----
            EXTENDS Integers, TLAPS
            CONSTANT S
            VARIABLES x, y
            A(p) == x = p /\ x' = p + 1 /\ y' = y
            THEOREM always == WF_x(A(1)) => []WF_x(A(1)) BY PTL
            THEOREM wrongAlways == (x = 1) => [](x = 1) BY PTL
            THEOREM each == (\A p \in S : WF_x(A(p))) => [](\A p \in S : WF_x(A(p))) BY PTL
            THEOREM wrongEach == (\A p \in S : x = p) => [](\A p \in S : x = p) BY PTL
            THEOREM later == (<>SF_x(A(1))) => SF_x(A(1)) BY PTL
            THEOREM wrongLater == (<><<A(1)>>_x) => <<A(1)>>_x BY PTL
            THEOREM leads == ASSUME (WF_x(A(1)) /\ [](y = 2)) => (x = 1 ~> x = 2)
              PROVE [](WF_x(A(1)) /\ [](y = 2) => (x = 1 ~> x = 2)) => (WF_x(A(1)) /\ <>[](y = 2) => <>[](x = 1 => <>(x = 2)))
              BY PTL
            ====
            TLA)));
    }

    public function testReadsEveryKindOfStep(): void
    {
        self::assertSame([], self::getUnproved(<<<'TLA'
            ---- MODULE Steps ----
            EXTENDS Integers, NaturalsInduction, TLAPS
            CONSTANTS S, P(_), Q(_)
            ASSUME PQ == \A x \in S : P(x) => Q(x)
            AXIOM Some == \E x \in S : P(x)
            THEOREM All == (\A x \in S : P(x)) => \A x \in S : Q(x)
            <1> HAVE \A x \in S : P(x)
            <1> TAKE x \in S
            <1> QED BY PQ
            THEOREM One == \E x \in S : Q(x)
            <1>1. PICK x \in S : P(x)
              BY Some
            <1>2. Q(x) BY <1>1, PQ
            <1> WITNESS x \in S
            <1> QED BY <1>2
            THEOREM Again == ASSUME NEW y \in S, P(y) PROVE \E x \in S : Q(x) /\ P(x)
              BY PQ
            THEOREM Cases == \A n \in Int : n * n >= 0 \/ n < 0
            <1> SUFFICES ASSUME NEW n \in Int, n >= 0 PROVE n * n >= 0
              OBVIOUS
            <1> DEFINE Square(k) == k * k
            <1>1. CASE n = 0 BY <1>1
            <1>2. CASE n = 1 BY <1>2
            <1>3. CASE n > 1 OMITTED
            <1>4. Square(2) = 4 OBVIOUS
            <1> QED BY <1>1, <1>2, <1>3
            THEOREM Used == ASSUME NEW y \in S, P(y) PROVE Q(y)
            <1> USE PQ
            <1> QED OBVIOUS
            THEOREM Induction == ASSUME P(0), \A n \in Nat : P(n) => P(n + 1) PROVE \A n \in Nat : P(n)
              BY NatInduction
            Parts == /\ L1:: \A x \in S : P(x)
                     /\ 1 = 1
            THEOREM Named == Parts => \A x \in S : Q(x)
            <1>1. Parts => Parts!L1 BY DEF Parts
            <1>2. Parts => Parts!2 BY DEF Parts
            <1> QED BY <1>1, PQ
            THEOREM Sequent == ASSUME NEW T, ASSUME NEW z \in T PROVE z \in S PROVE T \subseteq S
              OBVIOUS
            ====
            TLA, accepted: [Verdict::Proved, Verdict::Omitted]));
    }

    /** @return iterable<string, array{string}> */
    public static function provideWrongReasoning(): iterable
    {
        yield 'a theorem that proves itself' => ['THEOREM Loop == \A n \in Int : n > 0 BY Loop'];
        yield 'a theorem used before it is proved' => ["THEOREM First == FALSE BY Second\nTHEOREM Second == FALSE BY First"];
        yield 'an action for all states from one of them' => ["THEOREM x = 1 => [](x = 1)\n<1> SUFFICES ASSUME x = 1 PROVE [](x = 1) OBVIOUS\n<1>1. x = 1 OBVIOUS\n<1> QED BY <1>1, PTL"];
        yield 'equal values inside a temporal formula' => ['THEOREM x = y => ([](x = 1) <=> [](y = 1)) OBVIOUS'];
        yield 'equal values inside ENABLED' => ["THEOREM x' = 1 => ~ENABLED (x' = 2) OBVIOUS"];
        yield 'a value that changes in place of a constant' => ['THEOREM (\A c \in Int : c = 1 => [](c = 1)) => (x \in Int /\ x = 1 => [](x = 1)) OBVIOUS'];
        yield 'an ENABLED through an instance that replaces variables' => ["I == INSTANCE Inner WITH z <- x - x\nTHEOREM I!E BY ExpandENABLED DEF I!E, I!A"];
        yield 'an operator of a theorem that depends on the state' => ["THEOREM Same == ASSUME NEW CONSTANT c PROVE c' = c OBVIOUS\nTHEOREM x' = x BY Same"];
        yield 'primes that cancel' => ["THEOREM x \\in Int => x' \\in Int OBVIOUS"];
        yield 'an induction without its base' => ["CONSTANT P(_)\nTHEOREM ASSUME \\A n \\in Nat : P(n) => P(n + 1) PROVE \\A n \\in Nat : P(n) BY NatInduction"];
        yield 'an induction without its step' => ["CONSTANT P(_)\nTHEOREM ASSUME P(0) PROVE \\A n \\in Nat : P(n) BY NatInduction"];
        yield 'a step of another branch' => ["THEOREM TRUE\n<1>1. TRUE\n  <2>1. TRUE OBVIOUS\n  <2> QED OBVIOUS\n<1>2. 1 = 2 BY <2>1\n<1> QED OBVIOUS"];
        yield 'a choice as if it were any element' => ['THEOREM \A S : (\E v \in S : v = 1) => (CHOOSE v \in S : TRUE) = 1 OBVIOUS'];
    }

    #[DataProvider('provideWrongReasoning')]
    public function testRejects(string $theorems): void
    {
        $source = "---- MODULE Wrong ----\nEXTENDS Integers, NaturalsInduction, TLAPS\nVARIABLES x, y\n"
            . "---- MODULE Inner ----\nEXTENDS Integers\nVARIABLE z\nA == z' = z + 1\nE == ENABLED A\n====\n{$theorems}\n====";
        self::assertNotSame([], self::getUnproved($source));
    }

    public function testSeveralProcessesAgreeWithOne(): void
    {
        $obligations = self::getObligations((string) file_get_contents(self::PETERSON));
        $verdicts = [];
        (new ProofChecker(5.0, 3))->checkAll($obligations, function (int $index, Verdict $verdict) use (&$verdicts): void {
            $verdicts[$index] = $verdict;
        });
        ksort($verdicts);
        self::assertSame(array_fill(0, count($obligations), Verdict::Proved), $verdicts);
    }

    /** @return list<\TlaPhp\Proof\Obligation> */
    private static function getObligations(string $source, ?string $directory = null): array
    {
        $model = new Model(Parser::parseModule($source, '<test>', true), null, $directory === null ? [] : [$directory], null, true);
        return (new ObligationGenerator($model))->generate();
    }

    /**
     * @param list<Verdict> $accepted
     * @param string|null $directory where the modules that it extends are
     * @return array<string, string> verdicts by obligation
     */
    private static function getUnproved(string $source, ?string $directory = null, array $accepted = [Verdict::Proved]): array
    {
        $checker = new ProofChecker(3.0);
        $unproved = [];
        foreach (self::getObligations($source, $directory) as $obligation) {
            $verdict = $checker->check($obligation);
            if (!in_array($verdict, $accepted, true)) {
                $unproved[$obligation->name] = $verdict->value . ' ' . $obligation->problem;
            }
        }
        return $unproved;
    }
}
