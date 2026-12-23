<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * A theorem about every operator of some shape, such as induction:
 * `ASSUME NEW P(_), P(0), \A n \in Nat : P(n) => P(n + 1) PROVE \A n \in Nat : P(n)`.
 *
 * Its use finds the operators, and the constants beside them, by matching what
 * it proves with what is wanted.
 */
final readonly class Schema
{
    /** How many parts of a goal are looked at, and how many instances are made for one goal. */
    private const int MAX_GOALS = 24;
    private const int MAX_INSTANCES = 6;

    /** Whether it says something of more than one state, where a constant is not just any value. */
    private bool $isModal;

    /**
     * @param list<Term> $constants that stand for the new constants
     * @param array<string, int> $operators the highest level of each new operator, by the name of the terms that stand for it
     * @param list<Term> $assumptions
     */
    public function __construct(public array $constants, public array $operators, public array $assumptions, public Term $conclusion)
    {
        $isModal = $conclusion->isModal || $conclusion->level > 1;
        foreach ($assumptions as $assumption) {
            $isModal = $isModal || $assumption->isModal || $assumption->level > 1;
        }
        $this->isModal = $isModal;
    }

    /** @param \Closure(Term): Term $change */
    public function map(\Closure $change): self
    {
        return new self($this->constants, $this->operators, array_map($change, $this->assumptions), $change($this->conclusion));
    }

    /**
     * Its instances that help to prove a formula: those whose conclusion, or a part of it, is the formula or a part of it.
     *
     * @param list<Term> $known what is known, where values for the constants are looked for
     * @return list<Term>
     */
    public function instantiate(Term $goal, array $known = []): array
    {
        $found = [];
        $conclusions = [$this->conclusion];
        if ($this->conclusion->op === 'and') {
            array_push($conclusions, ...$this->conclusion->args);
        }
        $goals = [$goal];
        for ($i = 0; $i < count($goals) && count($goals) < self::MAX_GOALS; $i++) {
            if (in_array($goals[$i]->op, ['and', 'or', 'not'], true)) {
                array_push($goals, ...$goals[$i]->args);
            }
        }
        foreach ($goals as $part) {
            foreach ($conclusions as $conclusion) {
                // An operator alone matches anything: only the whole goal is worth it.
                if (count($found) >= self::MAX_INSTANCES || ($part !== $goal && $conclusion->op === 'opr' && isset($this->operators[$conclusion->name]))) {
                    continue;
                }
                foreach ($this->solve($conclusion, $part, $known) as $instance) {
                    $found[$instance->id] = $instance;
                }
            }
        }
        return array_values($found);
    }

    /**
     * @param list<Term> $known
     * @return list<Term>
     */
    private function solve(Term $conclusion, Term $goal, array $known): array
    {
        $constants = [];
        foreach ($this->constants as $constant) {
            $constants[$constant->id] = null;
        }
        $operators = [];
        $deferred = [];
        if (!$this->match($conclusion, $goal, [], $constants, $operators, $deferred)) {
            return [];
        }
        $ways = [$constants];
        if ($deferred !== []) {
            // `P(S)` for a constant S that nothing gives yet: an assumption such as `IsFiniteSet(S)` may be known of some set.
            foreach ($this->assumptions as $assumption) {
                $next = [];
                foreach ($ways as $way) {
                    if (!$this->needs($assumption, $way)) {
                        $next[] = $way;
                        continue;
                    }
                    foreach ($known as $fact) {
                        [$tried, $ignored, $late] = [$way, $operators, []];
                        if ($this->match($assumption, $fact, [], $tried, $ignored, $late) && $late === []) {
                            $next[] = $tried;
                        }
                    }
                }
                $ways = array_slice($next === [] ? $ways : $next, 0, self::MAX_INSTANCES);
            }
        }
        $found = [];
        foreach ($ways as $way) {
            $solved = $this->abstract($deferred, $way, $operators);
            $instance = $solved === null ? null : $this->build($way, $solved);
            if ($instance !== null) {
                $found[] = $instance;
            }
        }
        return $found;
    }

    /**
     * Whether an assumption without new operators has a constant with no value yet.
     *
     * @param array<int, Term|null> $constants
     */
    private function needs(Term $term, array $constants): bool
    {
        foreach (array_keys($this->operators) as $name) {
            if (self::mentions($term, static fn (Term $part) => $part->op === 'opr' && rtrim($part->name, "'") === (string) $name)) {
                return false;
            }
        }
        return self::mentions($term, static fn (Term $part) => array_key_exists($part->id, $constants) && $constants[$part->id] === null);
    }

    /** A disjunction of one part, which Term makes of what is not known to be a formula, is that part. */
    private static function strip(Term $term): Term
    {
        return ($term->op === 'and' || $term->op === 'or') && count($term->args) === 1 ? $term->args[0] : $term;
    }

    /** @param \Closure(Term): bool $isWanted */
    private static function mentions(Term $term, \Closure $isWanted): bool
    {
        if ($isWanted($term)) {
            return true;
        }
        foreach ($term->args as $arg) {
            if (self::mentions($arg, $isWanted)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Finds the operators applied to something else than a variable: `P(S)` is a
     * formula when P(x) is that formula with x in place of S. Null when they do not agree.
     *
     * @param list<array{Term, Term}> $deferred
     * @param array<int, Term|null> $constants
     * @param array<string, array{list<Term>, Term}> $operators
     * @return array<string, array{list<Term>, Term}>|null
     */
    private function abstract(array $deferred, array $constants, array $operators): ?array
    {
        $known = array_filter($constants);
        foreach ($deferred as [$pattern, $goal]) {
            if (!isset($operators[$pattern->name])) {
                if ($this->isModal && $goal->level > $this->operators[$pattern->name]) {
                    return null;
                }
                $params = [];
                $map = [];
                foreach ($pattern->args as $index => $arg) {
                    $params[] = $param = Term::make('cst', [], "@p{$index}");
                    $value = $arg->replace($known);
                    if (!$value->isOpen) {
                        $map[$value->id] = $param;
                    }
                }
                $body = $goal->replace($map);
                if ($body === $goal) {
                    return null;
                }
                $operators[$pattern->name] = [$params, $body];
            }
            if ($this->replaceOperators($pattern, $operators)?->replace($known) !== self::strip($goal)) {
                return null;
            }
        }
        return $operators;
    }

    /**
     * @param array<int, Term|null> $constants
     * @param array<string, array{list<Term>, Term}> $operators
     */
    private function build(array $constants, array $operators): ?Term
    {
        $parts = [...array_map(Term::not(...), $this->assumptions), $this->conclusion];
        $found = [];
        foreach ($parts as $part) {
            $part = $this->replaceOperators($part, $operators);
            if ($part === null) {
                return null;
            }
            $found[] = $part;
        }
        $known = array_filter($constants);
        foreach ($known as $value) {
            foreach ($found as $part) {
                if (!Simplifier::canReplace($part, $value)) {
                    return null;
                }
            }
        }
        $formula = Term::or($found)->replace($known);
        // Constants that the conclusion does not give stay for any value.
        foreach ($this->constants as $constant) {
            if (!isset($known[$constant->id])) {
                $formula = Term::bind('forall', $constant, $formula);
            }
        }
        return $formula;
    }

    /**
     * @param array<int, Term> $variables what the binders passed bind in the goal, by the constant put in the pattern
     * @param array<int, Term|null> $constants
     * @param array<string, array{list<Term>, Term}> $operators
     * @param list<array{Term, Term}> $deferred operators applied to something else than a variable, and what that must be
     */
    private function match(Term $pattern, Term $goal, array $variables, array &$constants, array &$operators, array &$deferred): bool
    {
        $pattern = self::strip($pattern);
        $goal = self::strip($goal);
        if (array_key_exists($pattern->id, $constants)) {
            if ($constants[$pattern->id] !== null) {
                return $constants[$pattern->id] === $goal;
            }
            foreach ($variables as $variable) {
                if ($goal->replace([$variable->id => Term::true()]) !== $goal) {
                    return false;
                }
            }
            $constants[$pattern->id] = $goal;
            return true;
        }
        if ($pattern->op === 'opr' && str_ends_with($pattern->name, "'") && isset($this->operators[rtrim($pattern->name, "'")])) {
            $before = $goal->unprime();
            return $before !== null && $pattern->args === []
                && $this->match(Term::make('opr', [], rtrim($pattern->name, "'")), $before, $variables, $constants, $operators, $deferred);
        }
        if ($pattern->op === 'opr' && isset($this->operators[$pattern->name])) {
            $params = [];
            foreach ($pattern->args as $arg) {
                if (!isset($variables[$arg->id])) {
                    if ($variables !== []) {
                        return isset($operators[$pattern->name]) && $this->replaceOperators($pattern, $operators)?->replace(array_filter($constants)) === $goal;
                    }
                    $deferred[] = [$pattern, $goal];
                    return true;
                }
                $params[] = $variables[$arg->id];
            }
            if (isset($operators[$pattern->name])) {
                [$known, $body] = $operators[$pattern->name];
                return $body->replace(array_combine(array_map(static fn (Term $param) => $param->id, $known), $params)) === $goal;
            }
            // What says nothing of other states holds of any formula, whatever that is about.
            if ($this->isModal && $goal->level > $this->operators[$pattern->name]) {
                return false;
            }
            $operators[$pattern->name] = [$params, $goal];
            return true;
        }
        if ($pattern === $goal) {
            return true;
        }
        if ($pattern->op === $goal->op && in_array($pattern->op, ['and', 'or'], true)) {
            return $this->matchJunction($pattern, $goal, $variables, $constants, $operators, $deferred);
        }
        if ($pattern->op === $goal->op && in_array($pattern->op, ['=', 'iff'], true)) {
            [$tried, $triedOperators, $late] = [$constants, $operators, $deferred];
            if ($this->match($pattern->args[0], $goal->args[1], $variables, $tried, $triedOperators, $late)
                && $this->match($pattern->args[1], $goal->args[0], $variables, $tried, $triedOperators, $late)) {
                [$constants, $operators, $deferred] = [$tried, $triedOperators, $late];
                return true;
            }
        }
        if ($pattern->op !== $goal->op || $pattern->name !== $goal->name || count($pattern->args) !== count($goal->args)
            || ($pattern->binds === 0) !== ($goal->binds === 0)) {
            return false;
        }
        $last = count($pattern->args) - 1;
        foreach ($pattern->args as $index => $arg) {
            $other = $goal->args[$index];
            $inner = $variables;
            if ($pattern->binds !== 0 && $index === $last) {
                $variable = Term::make('cst', [], '@' . count($variables));
                $inner[$variable->id] = $variable;
                $arg = $pattern->open($variable);
                $other = $goal->open($variable);
            }
            if (!$this->match($arg, $other, $inner, $constants, $operators, $deferred)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Nested conjunctions and disjunctions are flat, so what matches a new
     * operator is whatever the other parts leave.
     *
     * @param array<int, Term> $variables
     * @param array<int, Term|null> $constants
     * @param array<string, array{list<Term>, Term}> $operators
     * @param list<array{Term, Term}> $deferred
     */
    private function matchJunction(Term $pattern, Term $goal, array $variables, array &$constants, array &$operators, array &$deferred): bool
    {
        $rest = $goal->args;
        $open = [];
        foreach ($pattern->args as $arg) {
            if ($arg->op === 'opr' && isset($this->operators[$arg->name])) {
                $open[] = $arg;
                continue;
            }
            foreach ($rest as $index => $candidate) {
                [$triedConstants, $triedOperators, $late] = [$constants, $operators, $deferred];
                if ($this->match($arg, $candidate, $variables, $triedConstants, $triedOperators, $late)) {
                    [$constants, $operators, $deferred] = [$triedConstants, $triedOperators, $late];
                    unset($rest[$index]);
                    continue 2;
                }
            }
            return false;
        }
        if ($open === []) {
            return $rest === [];
        }
        foreach ($open as $index => $arg) {
            if ($rest === []) {
                return false;
            }
            $value = $index === count($open) - 1
                ? ($pattern->op === 'and' ? Term::and(array_values($rest)) : Term::or(array_values($rest)))
                : array_shift($rest);
            if (!$this->match($arg, $value, $variables, $constants, $operators, $deferred)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, array{list<Term>, Term}> $operators */
    private function replaceOperators(Term $term, array $operators): ?Term
    {
        if ($term->args === [] && $term->op !== 'opr') {
            return $term;
        }
        if ($term->binds !== 0) {
            $variable = Term::make('cst', [], "@{$term->id}");
            $args = [];
            foreach (array_slice($term->args, 0, -1) as $arg) {
                $args[] = $arg = $this->replaceOperators($arg, $operators);
                if ($arg === null) {
                    return null;
                }
            }
            $body = $this->replaceOperators($term->open($variable), $operators);
            return $body === null ? null : Term::bind($term->op, $variable, $body, $args);
        }
        $args = [];
        foreach ($term->args as $arg) {
            $args[] = $arg = $this->replaceOperators($arg, $operators);
            if ($arg === null) {
                return null;
            }
        }
        if ($term->op === 'opr' && str_ends_with($term->name, "'") && isset($this->operators[rtrim($term->name, "'")])) {
            return $args === [] && isset($operators[rtrim($term->name, "'")]) ? $operators[rtrim($term->name, "'")][1]->prime() : null;
        }
        if ($term->op !== 'opr' || !isset($this->operators[$term->name])) {
            return $term->with($args);
        }
        if (!isset($operators[$term->name])) {
            return null;
        }
        [$params, $body] = $operators[$term->name];
        $map = [];
        foreach ($params as $index => $param) {
            if (!Simplifier::canReplace($body, $args[$index])) {
                return null;
            }
            $map[$param->id] = $args[$index];
        }
        return $body->replace($map);
    }
}
