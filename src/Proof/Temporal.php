<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Proof\Prover\Unproved;

/**
 * Decides propositional temporal logic: whether some facts imply a goal
 * whatever its states and actions mean. Reads `[]`, `<>`, `~>`, `'`, WF and SF;
 * anything else is an atom, the same one wherever it is written the same.
 *
 * Builds the tableau of the facts and the negated goal, whose nodes say what
 * holds now and what must hold next. The goal follows when no infinite path
 * meets every promise `<>F` that it makes.
 */
final class Temporal
{
    private const int MAX_NODES = 20000;

    private float $deadline = INF;
    /** @var list<array<int, Term>> what must hold from the next state, by node */
    private array $next = [];
    /** @var list<array<int, true>> promises that a node does not keep yet, by node */
    private array $owed = [];
    /** @var array<string, int> */
    private array $nodes = [];
    /** @var array<string, list<int>> nodes that satisfy some formulas */
    private array $covers = [];

    private bool $isAbstract = false;
    /** @var array<int, Term> atoms that never change: those about constants only, and fairness */
    private array $constants = [];

    public function __construct(private readonly Simplifier $simplifier)
    {
    }

    /**
     * @param list<Term> $facts
     * @return bool|null null when it is too large or takes too long
     */
    public function prove(array $facts, Term $goal, float $seconds): ?bool
    {
        // WF and SF make large tableaux, and often it is enough that they never change.
        $hasFairness = array_filter([...$facts, $goal], self::hasFairness(...)) !== [];
        if ($hasFairness && $this->decide($facts, $goal, $seconds / 2, true) === true) {
            return true;
        }
        return $this->decide($facts, $goal, $seconds, false);
    }

    private static function hasFairness(Term $term): bool
    {
        if (!$term->isModal) {
            return false;
        }
        return in_array($term->op, ['wf', 'sf'], true) || array_filter($term->args, self::hasFairness(...)) !== [];
    }

    /**
     * Whether a formula has the same value in every state of a behavior: what
     * speaks of constants only, or of what happens again and again or from some moment on.
     */
    private static function isRigid(Term $term): bool
    {
        if ($term->level === 0 && !$term->isModal) {
            return true;
        }
        switch ($term->op) {
            case 'wf':
            case 'sf':
                return true;
            case 'always':
            case 'eventually':
                return self::isRigid($term->args[0]) || $term->args[0]->op === ($term->op === 'always' ? 'eventually' : 'always');
            case 'not':
            case 'and':
            case 'or':
            case 'iff':
            case 'forall':
            case 'exists':
                return array_filter($term->args, static fn (Term $arg) => !self::isRigid($arg)) === [];
        }
        return false;
    }

    /**
     * @param list<Term> $facts
     * @param bool $isAbstract whether WF and SF are atoms that never change, instead of what they mean
     */
    private function decide(array $facts, Term $goal, float $seconds, bool $isAbstract): ?bool
    {
        $this->isAbstract = $isAbstract;
        $this->next = $this->owed = $this->nodes = $this->covers = $this->constants = [];
        $this->deadline = microtime(true) + $seconds;
        $formulas = [];
        foreach ([...$facts, Term::not($goal)] as $formula) {
            $formula = $this->translate($formula, true);
            $formulas[$formula->id] = $formula;
        }
        foreach ($this->constants as $atom) {
            $formula = Term::or([Term::make('always', [$atom]), Term::make('always', [Term::not($atom)])]);
            $formulas[$formula->id] = $formula;
        }
        $successors = [];
        try {
            $initial = $this->cover($formulas);
            for ($node = 0; $node < count($this->next); $node++) {
                if (count($this->next) > self::MAX_NODES) {
                    return null;
                }
                $successors[$node] = $this->cover($this->next[$node]);
            }
        } catch (Unproved) {
            return null;
        }
        return $initial === [] || !$this->hasFairPath($successors);
    }

