<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Term;

/**
 * Proves a formula by assuming its negation and looking for a contradiction in
 * every case: a tableau with congruence closure, rules for sets, functions,
 * tuples, records and sequences, instances of quantified formulas chosen by
 * patterns, and linear arithmetic over the integers.
 *
 * It is sound and not complete: "unproved" does not mean false.
 */
final class Search
{
    /** Instances of instances of ... that are tried at most. */
    private const int MAX_GENERATION = 6;
    /** Values tried at most for a formula when no pattern asks for any, and formulas they are tried in. */
    private const int MAX_GUESSES = 30;
    /** Case splits with a bit of their own; deeper ones share the last. */
    private const int LAST_BIT = 61;

    /** Bytes that a proof may take before the search gives up. */
    private const int MAX_MEMORY = 1 << 29;

    /** Case splits in the first run; each run after it has twice as many, and starts again with what was learned. */
    private const int FIRST_RUN = 100;
    /** How many clauses are learned at most, and how long they are. */
    private const int MAX_LEARNED = 400;
    private const int MAX_LEARNED_PARTS = 3;

    private float $deadline;
    private int $run = 0;
    private int $budget = PHP_INT_MAX;
    /** @var array<int, int> in how many contradictions a formula took part */
    private array $activity = [];
    /** @var array<int, array{Term, int}> clauses that contradictions gave, with their generation */
    private array $learned = [];
    /** @var array<int, array{Term, int}> what was chosen at each case split, and its generation */
    private array $path = [];
    private int $ticks = 0;
    /** @var array<string, Quantifier> */
    private array $quantifiers = [];
    /** How many case splits the last proof needed. */
    public int $splits = 0;

    public function __construct(private readonly Simplifier $simplifier)
    {
    }

    /**
     * @param list<Term> $facts
     * @return bool|null whether the facts imply the goal; null when time ran out before knowing
     */
    public function prove(array $facts, Term $goal, float $seconds): ?bool
    {
        $this->deadline = microtime(true) + $seconds;
        $this->splits = 0;
        $branch = new Branch($this->simplifier, $this);
        $this->activity = [];
        $this->learned = [];
        try {
            foreach ($this->replaceEqual(array_map($this->simplifier->simplify(...), [...$facts, Term::not($goal)])) as $formula) {
                $branch->assert($formula, 0);
            }
            $branch->saturate();
            for ($this->run = 0; ; $this->run++) {
                $this->budget = $this->splits + (self::FIRST_RUN << min($this->run, 20));
                $case = clone $branch;
                foreach ($this->learned as [$clause, $generation]) {
                    $case->assert($clause, 0, $generation);
                }
                try {
                    $this->refute($case, 0, 1);
                    return true;
                } catch (Unproved $unproved) {
                    unset($case);
                    if (!$unproved->isTimeout || microtime(true) > $this->deadline || memory_get_usage() > self::MAX_MEMORY / 2) {
                        throw $unproved;
                    }
                }
            }
        } catch (Conflict) {
            return true;
        } catch (Unproved $unproved) {
            return $unproved->isTimeout ? null : false;
        }
    }

    /**
     * Keeps what a contradiction says of the choices it came from: not all of
     * them can be. It holds in every case, and so helps the runs that follow.
     */
    private function learn(int $dependencies): void
    {
        if ($dependencies === 0 || ($dependencies >> self::LAST_BIT) !== 0 || count($this->learned) >= self::MAX_LEARNED) {
            return;
        }
        $parts = [];
        $generation = 0;
        for ($depth = 0; $dependencies !== 0; $depth++, $dependencies >>= 1) {
            if (($dependencies & 1) === 0) {
                continue;
            }
            if (count($parts) === self::MAX_LEARNED_PARTS) {
                return;
            }
            [$part, $born] = $this->path[$depth];
            $parts[] = Term::not($part);
            $generation = max($generation, $born);
        }
        $clause = Term::or($parts);
        $this->learned[$clause->id] ??= [$clause, $generation];
    }

