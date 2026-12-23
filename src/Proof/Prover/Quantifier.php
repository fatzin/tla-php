<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Term;

/**
 * A formula that holds for every value of some variables, and the patterns that
 * say which values are worth trying: terms of the problem that look like a
 * part of the formula.
 */
final class Quantifier
{
    private const array PATTERNS = ['in' => 1, 'app' => 1, 'opr' => 1, 'domain' => 1, 'isfun' => 1, 'enum' => 1, 'tuple' => 1, 'funset' => 1, 'subset' => 1,
        'cup' => 1, 'cap' => 1, 'setminus' => 1, 'union' => 1, 'except' => 1, 'record' => 1, 'range' => 1, 'product' => 1, 'recordset' => 1];

    /** @var list<Term> the constants that stand for the variables */
    public array $variables = [];
    public Term $body;
    /** @var list<list<Term>> each a list of terms that together have every variable */
    public array $patterns = [];
    /** @var list<Term> the parts of the patterns without variables */
    public array $ground = [];
    /** @var array<int, array<int, true>> variables in each term */
    private array $within = [];
    /** @var array<int, true> guards: membership atoms that must hold for the formula to say something */
    public array $guards = [];

    /** @param bool $isPulled whether to take the variables of quantifiers inside too: `A \/ \A y : B` is `\A y : A \/ B` */
    public function __construct(Term $formula, bool $isForall, bool $isPulled = false)
    {
        $name = "?{$formula->id}.";
        $body = $formula;
        while ($body->op === ($isForall ? 'forall' : 'exists') || ($body->op === 'not' && $body->args[0]->op === ($isForall ? 'exists' : 'forall'))) {
            if ($body->op === 'not') {
                $body = $body->args[0];
                $isForall = !$isForall;
                $this->variables[] = $variable = Term::make('cst', [], $name . count($this->variables));
                $body = Term::not($body->open($variable));
                $isForall = true;
                continue;
            }
            $this->variables[] = $variable = Term::make('cst', [], $name . count($this->variables));
            $body = $body->open($variable);
            if (!$isForall) {
                $body = Term::not($body);
                $isForall = true;
            }
        }
        $own = count($this->variables);
        if ($isPulled) {
            $body = $this->pull($body, $name);
        }
        $this->body = $body;
        $candidates = [];
        $this->collect($this->body, $candidates);
        foreach (Simplifier::disjuncts($this->body) as $disjunct) {
            if ($disjunct->op === 'not') {
                foreach ($disjunct->args[0]->op === 'and' ? $disjunct->args[0]->args : [$disjunct->args[0]] as $guard) {
                    if ($guard->op === 'in') {
                        $this->guards[$guard->id] = true;
                    }
                }
            }
        }
        if (!$isPulled) {
            $this->choosePatterns($candidates);
        } elseif (count($this->variables) > $own) {
            $this->choosePulledPattern($candidates);
        }
        foreach ($this->patterns as $pattern) {
            foreach ($pattern as $term) {
                $this->collectGround($term);
            }
        }
    }

    private function pull(Term $body, string $name): Term
    {
        $parts = [];
        foreach (Simplifier::disjuncts($body) as $part) {
            $isExists = $part->op === 'not' && $part->args[0]->op === 'exists';
            if ($part->op !== 'forall' && !$isExists) {
                $parts[] = $part;
                continue;
            }
            $this->variables[] = $variable = Term::make('cst', [], $name . count($this->variables));
            $parts[] = $this->pull($isExists ? Term::not($part->args[0]->open($variable)) : $part->open($variable), $name);
        }
        return Term::or($parts);
    }

    /**
     * One pattern with all the variables, for formulas such as
     * `\A S : \A e \in S : \A s \in Seq(S) : Starts(s, e) => ...`, where a part says what several of them are at once.
     *
     * @param array<int, Term> $candidates
     */
    private function choosePulledPattern(array $candidates): void
    {
        // Membership in a set that may be any says little.
        $terms = array_filter($candidates, fn (Term $term) => $term->op !== 'in' || (isset($this->guards[$term->id]) && !in_array($term->args[1], $this->variables, true)));
        uasort($terms, fn (Term $a, Term $b) => count($this->within[$b->id]) <=> count($this->within[$a->id]));
        $pattern = [];
        $covered = [];
        foreach ($terms as $term) {
            if (array_diff_key($this->within[$term->id], $covered) !== []) {
                $pattern[] = $term;
                $covered += $this->within[$term->id];
            }
        }
        if (count($covered) === count($this->variables) && count($pattern) < count($this->variables)) {
            $this->patterns[] = $pattern;
        }
    }

