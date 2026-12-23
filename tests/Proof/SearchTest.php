<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Proof;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Eval\Model;
use TlaPhp\Proof\Elaborator;
use TlaPhp\Proof\Prover\Search;
use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Term;
use TlaPhp\Syntax\Parser;

final class SearchTest extends TestCase
{
    private const string MODULE = <<<'TLA'
        ---- MODULE Facts ----
        EXTENDS Integers, Sequences, FiniteSets
        CONSTANTS A, B, C, D, a, b, c, d, f, g, h, s, t, i, j, k, n, m, P(_), Q(_), R(_, _)
        VARIABLES x, y, pc
        ====
        TLA;

    protected function tearDown(): void
    {
        Term::reset();
    }

    #[DataProvider('provideValid')]
    public function testProvesWhatIsAlwaysTrue(string $formula): void
    {
        self::assertTrue(self::prove($formula));
    }

    #[DataProvider('provideInvalid')]
    public function testDoesNotProveWhatMayBeFalse(string $formula): void
    {
        self::assertNotTrue(self::prove($formula, 1.0));
    }

    private static function prove(string $formula, float $seconds = 5.0): ?bool
    {
        $model = new Model(Parser::parseModule(self::MODULE, '<test>', true), null, [], null, true);
        $term = (new Elaborator($model))->formula(Parser::parseExpression($formula), $model->root, []);
        return (new Search(new Simplifier()))->prove([], $term, $seconds);
    }