    /**
     * Uses the facts that say that a variable is another, as `x' = x` does:
     * puts one in place of the other everywhere, inside binders too, where the
     * search does not replace equals by equals.
     *
     * @param list<Term> $formulas
     * @return list<Term>
     */
    private function replaceEqual(array $formulas): array
    {
        $map = [];
        $equations = [];
        $isName = static fn (Term $term): bool => $term->op === 'var' || $term->op === 'cst';
        $find = static function (Term $term) use (&$map): Term {
            while (isset($map[$term->id])) {
                $term = $map[$term->id];
            }
            return $term;
        };
        foreach ($formulas as $formula) {
            foreach ($formula->op === 'and' ? $formula->args : [$formula] as $part) {
                if ($part->op !== '=' || !$isName($part->args[0]) || !$isName($part->args[1])) {
                    continue;
                }
                [$one, $two] = [$find($part->args[0]), $find($part->args[1])];
                if ($one !== $two) {
                    [$old, $new] = $one->level > $two->level ? [$one, $two] : [$two, $one];
                    $map[$old->id] = $new;
                    $equations[] = $part;
                }
            }
        }
        if ($map === []) {
            return $formulas;
        }
        $all = [];
        foreach (array_keys($map) as $id) {
            $all[$id] = $find($map[$id]);
        }
        $done = [];
        $replaced = array_map(fn (Term $formula) => $this->simplifier->simplify(self::replaceNow($formula, $all, $done)), $formulas);
        // The equations stay: a formula about other states still has the old names.
        return [...$equations, ...$replaced];
    }

    /**
     * Replaces what is equal now, and so not inside what speaks of other states.
     *
     * @param array<int, Term> $map
     * @param array<int, Term> $done
     */
    private static function replaceNow(Term $term, array $map, array &$done): Term
    {
        if (isset($map[$term->id])) {
            return $map[$term->id];
        }
        if ($term->args === [] || in_array($term->op, ['enabled', 'always', 'eventually', 'leadsto', 'wf', 'sf'], true) || ($term->op === 'opr' && $term->isModal)) {
            return $term;
        }
        return $done[$term->id] ??= $term->with(array_map(static function (Term $arg) use ($map, &$done): Term {
            return self::replaceNow($arg, $map, $done);
        }, $term->args));
    }

    public function tick(): void
    {
        if ((++$this->ticks & 63) === 0 && (microtime(true) > $this->deadline || memory_get_usage() > self::MAX_MEMORY)) {
            throw new Unproved(true);
        }
    }

    /** Finds a contradiction in every case, and returns the splits it depends on. */
    private function refute(Branch $branch, int $depth, int $generation): int
    {
        while (true) {
            $this->tick();
            try {
                $branch->saturate();
                $instantiated = $this->instantiate($branch, $generation);
                if ($instantiated) {
                    continue;
                }
                $clause = $this->chooseClause($branch);
                if ($clause !== null) {
                    return $this->split($branch, $clause, $depth, $generation);
                }
                // Some proofs need sets compared early, and others drown in the cases that it makes: only the first run does.
                $isEarly = $this->run === 0 || $generation >= 2;
                if ((new Arithmetic($branch))->finish() || $branch->retouchDifferences() || $branch->separateArguments(min($generation, 2)) || ($isEarly && $branch->compareArguments()) || (new Arithmetic($branch))->multiply()) {
                    continue;
                }
            } catch (Conflict $conflict) {
                $this->learn($conflict->dependencies);
                return $conflict->dependencies;
            }
            if (++$generation > self::MAX_GENERATION) {
                if ($branch->isGuessed || !$this->guess($branch)) {
                    throw new Unproved(false);
                }
                $generation = 2;
            }
        }
    }

    private function chooseClause(Branch $branch): ?int
    {
        $best = null;
        $bestCost = INF;
        foreach ($branch->clauses as $index => [$parts, , $generation]) {
            $cost = count($parts) + 3 * $generation;
            if ($this->run > 0) {
                // What took part in contradictions before is likely to matter again.
                $activity = 0;
                foreach ($parts as $part) {
                    $activity += $this->activity[$part->id] ?? 0;
                }
                $cost /= 1 + $activity;
            }
            if ($cost < $bestCost) {
                $best = $index;
                $bestCost = $cost;
            }
        }
        return $best;
    }