    /**
     * Negation only on atoms, WF and SF by their definitions, `<<A>>_v` and
     * `[A]_v` as the propositional formulas they are.
     *
     * Besides the kinds of Term, uses `next(F)`.
     */
    private function translate(Term $formula, bool $isTrue): Term
    {
        $args = $formula->args;
        switch ($formula->op) {
            case 'not':
                return $this->translate($args[0], !$isTrue);
            case 'and':
            case 'or':
                $parts = array_map(fn (Term $arg) => $this->translate($arg, $isTrue), $args);
                return ($formula->op === 'and') === $isTrue ? Term::and($parts) : Term::or($parts);
            case 'iff':
                return Term::or([
                    Term::and([$this->translate($args[0], true), $this->translate($args[1], $isTrue)]),
                    Term::and([$this->translate($args[0], false), $this->translate($args[1], !$isTrue)]),
                ]);
            case 'always':
            case 'eventually':
                return Term::make(($formula->op === 'always') === $isTrue ? 'always' : 'eventually', [$this->translate($args[0], $isTrue)]);
            case 'leadsto':
                return $this->translate(Term::make('always', [Term::implies($args[0], Term::make('eventually', [$args[1]]))]), $isTrue);
            case 'wf':
            case 'sf':
                if ($this->isAbstract) {
                    $this->constants[$formula->id] = $formula;
                    return $isTrue ? $formula : Term::not($formula);
                }
                // SF_v(A) is <>[]~ENABLED <<A>>_v \/ []<><<A>>_v, and WF_v(A) has []<> in the first part.
                [$subscript, $action] = $args;
                $step = Term::and([$action, Term::not(self::unchanged($subscript))]);
                $never = Term::not(Term::make('enabled', [$step]));
                $never = $formula->op === 'wf'
                    ? Term::make('always', [Term::make('eventually', [$never])])
                    : Term::make('eventually', [Term::make('always', [$never])]);
                return $this->translate(Term::or([$never, Term::make('always', [Term::make('eventually', [$step])])]), $isTrue);
            case 'forall':
            case 'exists':
                // `\A x : []P` is `[]\A x : P`.
                if (($formula->op === 'forall') && $formula->level === 3) {
                    $hole = Term::make('cst', [], "%t{$formula->id}");
                    $body = $formula->open($hole);
                    $parts = Simplifier::disjuncts($body);
                    $boxes = array_filter($parts, static fn (Term $part) => $part->op === 'always');
                    $others = array_filter($parts, static fn (Term $part) => $part->level > 0 && $part->op !== 'always');
                    if (count($boxes) === 1 && $others === []) {
                        $parts = array_map(static fn (Term $part) => $part->op === 'always' ? $part->args[0] : $part, $parts);
                        return $this->translate(Term::make('always', [Term::bind('forall', $hole, Term::or($parts))]), $isTrue);
                    }
                }
                if ($formula->level === 3 && self::isRigid($formula)) {
                    // As `\A p \in S : WF_v(A(p))`.
                    $this->constants[$formula->id] = $formula;
                    return $isTrue ? $formula : Term::not($formula);
                }
                break;
        }
        $atom = $this->simplifier->simplify($formula);
        if ($atom !== $formula && in_array($atom->op, ['true', 'false', 'not', 'and', 'or', 'iff'], true)) {
            return $this->translate($atom, $isTrue);
        }
        if ($atom->level === 0 && $formula->level === 0) {
            // It never changes: `[]c` or `[]~c`.
            $this->constants[$atom->id] = $atom;
        }
        // A primed state formula is that formula in the next state.
        $before = $atom->level === 2 && $atom->isPrimed ? $atom->unprime() : null;
        if ($before !== null) {
            return Term::make('next', [$this->translate($before, $isTrue)]);
        }
        return $isTrue ? $atom : Term::not($atom);
    }

    private static function unchanged(Term $term): Term
    {
        if ($term->op === 'tuple') {
            return Term::and(array_map(self::unchanged(...), $term->args));
        }
        return Term::equal($term->prime() ?? $term, $term);
    }

    /**
     * The nodes that satisfy some formulas.
     *
     * @param array<int, Term> $formulas
     * @return list<int>
     */
    private function cover(array $formulas): array
    {
        ksort($formulas);
        $key = implode(',', array_keys($formulas));
        if (!isset($this->covers[$key])) {
            $found = [];
            $this->expand(array_values($formulas), [], [], [], $found);
            $this->covers[$key] = array_keys($found);
        }
        return $this->covers[$key];
    }

