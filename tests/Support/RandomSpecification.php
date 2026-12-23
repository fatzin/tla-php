<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Support;

/**
 * Specifications made at random, to compare two ways to check them. They mix
 * what an action is made of, use definitions with ordinary and operator
 * parameters, LET, primes and instances, and are sometimes wrong: the errors must be the same too.
 */
final class RandomSpecification
{
    /** @var list<string> names of numbers bound around what is being made */
    private array $numbers = [];
    /** @var array<string, true> operators defined above what is being made */
    private array $defined = [];
    private int $names = 0;
    private bool $isAction = false;
    /** @var list<string> variables that have a next value where something is being made, mostly */
    private array $assigned = [];

    private function __construct()
    {
    }

    /** The module Random, and its configuration. */
    public static function make(int $seed): string
    {
        mt_srand($seed);
        $self = new self();
        $self->numbers = ['a', 'b'];
        $define = static function (\Closure $body, array $numbers = []) use ($self): string {
            $saved = $self->numbers;
            array_push($self->numbers, ...$numbers);
            $text = $body();
            $self->numbers = $saved;
            return $text;
        };
        $state = $define(fn () => $self->number(2));
        $twice = $define(fn () => $self->number(2), ['p', 'q']);
        $self->defined['Twice'] = true;
        $test = $define(fn () => $self->bool(2), ['p']);
        $self->defined['Test'] = true;
        $invariant = $define(fn () => $self->bool(3));
        $self->isAction = true;
        $helper = $define(fn () => $self->action(['v'], 2), ['p']);
        $next = $define(fn () => $self->action(['a', 'b', 'f', 's'], 4));
        $other = $define(fn () => $self->action(['a', 'b', 'f', 's'], 3));
        $self->assigned = ['a', 'b'];
        $step = $define(fn () => $self->bool(2));
        return <<<TLA
            ---- MODULE Random ----
            EXTENDS Integers, Sequences, FiniteSets
            CONSTANT N
            VARIABLES a, b, f, s
            vars == <<a, b, <<f, s>>>>
            Apply(Op(_), p) == Op(p)
            First(p, q) == p
            RECURSIVE Sum(_)
            Sum(p) == IF p <= 0 THEN 0 ELSE p + Sum(p - 1)
            Down[p \\in 0..5] == IF p = 0 THEN 0 ELSE Down[p - 1] + a
            State == {$state}
            Twice(p, q) == {$twice}
            Test(p) == {$test}
            Give(v, p) == {$helper}
            Init == a = 0 /\\ b \\in 0..1 /\\ f = [i \\in 1..2 |-> i] /\\ s = {}
            Main == {$next}
            Other == {$other}
            Next == Main \\/ Other
            Bound == a \\in -3..3 /\\ b \\in -3..3 /\\ Cardinality(s) < 3 /\\ \\A i \\in DOMAIN f : f[i] \\in -3..3
            Inv == ~ (({$invariant}) /\\ a = 3)
            Step == [][({$step}) \\/ a' # 2]_vars
            ====
            TLA;
    }

    /**
     * @template T
     * @param array<array-key, T> $from
     * @return T
     */
    private static function pick(array $from): mixed
    {
        return $from[array_keys($from)[mt_rand(0, count($from) - 1)]];
    }

    /**
     * Makes something around which a number is bound.
     *
     * @param string $outside what the binding needs, which does not see the name
     * @param \Closure(string, string): string $write given the name and `outside`
     */
    private function binding(string $outside, \Closure $write): string
    {
        $name = 'x' . ++$this->names;
        $saved = $this->numbers;
        $this->numbers[] = $name;
        $this->numbers[] = $name;
        $text = $write($name, $outside);
        $this->numbers = $saved;
        return $text;
    }

    private function number(int $depth): string
    {
        if (mt_rand(0, 1500) === 0) {
            return self::pick(['"text"', '{1}', 'f', 'TRUE']);
        }
        if ($depth <= 0 || mt_rand(0, 3) === 0) {
            $names = $this->numbers;
            if ($this->isAction && mt_rand(0, 2) === 0) {
                $assigned = array_intersect(mt_rand(0, 60) === 0 ? ['a', 'b'] : $this->assigned, ['a', 'b']);
                if ($assigned !== []) {
                    return self::pick($assigned) . "'";
                }
            }
            return self::pick([...$names, ...$names, (string) mt_rand(0, 3), 'N']);
        }
        $n = fn (): string => $this->number($depth - 1);
        return match (mt_rand(0, 17)) {
            0, 1 => "({$n()} + {$n()})",
            2 => "({$n()} - {$n()})",
            3 => "({$n()} % 3)",
            4 => mt_rand(0, 15) === 0 ? "f[{$n()}]" : 'f[' . self::pick(['1', '2']) . ']',
            5 => "f[1 + ({$n()} % 2)]",
            6 => "IF {$this->bool($depth - 1)} THEN {$n()} ELSE {$n()}",
            7 => $this->isAction || $depth < 2 ? "First({$n()}, {$n()})" : "Cardinality({$this->set($depth - 1)})",
            8 => 'Cardinality(' . $this->set($depth - 1) . ')',
            9 => isset($this->defined['Twice']) ? "Twice({$n()}, {$n()})" : "({$n()} \\div 2)",
            10 => "Sum({$n()} % 4)",
            11 => $this->binding($this->set($depth - 1), fn (string $name, string $set) => "(CHOOSE {$name} \\in {$set} : {$this->bool($depth - 1)})"),
            12 => $this->binding($n(), fn (string $name, string $value) => "(LET {$name} == {$value} IN {$this->number($depth - 1)})"),
            13 => '[' . self::pick(['f', 'f', '[i \in 1..2 |-> i]']) . " EXCEPT ![{$this->index()}] = @ + {$n()}][{$this->index()}]",
            14 => $this->binding($this->set(0), fn (string $name, string $set) => "[{$name} \\in {$set} |-> {$this->number($depth - 1)}]") . '[' . (mt_rand(0, 1) === 0 ? $this->binding($this->set(0), fn (string $name, string $set) => "CHOOSE {$name} \\in {$set} : TRUE") : '1') . ']',
            15 => "[c |-> {$n()}, d |-> {$n()}]." . self::pick(['c', 'd']),
            16 => $this->binding($n(), fn (string $name, string $value) => "Apply(LAMBDA {$name} : {$this->number($depth - 1)}, {$value})"),
            17 => "CASE {$this->bool($depth - 1)} -> {$n()} [] OTHER -> {$n()}",
        };
    }

    private function index(): string
    {
        return mt_rand(0, 15) === 0 ? $this->number(1) : self::pick(['1', '2', "1 + ({$this->number(1)} % 2)"]);
    }

    private function set(int $depth): string
    {
        if ($depth <= 0 || mt_rand(0, 2) === 0) {
            return self::pick(['s', '0..2', '{1, 2}', "{{$this->number(0)}, {$this->number(0)}}", '1..N', '-1..b', 'DOMAIN f']);
        }
        $s = fn (): string => $this->set($depth - 1);
        return match (mt_rand(0, 7)) {
            0 => "({$s()} \\cup {$s()})",
            1 => "({$s()} \\ {$s()})",
            2 => "({$s()} \\cap {$s()})",
            3 => $this->binding($s(), fn (string $name, string $set) => "{{$name} \\in {$set} : {$this->bool($depth - 1)}}"),
            4 => $this->binding($s(), fn (string $name, string $set) => "{{$this->number($depth - 1)} : {$name} \\in {$set}}"),
            5 => "(UNION {{$s()}, {$s()}})",
            6 => "IF {$this->bool($depth - 1)} THEN {$s()} ELSE {$s()}",
            7 => "{f[i] : i \\in 1..2}",
        };
    }

    private function bool(int $depth): string
    {
        $n = fn (): string => $this->number($depth - 1);
        if ($depth <= 0) {
            return $n() . self::pick([' = ', ' < ', ' >= ', ' # ']) . $n();
        }
        $p = fn (): string => $this->bool($depth - 1);
        return match (mt_rand(0, 14)) {
            0, 1, 2 => "({$n()} " . self::pick(['=', '<', '>', '<=', '>=', '#']) . " {$n()})",
            3 => "({$p()} /\\ {$p()})",
            4 => "({$p()} \\/ {$p()})",
            5 => "({$p()} => {$p()})",
            6 => "(~ {$p()})",
            7 => "({$n()} \\in {$this->set($depth - 1)})",
            8 => $this->binding($this->set($depth - 1), fn (string $name, string $set) => "(\\A {$name} \\in {$set} : {$this->bool($depth - 1)})"),
            9 => $this->binding($this->set($depth - 1), fn (string $name, string $set) => "(\\E {$name} \\in {$set} : {$this->bool($depth - 1)})"),
            10 => "({$this->set($depth - 1)} \\subseteq {$this->set($depth - 1)})",
            11 => $this->binding($n(), fn (string $name, string $value) => "({$value} \\in {{$name} \\in Nat : {$name} " . self::pick(['<', '#']) . " {$n()}})"),
            12 => isset($this->defined['Test']) ? "Test({$n()})" : "({$p()} <=> {$p()})",
            13 => $this->isAction ? '(UNCHANGED ' . self::pick(array_intersect(['a', 'b', 'f', 's'], $this->assigned) ?: [1]) . ')' : "({$this->set($depth - 1)} = {$this->set($depth - 1)})",
            14 => "(Down[{$n()} % 4] > {$n()})",
        };
    }

    /**
     * An action that gives a value to each of some variables, mostly.
     *
     * @param list<string> $variables
     */
    private function action(array $variables, int $depth): string
    {
        $assigned = $this->assigned;
        try {
            return $this->makeAction($variables, $depth);
        } finally {
            $this->assigned = $assigned;
        }
    }

    /** @param list<string> $variables */
    private function makeAction(array $variables, int $depth): string
    {
        if ($depth > 0 && mt_rand(0, 2) === 0) {
            $a = fn (): string => $this->action($variables, $depth - 1);
            return match (mt_rand(0, 6)) {
                0, 1 => "({$a()} \\/ {$a()})",
                2 => "(IF {$this->bool(1)} THEN {$a()} ELSE {$a()})",
                3, 4 => $this->binding($this->set(1), fn (string $name, string $set) => "(\\E {$name} \\in {$set} : {$this->action($variables, $depth - 1)})"),
                5 => $this->binding($this->number(1), fn (string $name, string $value) => "(LET {$name} == {$value} IN {$this->action($variables, $depth - 1)})"),
                6 => "(CASE {$this->bool(1)} -> {$a()} [] {$this->bool(1)} -> {$a()} [] OTHER -> {$a()})",
            };
        }
        if ($variables === []) {
            return 'TRUE';
        }
        $count = mt_rand(1, count($variables));
        $parts = [];
        if (mt_rand(0, 1) === 0) {
            $parts[] = $this->guard();
        }
        foreach (array_slice($variables, 0, $count) as $variable) {
            if (mt_rand(0, 60) === 0) {
                continue;
            }
            $parts[] = $this->assignment($variable);
            $this->assigned[] = $variable;
            if (mt_rand(0, 4) === 0) {
                $parts[] = $this->guard();
            }
        }
        $rest = array_slice($variables, $count);
        if ($rest !== []) {
            $parts[] = $this->action($rest, $depth - 1);
        } elseif (mt_rand(0, 4) === 0) {
            // Everything has a value: only a test.
            $parts[] = self::pick(["({$this->bool(1)} \\/ {$this->bool(1)})", $this->binding($this->set(1), fn (string $name, string $set) => "(\\E {$name} \\in {$set} : a' = {$name} \\/ b' = {$name})"), '(UNCHANGED vars \\/ TRUE)', "a' \\in {$this->set(1)}"]);
        }
        return $parts === [] ? 'TRUE' : '(' . implode(' /\ ', $parts) . ')';
    }

    private function guard(): string
    {
        return $this->bool(2);
    }

    private function assignment(string $variable): string
    {
        if ($variable === 'v') {
            return self::pick(["v' = {$this->number(1)}", "v' \\in {$this->set(1)}", 'UNCHANGED v']);
        }
        if (mt_rand(0, 4) === 0) {
            return "UNCHANGED {$variable}";
        }
        return match ($variable) {
            'f' => match (mt_rand(0, 5)) {
                0, 1 => "f' = [f EXCEPT ![{$this->index()}] = {$this->number(1)}]",
                2 => "f' = [i \\in 1..2 |-> {$this->number(1)}]",
                3 => "f' \\in [1..2 -> {{$this->number(0)}, 1}]",
                4 => "f' = <<{$this->number(1)}, {$this->number(1)}>>",
                5 => "f' = [f EXCEPT ![1] = @ - 1, ![2] = {$this->number(1)}]",
            },
            's' => match (mt_rand(0, 3)) {
                0, 1 => "s' = {$this->set(2)}",
                2 => "s' = s \\cup {{$this->number(1)}}",
                3 => "s' \\subseteq {$this->set(0)}",
            },
            default => match (mt_rand(0, 4)) {
                0, 1 => "{$variable}' = {$this->number(2)}",
                2 => "{$variable}' \\in {$this->set(1)}",
                3 => "Give({$variable}, {$this->number(1)})",
                4 => "{$variable}' = {$variable} + 1",
            },
        };
    }
}