    private function split(Branch $branch, int $index, int $depth, int $generation): int
    {
        [$parts, $total, $born, $steps] = $branch->clauses[$index];
        unset($branch->clauses[$index]);
        if (++$this->splits > $this->budget) {
            throw new Unproved(true);
        }
        $bit = 1 << min($depth, self::LAST_BIT);
        $isShared = $depth >= self::LAST_BIT;
        // Try first the parts that are likely to fail at once.
        usort($parts, static fn (Term $a, Term $b) => self::rank($a) <=> self::rank($b));
        $refuted = [];
        $last = count($parts) - 1;
        foreach ($parts as $position => $part) {
            $case = $position === $last ? $branch : clone $branch;
            foreach ($refuted as [$other, $why]) {
                $case->assert(Term::not($other), $why, $born, $steps);
            }
            $case->assert($part, $bit, $born, $steps);
            $this->path[$depth] = [$part, $born];
            $why = $this->refute($case, $depth + 1, $generation);
            if (($why & $bit) === 0) {
                return $why;
            }
            $this->activity[$part->id] = ($this->activity[$part->id] ?? 0) + 1;
            if (!$isShared) {
                $why &= ~$bit;
            }
            $refuted[] = [$part, $why];
            $total |= $why;
        }
        $this->learn($total);
        return $total;
    }

    private static function rank(Term $formula): int
    {
        return match ($formula->op) {
            'not' => $formula->args[0]->op === 'in' ? 0 : 1,
            '=' => 1,
            'in', '<=', '<' => 2,
            'and' => 3,
            default => 4,
        };
    }

    /** Adds instances of quantified formulas. Whether there were any. */
    private function instantiate(Branch $branch, int $limit): bool
    {
        $found = false;
        $now = $branch->clock++;
        $numbers = $limit > 1 && $branch->quantifiers !== [] ? $this->getNumbers($branch, $limit) : [];
        $newNumbers = array_values(array_diff($numbers, $branch->numbers));
        $branch->numbers = $numbers;
        foreach ($branch->quantifiers as $id => [$quantifier, $dependencies, $born]) {
            if ($born > $limit) {
                continue;
            }
            $bindings = [];
            [$last, $since] = $branch->matched[$id] ?? [0, 0];
            $branch->matched[$id] = [$limit, $now];
            foreach ($quantifier->patterns as $pattern) {
                if ($last !== $limit) {
                    $this->matchAll($branch, $quantifier, $pattern, 0, [], $limit, $numbers, $numbers, -1, $bindings);
                    continue;
                }
                // Something in what is found must be new since the last time: each term of the pattern in turn.
                foreach ($pattern as $position => $term) {
                    $this->matchAll($branch, $quantifier, [$term, ...array_values(array_diff_key($pattern, [$position => 0]))], 0, [], $limit, $numbers, $newNumbers, $since, $bindings);
                }
            }
            if ($quantifier->patterns === [] && $limit > 1) {
                $this->matchAnything($branch, $quantifier, $limit, $bindings);
            }
            foreach ($bindings as $binding) {
                $this->tick();
                $key = (string) $id;
                $generation = $born;
                foreach ($binding as $value) {
                    $key .= ",{$branch->rep[$value]}";
                    $generation = max($generation, $branch->generation[$value]);
                }
                if (isset($branch->instances[$key])) {
                    continue;
                }
                $branch->instances[$key] = true;
                $terms = [];
                foreach ($quantifier->variables as $position => $variable) {
                    $terms[$variable->id] = $branch->terms[$binding[$position]];
                }
                $instance = $quantifier->instantiate($terms);
                if ($instance === null) {
                    continue;
                }
                $instance = $this->simplifier->simplify($instance);
                if ($branch->evaluate($instance) === true) {
                    continue;
                }
                $branch->assert($instance, $dependencies, $generation + 1);
                $found = true;
            }
        }
        return $found;
    }

    /**
     * When nothing else is left: values for formulas about one variable that no
     * pattern asked for, which are what is known to be in some set, and the
     * numbers beside those of the problem. Once in a branch. Whether there were any.
     */
    private function guess(Branch $branch): bool
    {
        $branch->isGuessed = true;
        $values = [];
        foreach ($branch->byOperator['in'] ?? [] as $id) {
            $element = $branch->terms[$id]->args[0];
            if ($branch->isTrue($id) && $branch->generation[$element->id] < 2) {
                $values[$branch->rep[$element->id]] = $element;
            }
        }
        $values = array_slice($values, 0, self::MAX_GUESSES, true);
        foreach ($this->getNumbers($branch, 2) as $id) {
            $number = $branch->terms[$id];
            foreach ($number->op === 'num' ? [] : ['+', '-'] as $operator) {
                $values[] = Term::make($operator, [$number, Term::number(1)]);
            }
        }
        $found = false;
        foreach (array_slice($branch->quantifiers, 0, self::MAX_GUESSES, true) as $id => [$quantifier, $dependencies, $born]) {
            foreach (count($quantifier->variables) === 1 && $born < 3 ? $values : [] as $value) {
                $this->tick();
                $key = isset($branch->rep[$value->id]) ? "{$id},{$branch->rep[$value->id]}" : "{$id}:{$value->id}";
                if (isset($branch->instances[$key])) {
                    continue;
                }
                $branch->instances[$key] = true;
                $instance = $quantifier->instantiate([$quantifier->variables[0]->id => $value]);
                $instance = $instance === null ? null : $this->simplifier->simplify($instance);
                if ($instance !== null && $branch->evaluate($instance) !== true) {
                    $branch->assert($instance, $dependencies, max(1, $born));
                    $found = true;
                }
            }
        }
        return $found;
    }