    /**
     * @param list<Term> $new still to satisfy
     * @param array<int, true> $literals atoms and negated atoms that hold, by id, with everything else done
     * @param array<int, Term> $next
     * @param array<int, true> $owed
     * @param array<int, true> $found
     */
    private function expand(array $new, array $literals, array $next, array $owed, array &$found): void
    {
        $branches = [];
        while ($new !== []) {
            $formula = array_pop($new);
            if (isset($literals[$formula->id])) {
                continue;
            }
            $literals[$formula->id] = true;
            switch ($formula->op) {
                case 'true':
                    break;
                case 'false':
                    return;
                case 'and':
                    array_push($new, ...$formula->args);
                    break;
                case 'or':
                    $branches[] = $formula;
                    break;
                case 'always':
                    $new[] = $formula->args[0];
                    $next[$formula->id] = $formula;
                    break;
                case 'eventually':
                    $branches[] = $formula;
                    break;
                case 'next':
                    $next[$formula->args[0]->id] = $formula->args[0];
                    break;
                default:
                    $opposite = $formula->op === 'not' ? $formula->args[0] : Term::not($formula);
                    if (isset($literals[$opposite->id])) {
                        return;
                    }
            }
        }
        while ($branches !== []) {
            if (microtime(true) > $this->deadline) {
                throw new Unproved(true);
            }
            $formula = array_pop($branches);
            if ($formula->op === 'or') {
                foreach ($formula->args as $arg) {
                    if (isset($literals[$arg->id])) {
                        continue 2;
                    }
                }
                foreach ($formula->args as $arg) {
                    $this->expand([...self::forget($branches, $literals), $arg], $literals, $next, $owed, $found);
                }
                return;
            }
            $this->expand([...self::forget($branches, $literals), $formula->args[0]], $literals, $next, $owed, $found);
            $next[$formula->id] = $formula;
            $owed[$formula->id] = true;
        }
        ksort($next);
        ksort($owed);
        $key = implode(',', array_keys($next)) . ';' . implode(',', array_keys($owed));
        if (!isset($this->nodes[$key])) {
            $this->nodes[$key] = count($this->next);
            $this->next[] = $next;
            $this->owed[] = $owed;
        }
        $found[$this->nodes[$key]] = true;
    }

    /**
     * Branches left, to look at again: they no longer count as seen.
     *
     * @param list<Term> $branches
     * @param array<int, true> $literals
     * @return list<Term>
     */
    private static function forget(array $branches, array &$literals): array
    {
        foreach ($branches as $branch) {
            unset($literals[$branch->id]);
        }
        return $branches;
    }

    /**
     * Whether some strongly connected set of nodes keeps every promise made in it.
     *
     * @param array<int, list<int>> $successors all nodes, each reachable
     */
    private function hasFairPath(array $successors): bool
    {
        // Tarjan's algorithm, without recursion.
        $index = [];
        $low = [];
        $stack = [];
        $onStack = [];
        foreach (array_keys($successors) as $root) {
            if (isset($index[$root])) {
                continue;
            }
            $work = [[$root, 0]];
            while ($work !== []) {
                [$node, $position] = array_pop($work);
                if ($position === 0) {
                    $index[$node] = $low[$node] = count($index);
                    $stack[] = $node;
                    $onStack[$node] = true;
                }
                $isDone = true;
                for ($count = count($successors[$node]); $position < $count; $position++) {
                    $successor = $successors[$node][$position];
                    if (!isset($index[$successor])) {
                        $work[] = [$node, $position + 1];
                        $work[] = [$successor, 0];
                        $isDone = false;
                        break;
                    }
                    if (isset($onStack[$successor])) {
                        $low[$node] = min($low[$node], $index[$successor]);
                    }
                }
                if (!$isDone) {
                    continue;
                }
                if ($work !== []) {
                    $parent = $work[count($work) - 1][0];
                    $low[$parent] = min($low[$parent], $low[$node]);
                }
                if ($low[$node] !== $index[$node]) {
                    continue;
                }
                $component = [];
                do {
                    $member = array_pop($stack);
                    unset($onStack[$member]);
                    $component[] = $member;
                } while ($member !== $node);
                if (count($component) === 1 && !in_array($node, $successors[$node], true)) {
                    continue;
                }
                // A promise is kept when some node of the component does not owe it.
                $owed = $this->owed[$component[0]];
                foreach ($component as $member) {
                    $owed = array_intersect_key($owed, $this->owed[$member]);
                }
                if ($owed === []) {
                    return true;
                }
            }
        }
        return false;
    }
}