    /**
     * @param array<int, Term> $candidates
     * @return array<int, true>
     */
    private function collect(Term $term, array &$candidates): array
    {
        if (isset($this->within[$term->id])) {
            return $this->within[$term->id];
        }
        $variables = [];
        if (in_array($term, $this->variables, true)) {
            $variables[$term->id] = true;
        }
        foreach ($term->args as $arg) {
            $variables += $this->collect($arg, $candidates);
        }
        if ($variables !== [] && isset(self::PATTERNS[$term->op]) && !$term->isOpen && (!$term->isModal || ($term->op === 'opr' && !array_filter($term->args, static fn (Term $arg) => $arg->isModal))) && !$this->hasBinder($term)) {
            $candidates[$term->id] = $term;
        }
        return $this->within[$term->id] = $variables;
    }

    private function hasBinder(Term $term): bool
    {
        if ($term->height > 0 || in_array($term->op, ['and', 'or', 'not', 'iff', 'ite', '+', '-', '*'], true)) {
            foreach ($term->args as $arg) {
                if ($this->within[$arg->id] !== [] && ($arg->binds !== 0 || in_array($arg->op, ['and', 'or', 'not', 'iff', 'ite', '+', '-', '*', 'neg'], true) || $this->hasBinder($arg))) {
                    return true;
                }
            }
            return $term->binds !== 0;
        }
        foreach ($term->args as $arg) {
            if (in_array($arg->op, ['+', '-', '*', 'neg', 'ite'], true) && $this->within[$arg->id] !== [] || $this->hasBinder($arg)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, Term> $candidates */
    private function choosePatterns(array $candidates): void
    {
        $count = count($this->variables);
        $single = array_filter($candidates, fn (Term $term) => count($this->within[$term->id]) === $count);
        // Prefer the smallest: drop those with another one inside, except guards.
        $minimal = array_filter($single, function (Term $term) use ($single): bool {
            foreach ($single as $other) {
                if ($other !== $term && $this->contains($term, $other)) {
                    return isset($this->guards[$term->id]);
                }
            }
            return true;
        });
        usort($minimal, fn (Term $a, Term $b) => isset($this->guards[$b->id]) <=> isset($this->guards[$a->id]));
        foreach (array_slice($minimal, 0, 5) as $term) {
            $this->patterns[] = [$term];
        }
        if ($count === 1) {
            return;
        }
        // The guards together, as in `x \in S /\ y \in T`.
        $sets = [array_filter($candidates, fn (Term $term) => isset($this->guards[$term->id]))];
        if ($this->patterns === []) {
            $sets[] = array_filter($candidates, static fn (Term $term) => $term->op !== 'in');
            $sets[] = $candidates;
        }
        foreach ($sets as $terms) {
            uasort($terms, fn (Term $a, Term $b) => count($this->within[$b->id]) <=> count($this->within[$a->id]));
            $pattern = [];
            $covered = [];
            foreach ($terms as $term) {
                if (array_diff_key($this->within[$term->id], $covered) !== []) {
                    $pattern[] = $term;
                    $covered += $this->within[$term->id];
                }
            }
            if (count($covered) === $count && !in_array($pattern, $this->patterns, true)) {
                $this->patterns[] = $pattern;
            }
        }
    }

    private function contains(Term $term, Term $part): bool
    {
        foreach ($term->args as $arg) {
            if ($arg === $part || $this->contains($arg, $part)) {
                return true;
            }
        }
        return false;
    }

    private function collectGround(Term $term): void
    {
        if ($this->within[$term->id] === []) {
            $this->ground[$term->id] = $term;
            return;
        }
        foreach ($term->args as $arg) {
            $this->collectGround($arg);
        }
    }

    public function isGround(Term $term): bool
    {
        return ($this->within[$term->id] ?? []) === [];
    }

    /** @param array<int, Term> $binding */
    public function instantiate(array $binding): ?Term
    {
        foreach ($binding as $value) {
            if (!Simplifier::canReplace($this->body, $value)) {
                return null;
            }
        }
        return $this->body->replace($binding);
    }
}