    /**
     * @param list<Term> $pattern
     * @param array<int, int> $binding terms by position of the variable
     * @param list<int> $numbers what is tried as an integer
     * @param list<int> $first the same for the first term of the pattern
     * @param int $since the first term of the pattern must have changed after this
     * @param array<string, array<int, int>> $found
     */
    private function matchAll(Branch $branch, Quantifier $quantifier, array $pattern, int $index, array $binding, int $limit, array $numbers, array $first, int $since, array &$found): void
    {
        if ($index === count($pattern)) {
            ksort($binding);
            $key = '';
            foreach ($binding as $value) {
                $key .= ",{$branch->rep[$value]}";
            }
            $found[$key] = $binding;
            return;
        }
        $term = $pattern[$index];
        if ($limit > 1 && $term->op === 'in' && $term->args[1]->op === 'Int') {
            // Nothing says of a number that it is an integer, nor of most bounds.
            $position = array_search($term->args[0], $quantifier->variables, true);
            foreach ($position === false || isset($binding[$position]) ? [] : ($index === 0 ? $first : $numbers) as $number) {
                $this->matchAll($branch, $quantifier, $pattern, $index + 1, $binding + [$position => $number], $limit, $numbers, $first, $since, $found);
            }
        }
        $isGuard = isset($quantifier->guards[$term->id]);
        foreach ($branch->byOperator[$term->op . $term->name] ?? [] as $candidate) {
            if (($index === 0 && $branch->changed[$candidate] <= $since) || $branch->generation[$candidate] >= $limit || ($isGuard && !$branch->isTrue($candidate))) {
                continue;
            }
            $this->tick();
            foreach ($this->matchArguments($branch, $quantifier, $term, $branch->terms[$candidate], $binding) as $extended) {
                $this->matchAll($branch, $quantifier, $pattern, $index + 1, $extended, $limit, $numbers, $first, $since, $found);
            }
        }
    }

    /**
     * Numbers, and what is compared with others.
     *
     * @return list<int>
     */
    private function getNumbers(Branch $branch, int $limit): array
    {
        $numbers = [];
        foreach ($branch->byOperator['num'] ?? [] as $id) {
            $numbers[$branch->rep[$id]] = $id;
        }
        foreach (['<=', '<'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                foreach ($branch->terms[$id]->args as $arg) {
                    $numbers[$branch->rep[$arg->id]] ??= $arg->id;
                }
            }
        }
        return array_slice(array_values(array_filter($numbers, static fn (int $id) => $branch->generation[$id] < $limit)), 0, 12);
    }

    /**
     * @param array<int, int> $binding
     * @return list<array<int, int>>
     */
    private function matchArguments(Branch $branch, Quantifier $quantifier, Term $pattern, Term $term, array $binding): array
    {
        if (count($pattern->args) !== count($term->args)) {
            return [];
        }
        $bindings = [$binding];
        foreach ($pattern->args as $position => $arg) {
            $next = [];
            foreach ($bindings as $candidate) {
                array_push($next, ...$this->match($branch, $quantifier, $arg, $term->args[$position]->id, $candidate));
            }
            if ($next === []) {
                return [];
            }
            $bindings = $next;
        }
        return $bindings;
    }