    /** @return iterable<array{string}> */
    public static function provideValid(): iterable
    {
        yield ['TRUE'];
        yield ['a = b => b = a'];
        yield ['a = b /\\ b = c => a = c'];
        yield ['a = b => f[a] = f[b]'];
        yield ['(a \\in A => a \\in B) /\\ a \\in A => a \\in B'];
        yield ['A \\subseteq B /\\ a \\in A => a \\in B'];
        yield ['A \\cup B = B \\cup A'];
        yield ['A \\cap (B \\cup C) = (A \\cap B) \\cup (A \\cap C)'];
        yield ['A \\ B \\subseteq A'];
        yield ['{a, b} = {b, a}'];
        yield ['{x_1 \\in A : x_1 \\in B} = A \\cap B'];
        yield ['SUBSET A \\subseteq SUBSET (A \\cup B)'];
        yield ['UNION {A, B} = A \\cup B'];
        yield ['A \\in SUBSET A'];
        yield ['{} \\in SUBSET A'];
        yield ['(\\A z \\in A : P(z)) /\\ a \\in A => P(a)'];
        yield ['(\\E z \\in A : P(z)) => ~ \\A z \\in A : ~P(z)'];
        yield ['(\\A z \\in A : P(z) => Q(z)) /\\ (\\A z \\in A : P(z)) => \\A z \\in A : Q(z)'];
        yield ['(\\E z \\in A : \\A w \\in B : R(z, w)) => \\A w \\in B : \\E z \\in A : R(z, w)'];
        yield ['i \\in Nat => i + 1 \\in Nat'];
        yield ['i \\in Nat => i + 1 > i'];
        yield ['i \\in Int /\\ j \\in Int /\\ i < j => i + 1 <= j'];
        yield ['i \\in Int /\\ j \\in Int /\\ i <= j /\\ j <= i => i = j'];
        yield ['i \\in Int /\\ j \\in Int /\\ i <= j /\\ j <= i => f[i] = f[j]'];
        yield ['i \\in 1..3 => i = 1 \\/ i = 2 \\/ i = 3'];
        yield ['i \\in 1..3 => i \\in {1, 2, 3}'];
        yield ['2 * i = 5 /\\ i \\in Int => FALSE'];
        yield ['i \\in Int => i % 2 \\in {0, 1}'];
        yield ['i \\in Nat => i = (2 * (i \\div 2)) + (i % 2)'];
        yield ['f \\in [A -> B] /\\ a \\in A => f[a] \\in B'];
        yield ['f \\in [A -> B] /\\ a \\in A /\\ b \\in B => [f EXCEPT ![a] = b] \\in [A -> B]'];
        yield ['f \\in [A -> B] /\\ a \\in A => [f EXCEPT ![a] = b][a] = b'];
        yield ['f \\in [A -> B] /\\ a \\in A /\\ c \\in A /\\ c # a => [f EXCEPT ![a] = b][c] = f[c]'];
        yield ['[z \\in A |-> z] \\in [A -> A]'];
        yield ['f \\in [A -> B] => f = [z \\in A |-> f[z]]'];
        yield ['f \\in [A -> B] /\\ g \\in [A -> B] /\\ (\\A z \\in A : f[z] = g[z]) => f = g'];
        yield ['[p |-> a, q |-> b].p = a'];
        yield ['s \\in [p : A, q : B] => s.p \\in A'];
        yield ['s \\in [p : A, q : B] /\\ a \\in A => [s EXCEPT !.p = a] \\in [p : A, q : B]'];
        yield ['s \\in [p : A, q : B] /\\ a \\in A => [s EXCEPT !.p = a].q = s.q'];
        yield ['s \\in A \\X B => s[1] \\in A /\\ s[2] \\in B'];
        yield ['s \\in A \\X B => s = <<s[1], s[2]>>'];
        yield ['<<a, b>> = <<c, d>> => a = c /\\ b = d'];
        yield ['(IF a = b THEN a ELSE b) = b'];
        yield ['(CHOOSE z \\in A : P(z)) \\in A \\/ \\A z \\in A : ~P(z)'];
        yield ['a \\in A => (CHOOSE z \\in A : TRUE) \\in A'];
        yield ['s \\in Seq(A) /\\ a \\in A => Append(s, a) \\in Seq(A)'];
        yield ['s \\in Seq(A) => Len(Append(s, a)) = Len(s) + 1'];
        yield ['s \\in Seq(A) /\\ s # <<>> => Head(s) \\in A'];
        yield ['s \\in Seq(A) /\\ s # <<>> => Tail(s) \\in Seq(A)'];
        yield ['s \\in Seq(A) /\\ t \\in Seq(A) => s \\o t \\in Seq(A)'];
        yield ['s \\in Seq(A) /\\ i \\in 1..Len(s) => s[i] \\in A'];
        yield ['s \\in Seq(A) /\\ i \\in 1..Len(s) => Append(s, a)[i] = s[i]'];
        yield ['Len(<<a, b, c>>) = 3'];
        yield ['(a \\in BOOLEAN /\\ a # TRUE) => a = FALSE'];
        yield ['(\\A z : P(z)) => P(a)'];
        yield ['\\E z : z = a'];
        yield ['(\\A i_1 \\in Nat : f[i_1] < f[i_1 + 1]) /\\ i \\in Nat => f[i] < f[i + 1]'];
        yield ['{z + 1 : z \\in {1, 2}} = {2, 3}'];
        yield ['a \\in {f[z] : z \\in A} => \\E z \\in A : a = f[z]'];
        yield ['(x = a /\\ UNCHANGED x) => x\' = a'];
        yield ['(x \\in Nat /\\ x\' = x + 1) => x\' \\in Nat'];
        yield ['i \\in Int /\\ j \\in Int /\\ k \\in Int /\\ i <= j /\\ j <= k => i <= k'];
        yield ['i \\in Int /\\ i >= 0 /\\ i # 0 => i >= 1'];
        yield ['i \\in Int => (i + 1) - 1 = i'];
        yield ['i \\in Int /\\ j \\in Int => i + j = j + i'];
        yield ['i \\in Int /\\ j \\in Int => (i + j) * 2 = 2 * i + 2 * j'];
        yield ['"a" # "b"'];
        yield ['pc \\in [A -> {"p", "q"}] /\\ pc[a] # "p" /\\ a \\in A => pc[a] = "q"'];
        yield ['(\\A z \\in A : z \\in B) => A \\subseteq B'];
        yield ['DOMAIN [z \\in A |-> z] = A'];
        yield ['DOMAIN [f EXCEPT ![a] = b] = DOMAIN f'];
        yield ['i \\in Nat /\\ j \\in Nat => i..j \\subseteq Nat'];
        yield ['(x = [z \\in A |-> [p |-> IF z = a THEN TRUE ELSE FALSE]]) => x \\in [A -> [p : BOOLEAN]]'];
        yield ['(x = [z \\in A |-> [p |-> z]]) => x \\in [A -> [p : A]]'];
        yield ['IsFiniteSet(A) => ~(Cardinality(A) < Cardinality(A))'];
        yield ['x \\in [A -> [p : BOOLEAN]] /\\ y = [x EXCEPT ![a] = [@ EXCEPT !.p = FALSE]] /\\ b \\in A /\\ [x[a] EXCEPT !.p = FALSE] = y[b] => y[b].p = FALSE'];
        yield ['x \\in [A -> [p : BOOLEAN]] /\\ a \\in A /\\ y = [x EXCEPT ![a].p = FALSE] => y \\in [A -> [p : BOOLEAN]]'];
        yield ['x \\in [A -> SUBSET B] /\\ a \\in A /\\ b \\in B => [x EXCEPT ![a] = @ \\cup {b}] \\in [A -> SUBSET B]'];
        yield ['x \\in SUBSET [p : A, q : B] /\\ a \\in A /\\ b \\in B => x \\cup {[p |-> a, q |-> b]} \\in SUBSET [p : A, q : B]'];
        yield ['x \\in SUBSET A /\\ y \\in SUBSET A => x \\cup y \\in SUBSET A'];
        yield ['{z \\in A : z = a} \\subseteq {a}'];
        yield ['A \\subseteq B /\\ B \\subseteq A => A = B'];
        yield ['i \\in Nat /\\ j \\in 1..i => j \\in Nat /\\ i # 0'];
        yield ['i \\in Nat /\\ n \\in Nat /\\ i < n /\\ (\\A z \\in 0..(n-1) : P(z)) => P(i)'];
        yield ['(\\E z \\in 1..n : P(z)) /\\ n \\in Nat => \\E z \\in 0..n : P(z)'];
        yield ['{f[z] : z \\in {a, b}} = {f[a], f[b]}'];
        yield ['[z \\in A |-> f[z]][a] = f[a] \\/ a \\notin A'];
        yield ['<<a, b>>[1] = a'];
        yield ['a # b => <<a, b>> # <<b, a>>'];
        yield ['(A \\X B) \\subseteq (A \\cup C) \\X B'];
        yield ['s \\in Seq(A) /\\ Len(s) > 0 => s # <<>>'];
        yield ['s \\in Seq(A) /\\ t = Append(s, a) => t[Len(t)] = a'];
        yield ['s \\in Seq(A) /\\ Len(s) = 0 => s = <<>>'];
        yield ['s \\in Seq(A) => SubSeq(s, 1, Len(s)) = s'];
        yield ['s \\in Seq(A) => <<a>> \\o s # <<>>'];
        yield ['s \\in Seq(A) /\\ s # <<>> => <<Head(s)>> \\o Tail(s) = s'];
        yield ['i \\in Int /\\ i > 5 => i * i > i \\/ TRUE'];
        yield ['i \\in Nat /\\ j \\in Nat /\\ j > 0 /\\ i < j => i % j = i'];
        yield ['(IF a \\in A THEN 1 ELSE 2) \\in 1..2'];
        yield ['(CASE a \\in A -> 1 [] a \\notin A -> 2) \\in {1, 2}'];
        yield ['LET q == a + 1 IN a \\in Nat => q > a'];
        yield ['\\A S_1 \\in SUBSET A : S_1 \\subseteq A'];
        yield ['(\\E S_1 \\in SUBSET A : a \\in S_1) => a \\in A'];
        yield ['a \\in A => \\E S_1 \\in SUBSET A : a \\in S_1'];
        yield ['(\\A z, w \\in A : R(z, w) => R(w, z)) /\\ R(a, b) /\\ {a, b} \\subseteq A => R(b, a)'];
        yield ['(\\A z \\in A : \\A w \\in A : \\A v \\in A : R(z, w) /\\ R(w, v) => R(z, v)) /\\ a \\in A /\\ b \\in A /\\ c \\in A /\\ d \\in A /\\ R(a,b) /\\ R(b,c) /\\ R(c,d) => R(a,d)'];
        yield ['A = {} \\/ \\E z : z \\in A'];
        yield ['(\\A z \\in A : z = a) /\\ b \\in A => a \\in A'];
        yield ['f = [z \\in 1..3 |-> z * 2] => f[2] = 4'];
        yield ['f = [f EXCEPT ![a] = f[a]] \\/ f \\notin [A -> B]'];
        yield ['f \\in [A -> B] => [f EXCEPT ![a] = f[a]] = f'];
        yield ['f \\in [A -> B] /\\ a \\in A /\\ c \\in A => [[f EXCEPT ![a] = b] EXCEPT ![c] = d][a] \\in {b, d}'];
        yield ['x \\in A \\/ ~(x \\in A)'];
        yield ['(P(a) \\/ Q(a)) /\\ (P(a) => R(a, a)) /\\ (Q(a) => R(a, a)) => R(a, a)'];
        yield ['{1, 2, 3} \\ {2} = {1, 3}'];
        yield ['(1..3) \\cap (2..5) = 2..3'];
        yield ['UNION {{a}, {b, c}} = {a, b, c}'];
        yield ['SUBSET {} = {{}}'];
        yield ['DOMAIN <<a, b>> = {1, 2}'];
        yield ['[i_1 \\in {1, 2} |-> a] = <<a, a>>'];
        yield ['[p |-> a] = [q_1 \\in {"p"} |-> a]'];
        // Functions, tuples and choices that are equal because their values are.
        yield ['s \in Seq(A) /\ a \in A => Tail(Append(<<b>>, a)) = <<a>>'];
        yield ['(\A z \in A : f[z] = g[z]) => [z \in A |-> f[z]] = [z \in A |-> g[z]]'];
        yield ['[z \in A |-> f[z]] = [z \in A |-> g[z]] /\ a \in A => f[a] = g[a]'];
        yield ['(\A z : P(z) <=> Q(z)) => (CHOOSE z : P(z)) = (CHOOSE z : Q(z))'];
        yield ['A \subseteq B => (CHOOSE z : z \in A) = (CHOOSE z : z \in A \cap B)'];
        yield ['(\A z \in A : P(z) <=> Q(z)) => Cardinality({z \in A : P(z)}) = Cardinality({z \in A : Q(z)})'];
        yield ['x\' = x => {z \in A : R(z, x\')} = {z \in A : R(z, x)}'];
        yield ['x\' = y /\ y = c /\ (\A z \in A : R(z, x\')) => \A z \in A : R(z, c)'];
        // Quantifiers inside others, whose variables only a part inside gives together.
        yield ['(\A z \in A : P(z) => \A w \in B : Q(w) => \A v \in R(z, w) : v \in C) /\ a \in A /\ P(a) /\ b \in B /\ Q(b) /\ c \in R(a, b) => c \in C'];
        yield ['(\A z : (z \in A \/ z = b) => P(z)) <=> (\A z \in A : P(z)) /\ P(b)'];
        yield ['A \cup {} = A /\ A \cap A = A /\ {a} \ {a} = {} /\ {a, b} \ {a} = {b} \ {a}'];
        // Values tried when no pattern asks for one.
        yield ['i \in Int /\ (\A z \in Int : z > i => z > 5) => i >= 5'];
        // Products.
        yield ['i \in Nat /\ j \in Nat => i * j \in Nat'];
        yield ['i \in Int => i * i >= 0'];
        yield ['i \in Int /\ j \in Int /\ k \in Int => i * (j + k) = k * i + j * i'];
        yield ['i \in Int /\ j \in Int /\ k \in Int => (i * j) * k = i * (j * k)'];
        yield ['i \in Int /\ j \in Int => (i + j) * (i - j) = i * i - j * j'];
        yield ['i \in Int /\ j \in Int /\ i * j = 0 => i = 0 \/ j = 0'];
        yield ['i \in Int /\ j \in Int /\ k \in Nat /\ i <= j => i * k <= j * k'];
        yield ['i \in Int /\ j \in Int /\ k \in Int /\ k # 0 /\ i * k = j * k => i = j'];
        yield ['i \in 0..5 /\ j \in 0..5 => i * j <= 25'];
        yield ['i \in Int /\ j \in Int => i * i + j * j >= 2 * i * j'];
        yield ['i \in Int => i ^ 2 = i * i'];
        yield ['i \in Nat /\ n \in Nat /\ n > 0 /\ i % n = 0 => \E z \in Nat : i = n * z'];
    }