    /**
     * The ways to make a pattern equal to a term, given the equalities known.
     *
     * @param array<int, int> $binding
     * @return list<array<int, int>>
     */
    private function match(Branch $branch, Quantifier $quantifier, Term $pattern, int $id, array $binding): array
    {
        $position = array_search($pattern, $quantifier->variables, true);
        if ($position !== false) {
            if (!isset($binding[$position])) {
                return [$binding + [$position => $id]];
            }
            return $branch->rep[$binding[$position]] === $branch->rep[$id] ? [$binding] : [];
        }
        if ($quantifier->isGround($pattern)) {
            $ground = $branch->find($pattern);
            return $ground !== null && $branch->rep[$ground] === $branch->rep[$id] ? [$binding] : [];
        }
        $found = [];
        foreach ($branch->members[$branch->rep[$id]] as $member) {
            $term = $branch->terms[$member];
            if ($term->op === $pattern->op && $term->name === $pattern->name && $term->binds === 0) {
                array_push($found, ...$this->matchArguments($branch, $quantifier, $pattern, $term, $binding));
            }
        }
        return $found;
    }

    /**
     * For a formula with nothing to recognize: the constants and numbers of the problem.
     *
     * @param array<string, array<int, int>> $found
     */
    private function matchAnything(Branch $branch, Quantifier $quantifier, int $limit, array &$found): void
    {
        $values = [];
        $elements = [];
        foreach ($branch->byOperator['in'] ?? [] as $id) {
            $elements[$branch->rep[$branch->terms[$id]->args[0]->id]] = true;
        }
        // First what is asked to be in some set.
        foreach ($limit < self::MAX_GENERATION && $elements !== [] ? array_intersect_key($branch->members, $elements) : $branch->members as $class => $members) {
            $term = $branch->terms[$class];
            if ($branch->generation[$class] < $limit && !$term->isFormula() && !in_array($term->op, ['true', 'false', 'Int', 'Nat', 'BOOLEAN', 'STRING'], true)) {
                $values[] = $class;
            }
        }
        if (count($values) ** count($quantifier->variables) > 400) {
            return;
        }
        $bindings = [[]];
        foreach ($quantifier->variables as $position => $_variable) {
            $next = [];
            foreach ($bindings as $binding) {
                foreach ($values as $value) {
                    $next[] = $binding + [$position => $value];
                }
            }
            $bindings = $next;
        }
        foreach ($bindings as $binding) {
            $found[implode(',', $binding)] = $binding;
        }
    }

    // Facts shared by all branches

    public function getQuantifier(Term $formula, bool $isForall, bool $isPulled = false): Quantifier
    {
        return $this->quantifiers[$formula->id . ($isForall ? '+' : '-') . ($isPulled ? 'p' : '')] ??= new Quantifier($formula, $isForall, $isPulled);
    }

    /** What the equality of two terms written out says of their parts, or null when nothing. */
    public function relate(Term $left, Term $right): ?Term
    {
        $isSame = $left->op === $right->op && in_array($left->op, ['tuple', 'record'], true);
        if (!$isSame && !($left->isLiteral() && $right->isLiteral())) {
            return null;
        }
        return $this->simplifier->simplify(Term::equal($left, $right));
    }

    /** The definitions of operators of Sequences. */
    public function define(Term $term): ?Term
    {
        $one = Term::number(1);
        $some = Term::make('cst', [], '%some');
        $length = static fn (Term $sequence): Term => Term::make('opr', [$sequence], '0Len');
        $range = static fn (Term $last): Term => Term::make('range', [$one, $last]);
        $fun = static fn (Term $last, Term $body): Term => Term::bind('fun', $some, $body, [$range($last)]);
        $args = $term->args;
        foreach ($args as $arg) {
            if ($arg->isModal) {
                return null;
            }
        }
        switch ($term->name) {
            case '0Append':
            case '0\o':
                [$left, $right] = $args;
                $isLeft = Term::make('in', [$some, $range($length($left))]);
                [$added, $rest] = $term->name === '0Append'
                    ? [$one, $right]
                    : [$length($right), Term::apply($right, Term::make('-', [$some, $length($left)]))];
                return Term::equal($term, $fun(Term::make('+', [$length($left), $added]), Term::ite($isLeft, Term::apply($left, $some), $rest)));
            case '0Tail':
                // Only of a sequence that is not empty.
                return Term::or([
                    Term::equal($args[0], Term::make('tuple')),
                    Term::equal($term, $fun(Term::make('-', [$length($args[0]), $one]), Term::apply($args[0], Term::make('+', [$some, $one])))),
                ]);
            case '0SubSeq':
                [$sequence, $from, $to] = $args;
                return Term::equal($term, $fun(
                    Term::make('+', [Term::make('-', [$to, $from]), $one]),
                    Term::apply($sequence, Term::make('-', [Term::make('+', [$some, $from]), $one])),
                ));
        }
        return null;
    }
}