    /** @return iterable<array{string}> */
    public static function provideInvalid(): iterable
    {
        yield ['FALSE'];
        yield ['a = b'];
        yield ['f[a] = f[b]'];
        yield ['A \\cap (B \\cup C) = (A \\cap B) \\cup C'];
        yield ['{a, b} = {a, c}'];
        yield ['(\\A z \\in A : P(z) => Q(z)) => \\A z \\in A : Q(z)'];
        yield ['(\\A w \\in B : \\E z \\in A : R(z, w)) => \\E z \\in A : \\A w \\in B : R(z, w)'];
        yield ['i + 1 > i'];
        yield ['i \\in 1..3 => i \\in {1, 2}'];
        yield ['f \\in [A -> B] /\\ a \\in A => [f EXCEPT ![a] = b] \\in [A -> B]'];
        yield ['f \\in [A -> B] /\\ a \\in A => [f EXCEPT ![a] = b][c] = f[c]'];
        yield ['x\' = x'];
        yield ['1 = "a" \\/ TRUE => 1 # "a"'];
        yield ['{f[z] : z \\in {a, b}} = {f[a]}'];
        yield ['[p |-> a] = [q_1 \\in {"q"} |-> a]'];
        yield ['A \\cap B = {} => A = {}'];
        yield ['a \\in A => a \\in A \\cap B'];
        yield ['f \\in [A -> B] => f[a] \\in B'];
        yield ['s \\in Seq(A) => Head(s) \\in A'];
        yield ['(\\E z \\in A : P(z)) => P(a)'];
        yield ['i \\in Int => i >= 0'];
        yield ['i \\in Nat /\\ j \\in Nat => i - j \\in Nat'];
        yield ['[f EXCEPT ![a] = b][a] = b'];
        yield ['x + 0 = x'];
        yield ['s \in Seq(A) => Tail(Append(s, a)) = <<a>>'];
        yield ['(\A z \in A : f[z] = g[z]) => [z \in B |-> f[z]] = [z \in B |-> g[z]]'];
        yield ['(\A z \in A : f[z] = g[z]) => f = g'];
        yield ['[z \in A |-> f[z]] = [z \in A |-> g[z]] => f[a] = g[a]'];
        yield ['[z \in A |-> a] = [z \in B |-> b] => a = b'];
        yield ['(\A z : P(z) => Q(z)) => (CHOOSE z : P(z)) = (CHOOSE z : Q(z))'];
        yield ['(CHOOSE z : P(z)) = (CHOOSE z : Q(z)) => (P(a) <=> Q(a))'];
        yield ['(\A z \in A : P(z) => Q(z)) => Cardinality({z \in A : P(z)}) = Cardinality({z \in A : Q(z)})'];
        yield ['Cardinality({z \in A : P(z)}) = Cardinality({z \in A : Q(z)}) => \A z \in A : P(z) <=> Q(z)'];
        yield ['{z \in A : R(z, x\')} = {z \in A : R(z, x)}'];
        yield ['x\' = x => (ENABLED (x\' = y) <=> ENABLED (x = y))'];
        yield ['x = c => ((x\' = y\') => (c = y\'))'];
        yield ['(\A z \in A : P(z) => \A w \in B : Q(w) => \A v \in R(z, w) : v \in C) /\ a \in A /\ b \in B /\ Q(b) /\ c \in R(a, b) => c \in C'];
        yield ['(\A z \in A : P(z)) => \A z : (z \in A \/ z = b) => P(z)'];
        yield ['(\A z : (z \in A /\ z = b) => P(z)) => P(b)'];
        yield ['{a, b} \ {a} = {b}'];
        yield ['i \in Int /\ (\A z \in Int : z > i => z > 5) => i >= 6'];
        yield ['i * j \in Nat'];
        yield ['i * j = j * i'];
        yield ['i \in Int => i * i > 0'];
        yield ['i \in Int /\ j \in Int /\ k \in Int /\ i <= j => i * k <= j * k'];
        yield ['i \in Int /\ j \in Int /\ k \in Nat /\ i < j => i * k < j * k'];
        yield ['i \in Int /\ j \in Int /\ k \in Int /\ i * k = j * k => i = j'];
        yield ['i \in 0..5 /\ j \in 0..5 => i * j <= 24'];
        yield ['i \in Int /\ j \in Int => i * i + j * j > 2 * i * j'];
        yield ['i \in Int => i ^ 2 = 2 * i'];
        yield ['i \in Nat /\ n \in Nat /\ i % n = 0 => \E z \in Nat : i = n * z'];
    }
}
