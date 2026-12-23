<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Term;

/**
 * What is known in one case of a proof by contradiction.
 *
 * Holds equal terms in classes closed under congruence; atoms are terms too,
 * equal to TRUE or FALSE once known. Each fact carries, as bits, the case
 * splits it depends on, so that a contradiction says which of them matter.
 *
 * Copied with `clone` at each case split; PHP copies its arrays when written.
 */
final class Branch
{
    /** Terms that say what a set, function, tuple or record is made of. */
    private const array CONSTRUCTORS = [
        'enum' => 1, 'cup' => 1, 'cap' => 1, 'setminus' => 1, 'subset' => 1, 'union' => 1, 'filter' => 1, 'map' => 1, 'range' => 1,
        'funset' => 1, 'product' => 1, 'recordset' => 1, 'Nat' => 1, 'BOOLEAN' => 1,
        'fun' => 2, 'except' => 2, 'tuple' => 2, 'record' => 2,
    ];
    /** Sets whose equality is spelled out as having the same elements. */
    private const array COMPARED = ['enum' => 1, 'cup' => 1, 'cap' => 1, 'setminus' => 1, 'union' => 1, 'filter' => 1, 'map' => 1, 'range' => 1, 'subset' => 1];
    /** How many clauses or terms a branch may have before the search gives up. */
    private const int MAX_TERMS = 20000;
    /** How many parts of a tuple or record are compared with a function that is not one. */
    private const int MAX_PARTS = 12;
    /** How many pairs of sets or functions are compared at a time. */
    private const int MAX_PAIRS = 12;
    /** Rules applied to the result of a rule ... at most: `s = Tail(s)` gives s[i], s[i + 1], s[i + 2] and so on. */
    private const int MAX_STEPS = 16;
    private const int STEPS_OF_DIFFERENCE = 4;
    /** The largest exponent that is written out as a product. */
    private const int MAX_POWER = 4;

    /** @var array<int, Term> the terms seen, by id */
    public array $terms = [];
    /** @var array<int, int> the representative of each term's class */
    public array $rep = [];
    /** @var array<int, list<int>> terms of each class, by representative */
    public array $members = [];
    /** @var array<int, list<int>> terms with an argument in a class, by representative */
    public array $uses = [];
    /** @var array<int, list<int>> terms of each class that are in CONSTRUCTORS */
    public array $constructors = [];
    /** @var array<int, int> the literal in a class */
    public array $literal = [];
    /** @var array<string, int> terms by operator and classes of the arguments */
    private array $signatures = [];
    /** @var array<int, array{int, int}> the proof forest: an equal term, and the dependencies of that */
    private array $edges = [];
    /** @var array<string, list<int>> terms by operator, one per congruence class */
    public array $byOperator = [];
    /** @var array<int, int> how many instantiations away from the problem a term is */
    public array $generation = [];
    /** @var array<int, int> how many rules away from the problem, or from an instance, a term is */
    private array $depth = [];
    /** The depth of what is being added. */
    private int $steps = 0;
    /** Goes up each time that changes are looked at. */
    public int $clock = 0;
    /** @var array<int, int> when a term, or what is known of its arguments, last changed */
    public array $changed = [];
    /** @var array<int, array{int, int}> up to which generation and when each quantifier was matched */
    public array $matched = [];
    /** @var array<int, int> the numbers tried when the quantifiers were matched */
    public array $numbers = [];

    /** @var list<array{Term, int, int, int}> formulas to assert, with their dependencies, generation and depth */
    private array $queue = [];
    /** @var list<array{int, int, int}> pairs to merge */
    private array $merges = [];
    /** @var array<int, true> terms whose rules may say something new */
    private array $touched = [];
    /** @var array<string, true> rules applied */
    private array $applied = [];

    /** @var array<int, array{list<Term>, int, int, int}> disjunctions: the parts, dependencies, generation and depth */
    public array $clauses = [];
    private int $clauseCount = 0;
    /** @var array<int, list<int>> the clauses that each atom is in */
    private array $watches = [];
    /** @var array<int, true> clauses that may have another value than when last looked at */
    private array $dirty = [];
    /** @var array<int, array{Quantifier, int, int}> */
    public array $quantifiers = [];
    /** @var array<int, int> quantified formulas known to hold, with their dependencies */
    private array $held = [];
    /** @var array<int, int> those known not to hold */
    private array $denied = [];
    /** Whether values were tried where no pattern asks for them. */
    public bool $isGuessed = false;
    /** @var array<string, true> instances made or known to hold */
    public array $instances = [];
    /** Whether a comparison, a number or an equality changed since the last look at the arithmetic. */
    public bool $isArithmeticDirty = false;

    private int $true;
    private int $false;

    public function __construct(private readonly Simplifier $simplifier, private readonly Search $search)
    {
        $this->true = $this->add(Term::true(), 0);
        $this->false = $this->add(Term::false(), 0);
        $this->add(Term::make('Int'), 0);
    }

    public function assert(Term $formula, int $dependencies, int $generation = 0, int $steps = 0): void
    {
        $this->queue[] = [$formula, $dependencies, $generation, $steps];
    }

    public function tick(): void
    {
        $this->search->tick();
    }

    /** Draws every consequence that needs neither a case split nor an instance. */
    public function saturate(): void
    {
        while (true) {
            while ($this->queue !== [] || $this->merges !== [] || $this->touched !== []) {
                $this->search->tick();
                if ($this->merges !== []) {
                    $this->mergeAll();
                } elseif ($this->queue !== []) {
                    [$formula, $dependencies, $generation, $this->steps] = array_pop($this->queue);
                    $this->learn($formula, $dependencies, $generation);
                } else {
                    $id = array_key_first($this->touched);
                    unset($this->touched[$id]);
                    $this->applyRules($id);
                }
            }
            if ($this->propagateClauses()) {
                continue;
            }
            if ($this->isArithmeticDirty) {
                $this->isArithmeticDirty = false;
                (new Arithmetic($this))->propagate();
                if ($this->queue !== [] || $this->merges !== []) {
                    continue;
                }
            }
            if ($this->queue === [] && $this->merges === [] && $this->touched === []) {
                return;
            }
        }
    }

    private function learn(Term $formula, int $dependencies, int $generation): void
    {
        $isTrue = true;
        while ($formula->op === 'not') {
            $isTrue = !$isTrue;
            $formula = $formula->args[0];
        }
        switch ($formula->op) {
            case 'true':
            case 'false':
                if (($formula->op === 'true') !== $isTrue) {
                    throw new Conflict($dependencies);
                }
                return;
            case 'and':
            case 'or':
                if (($formula->op === 'and') === $isTrue) {
                    foreach ($formula->args as $part) {
                        $this->queue[] = [$isTrue ? $part : Term::not($part), $dependencies, $generation, $this->steps];
                    }
                    return;
                }
                $this->addClause(Simplifier::disjuncts($isTrue ? $formula : Term::not($formula)), $dependencies, $generation);
                return;
            case 'iff':
                [$left, $right] = $formula->args;
                $other = Term::not($right);
                $this->queue[] = [Term::or([Term::not($left), $isTrue ? $right : $other]), $dependencies, $generation, $this->steps];
                $this->queue[] = [Term::or([$left, $isTrue ? $other : $right]), $dependencies, $generation, $this->steps];
                return;
            case 'ite':
                if ($formula->isFormula()) {
                    [$condition, $then, $else] = $formula->args;
                    $this->queue[] = [Term::or([Term::not($condition), $isTrue ? $then : Term::not($then)]), $dependencies, $generation, $this->steps];
                    $this->queue[] = [Term::or([$condition, $isTrue ? $else : Term::not($else)]), $dependencies, $generation, $this->steps];
                    return;
                }
                break;
            case 'forall':
            case 'exists':
                if ($isTrue) {
                    $this->held[$formula->id] ??= $dependencies;
                } else {
                    $this->denied[$formula->id] ??= $dependencies;
                }
                foreach ($this->watches[$formula->id] ?? [] as $clause) {
                    $this->dirty[$clause] = true;
                }
                if (isset($this->held[$formula->id], $this->denied[$formula->id])) {
                    throw new Conflict($this->held[$formula->id] | $this->denied[$formula->id]);
                }
                if (isset($this->applied["Q{$formula->id}"])) {
                    return;
                }
                $this->applied["Q{$formula->id}"] = true;
                if (($formula->op === 'exists') === $isTrue) {
                    // One witness for each formula, wherever it is used.
                    $body = $formula->open(Term::make('cst', [], "!{$formula->id}"));
                    $this->queue[] = [$this->simplifier->simplify($isTrue ? $body : Term::not($body)), $dependencies, $generation, $this->steps];
                    return;
                }
                $quantifier = $this->search->getQuantifier($formula, $isTrue);
                foreach ($quantifier->ground as $term) {
                    $this->add($term, $generation);
                }
                $this->quantifiers[$formula->id] = [$quantifier, $dependencies, $generation];
                $pulled = $this->search->getQuantifier($formula, $isTrue, true);
                if ($pulled->patterns !== []) {
                    foreach ($pulled->ground as $term) {
                        $this->add($term, $generation);
                    }
                    $this->quantifiers[-$formula->id] = [$pulled, $dependencies, $generation];
                }
                return;
            case '=':
                if ($isTrue) {
                    $this->merges[] = [$this->add($formula->args[0], $generation), $this->add($formula->args[1], $generation), $dependencies];
                    return;
                }
                break;
        }
        if (!$isTrue && !$formula->isFormula()) {
            // Something that is not known to be a truth value is only known not to be TRUE.
            $formula = Term::equal($formula, Term::true());
        }
        $this->merges[] = [$this->add($formula, $generation), $isTrue ? $this->true : $this->false, $dependencies];
    }

    /** @param list<Term> $parts */
    private function addClause(array $parts, int $dependencies, int $generation): void
    {
        foreach ($parts as $part) {
            if ($this->evaluate($part) === true) {
                return;
            }
        }
        $index = $this->clauseCount++;
        foreach ($parts as $part) {
            $this->addAtoms($part, $generation, $index);
        }
        $this->dirty[$index] = true;
        $this->clauses[$index] = [$parts, $dependencies, $generation, $this->steps];
    }

    private function addAtoms(Term $formula, int $generation, int $clause): void
    {
        switch ($formula->op) {
            case 'and':
            case 'or':
            case 'iff':
            case 'not':
                foreach ($formula->args as $arg) {
                    $this->addAtoms($arg, $generation, $clause);
                }
                return;
            case 'ite':
                if ($formula->isFormula()) {
                    foreach ($formula->args as $arg) {
                        $this->addAtoms($arg, $generation, $clause);
                    }
                    return;
                }
                break;
            case 'forall':
            case 'exists':
                $this->watches[$formula->id][] = $clause;
                return;
        }
        $this->watches[$formula->id][] = $clause;
        $this->add($formula, $generation);
    }

    /**
     * Notes that something is known of these terms that was not, and so of the terms they are in.
     *
     * @param list<int> $ids
     */
    private function change(array $ids): void
    {
        while ($ids !== []) {
            $id = array_pop($ids);
            if (($this->changed[$id] ?? -1) === $this->clock) {
                continue;
            }
            $this->changed[$id] = $this->clock;
            $term = $this->terms[$id];
            // What is not known to be a truth value is not TRUE when that equation does not hold.
            foreach ($term->op === '=' ? [$id, $term->args[0]->id, $term->args[1]->id] : [$id] as $atom) {
                foreach ($this->watches[$atom] ?? [] as $clause) {
                    $this->dirty[$clause] = true;
                }
            }
            foreach ($this->uses[$this->rep[$id]] as $use) {
                if (($this->changed[$use] ?? -1) !== $this->clock) {
                    $ids[] = $use;
                }
            }
        }
    }

    /** Uses clauses with one part left, and drops those that hold. Whether anything was learned. */
    private function propagateClauses(): bool
    {
        $found = false;
        $dirty = $this->dirty;
        ksort($dirty);
        $this->dirty = [];
        $this->clock++;
        foreach (array_intersect_key($this->clauses, $dirty) as $index => [$parts, $dependencies, $generation, $steps]) {
            $open = [];
            $isSatisfied = false;
            foreach ($parts as $part) {
                $value = $this->evaluate($part);
                if ($value === true) {
                    $isSatisfied = true;
                    break;
                }
                if ($value === false) {
                    $dependencies |= $this->explainValue($part, false);
                } else {
                    $open[] = $part;
                }
            }
            if ($isSatisfied) {
                unset($this->clauses[$index]);
                continue;
            }
            if ($open === []) {
                throw new Conflict($dependencies);
            }
            if (count($open) === 1) {
                unset($this->clauses[$index]);
                $this->queue[] = [$open[0], $dependencies, $generation, $steps];
                $found = true;
            } elseif (count($open) < count($parts)) {
                $this->clauses[$index] = [$open, $dependencies, $generation, $steps];
            }
        }
        return $found;
    }

    // Values of formulas

    public function isTrue(int $id): bool
    {
        return $this->rep[$id] === $this->rep[$this->true];
    }

    public function isFalse(int $id): bool
    {
        return $this->rep[$id] === $this->rep[$this->false];
    }

    /** Whether a formula is known to hold (true) or not to hold (false). */
    public function evaluate(Term $formula): ?bool
    {
        switch ($formula->op) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'not':
                $value = $this->evaluate($formula->args[0]);
                return $value === null ? null : !$value;
            case 'and':
            case 'or':
                $zero = $formula->op === 'or';
                $isKnown = true;
                foreach ($formula->args as $arg) {
                    $value = $this->evaluate($arg);
                    if ($value === $zero) {
                        return $zero;
                    }
                    $isKnown = $isKnown && $value !== null;
                }
                return $isKnown ? !$zero : null;
            case 'iff':
                $left = $this->evaluate($formula->args[0]);
                $right = $left === null ? null : $this->evaluate($formula->args[1]);
                return $right === null ? null : $left === $right;
            case 'forall':
            case 'exists':
                return isset($this->held[$formula->id]) ? true : (isset($this->denied[$formula->id]) ? false : null);
            case 'ite':
                if (!$formula->isFormula()) {
                    break;
                }
                $condition = $this->evaluate($formula->args[0]);
                return $condition === null ? null : $this->evaluate($formula->args[$condition ? 1 : 2]);
            case '=':
                $left = $this->find($formula->args[0]);
                $right = $this->find($formula->args[1]);
                if ($left !== null && $right !== null) {
                    if ($this->rep[$left] === $this->rep[$right]) {
                        return true;
                    }
                    if ($this->haveDifferentLiterals($left, $right)) {
                        return false;
                    }
                }
                break;
        }
        $id = $this->find($formula);
        if ($id !== null) {
            if ($this->isTrue($id)) {
                return true;
            }
            if ($this->isFalse($id)) {
                return false;
            }
            if (!$formula->isFormula()) {
                $equation = $this->find(Term::equal($formula, Term::true()));
                return $equation !== null && $this->isFalse($equation) ? false : null;
            }
        }
        return null;
    }

    /** The dependencies of a value that evaluate() gives for a formula whose atoms were added. */
    public function explainValue(Term $formula, bool $value): int
    {
        switch ($formula->op) {
            case 'true':
            case 'false':
                return 0;
            case 'not':
                return $this->explainValue($formula->args[0], !$value);
            case 'and':
            case 'or':
                $zero = $formula->op === 'or';
                $dependencies = 0;
                foreach ($formula->args as $arg) {
                    if ($value !== $zero) {
                        $dependencies |= $this->explainValue($arg, $value);
                    } elseif ($this->evaluate($arg) === $value) {
                        return $this->explainValue($arg, $value);
                    }
                }
                return $dependencies;
            case 'iff':
                [$left, $right] = $formula->args;
                return $this->explainValue($left, (bool) $this->evaluate($left)) | $this->explainValue($right, (bool) $this->evaluate($right));
            case 'forall':
            case 'exists':
                return $value ? $this->held[$formula->id] : $this->denied[$formula->id];
            case 'ite':
                if (!$formula->isFormula()) {
                    break;
                }
                $condition = (bool) $this->evaluate($formula->args[0]);
                return $this->explainValue($formula->args[0], $condition) | $this->explainValue($formula->args[$condition ? 1 : 2], $value);
            case '=':
                [$left, $right] = [$formula->args[0]->id, $formula->args[1]->id];
                if ($value) {
                    return $this->explain($left, $right);
                }
                if ($this->haveDifferentLiterals($left, $right)) {
                    return $this->explain($left, $this->literal[$this->rep[$left]]) | $this->explain($right, $this->literal[$this->rep[$right]]);
                }
                break;
        }
        if (!$formula->isFormula() && !$value && !$this->isFalse($formula->id)) {
            return $this->explain((int) $this->find(Term::equal($formula, Term::true())), $this->false);
        }
        return $this->explain($formula->id, $value ? $this->true : $this->false);
    }

    private function haveDifferentLiterals(int $left, int $right): bool
    {
        $left = $this->literal[$this->rep[$left]] ?? null;
        $right = $this->literal[$this->rep[$right]] ?? null;
        return $left !== null && $right !== null && $left !== $right && self::kindOf($this->terms[$left]) === self::kindOf($this->terms[$right]);
    }

    private static function kindOf(Term $literal): string
    {
        return $literal->op === 'num' || $literal->op === 'str' ? $literal->op : 'truth';
    }

    // Terms

    /** The id of a term that is known to equal this one, or null when there is none yet. */
    public function find(Term $term): ?int
    {
        if (isset($this->rep[$term->id])) {
            return $term->id;
        }
        if ($term->args === [] || self::isOpaque($term)) {
            return null;
        }
        $signature = $this->sign($term);
        return $signature === null ? null : $this->signatures[$signature] ?? null;
    }

    private static function isOpaque(Term $term): bool
    {
        if ($term->op === 'opr' && $term->name[0] >= '2') {
            // Constants that are equal now always are.
            foreach ($term->args as $arg) {
                if ($arg->level > 0) {
                    return true;
                }
            }
            return false;
        }
        return in_array($term->op, ['enabled', 'always', 'eventually', 'leadsto', 'wf', 'sf'], true);
    }

    /** The arguments of a term that equal terms can replace: not the body of a binder. @return list<Term> */
    public static function parts(Term $term): array
    {
        return match (true) {
            $term->binds !== 0 => array_slice($term->args, 0, -1),
            self::isOpaque($term) => [],
            default => $term->args,
        };
    }

    private function sign(Term $term): ?string
    {
        $classes = [];
        foreach (self::parts($term) as $arg) {
            $id = $this->find($arg);
            if ($id === null) {
                return null;
            }
            $classes[] = $this->rep[$id];
        }
        if ($term->op === '=' && $classes[0] > $classes[1]) {
            $classes = [$classes[1], $classes[0]];
        }
        $body = $term->binds === 0 ? '' : $term->args[count($term->args) - 1]->id . ':' . $term->binds;
        return "{$term->op}\x00{$term->name}\x00{$body}\x00" . implode(',', $classes);
    }

    public function add(Term $term, int $generation): int
    {
        $id = $term->id;
        if (isset($this->rep[$id])) {
            if ($this->generation[$id] > $generation) {
                $this->generation[$id] = $generation;
                $this->changed[$id] = $this->clock;
            }
            if ($this->depth[$id] > $this->steps) {
                if ($this->depth[$id] >= self::MAX_STEPS) {
                    $this->touched[$id] = true;
                }
                $this->depth[$id] = $this->steps;
            }
            return $id;
        }
        if (count($this->rep) > self::MAX_TERMS) {
            throw new Unproved(true);
        }
        $parts = self::parts($term);
        foreach ($parts as $arg) {
            $this->add($arg, $generation);
        }
        $this->terms[$id] = $term;
        $this->rep[$id] = $id;
        $this->members[$id] = [$id];
        $this->uses[$id] = [];
        $this->generation[$id] = $generation;
        $this->depth[$id] = $this->steps;
        $this->changed[$id] = $this->clock;
        if ($term->isLiteral()) {
            $this->literal[$id] = $id;
        }
        if (isset(self::CONSTRUCTORS[$term->op]) || ($term->op === 'opr' && $term->name === '0Seq')) {
            $this->constructors[$id] = [$id];
        }
        foreach ($parts as $arg) {
            $this->uses[$this->rep[$arg->id]][] = $id;
        }
        if ($term->args !== [] && !self::isOpaque($term)) {
            $signature = $this->sign($term);
            $same = $this->signatures[$signature] ?? null;
            if ($same !== null) {
                $this->merges[] = [$id, $same, $this->explainCongruence($term, $this->terms[$same])];
                $this->touched[$id] = true;
                return $id;
            }
            $this->signatures[$signature] = $id;
        }
        $this->byOperator[$term->isLiteral() ? $term->op : $term->op . $term->name][] = $id;
        if ($term->op === '=' && $this->rep[$term->args[0]->id] === $this->rep[$term->args[1]->id]) {
            $this->merges[] = [$id, $this->true, $this->explain($term->args[0]->id, $term->args[1]->id)];
        }
        if (in_array($term->op, ['num', '+', '-', '*', 'neg', '<=', '<'], true)) {
            $this->isArithmeticDirty = true;
        }
        $this->touched[$id] = true;
        return $id;
    }

    private function explainCongruence(Term $left, Term $right): int
    {
        $lefts = self::parts($left);
        $rights = self::parts($right);
        if ($left->op === '=' && $this->rep[$lefts[0]->id] !== $this->rep[$rights[0]->id]) {
            $rights = [$rights[1], $rights[0]];
        }
        $dependencies = 0;
        foreach ($lefts as $index => $arg) {
            $dependencies |= $this->explain($arg->id, $rights[$index]->id);
        }
        return $dependencies;
    }

    public function merge(int $left, int $right, int $dependencies): void
    {
        $this->merges[] = [$left, $right, $dependencies];
    }

    private function mergeAll(): void
    {
        while ($this->merges !== []) {
            [$left, $right, $dependencies] = array_pop($this->merges);
            $from = $this->rep[$left];
            $into = $this->rep[$right];
            if ($from === $into) {
                continue;
            }
            if ($this->haveDifferentLiterals($left, $right)) {
                throw new Conflict($dependencies | $this->explain($left, $this->literal[$from]) | $this->explain($right, $this->literal[$into]));
            }
            if (count($this->members[$from]) + count($this->uses[$from]) > count($this->members[$into]) + count($this->uses[$into])) {
                [$from, $into, $left, $right] = [$into, $from, $right, $left];
            }
            // The tree of $left hangs from $right, so its path to the root turns around.
            $node = $left;
            $edge = [$right, $dependencies];
            while ($edge !== null) {
                $next = $this->edges[$node] ?? null;
                $this->edges[$node] = $edge;
                $edge = $next === null ? null : [$node, $next[1]];
                $node = $next[0] ?? $node;
            }
            $trueClass = $this->rep[$this->true];
            $falseClass = $this->rep[$this->false];
            if ($from === $trueClass || $from === $falseClass) {
                $assigned = $this->members[$into];
            } elseif ($into === $trueClass || $into === $falseClass) {
                $assigned = $this->members[$from];
            } else {
                $assigned = [];
            }
            $constructors = [$this->constructors[$from] ?? [], $this->constructors[$into] ?? []];
            foreach ($this->members[$from] as $member) {
                $this->rep[$member] = $into;
                $this->members[$into][] = $member;
            }
            if ($constructors[0] !== [] || $constructors[1] !== []) {
                foreach ($this->members[$into] as $member) {
                    if ($this->terms[$member]->op === 'domain') {
                        $this->touched[$member] = true;
                    }
                }
            }
            if (isset($this->literal[$from])) {
                $this->literal[$into] ??= $this->literal[$from];
            }
            $uses = $this->uses[$from];
            $others = $this->uses[$into];
            unset($this->members[$from], $this->uses[$from], $this->constructors[$from]);
            foreach ($uses as $use) {
                $term = $this->terms[$use];
                $signature = $this->sign($term);
                $same = $this->signatures[$signature] ?? null;
                if ($same === null) {
                    $this->signatures[$signature] = $use;
                } elseif ($this->rep[$same] !== $this->rep[$use]) {
                    $this->merges[] = [$use, $same, $this->explainCongruence($term, $this->terms[$same])];
                }
                if ($term->op === '=' && $this->rep[$term->args[0]->id] === $this->rep[$term->args[1]->id]) {
                    $this->merges[] = [$use, $this->true, $this->explain($term->args[0]->id, $term->args[1]->id)];
                }
                $this->uses[$into][] = $use;
                if ($constructors[1] !== []) {
                    $this->touched[$use] = true;
                }
            }
            if ($constructors[0] !== []) {
                foreach ($others as $use) {
                    $this->touched[$use] = true;
                }
            }
            if ($constructors[0] !== [] || $constructors[1] !== []) {
                $this->constructors[$into] = [...$constructors[1], ...$constructors[0]];
                $this->relateConstructors($constructors[0], $constructors[1]);
            }
            $this->change([...$assigned, ...$uses, ...$others]);
            foreach ($assigned as $member) {
                $this->touched[$member] = true;
                $term = $this->terms[$member];
                if ($term->op === '=' && $this->isTrue($member)) {
                    $this->merges[] = [$term->args[0]->id, $term->args[1]->id, $this->explain($member, $this->true)];
                }
            }
            $this->isArithmeticDirty = true;
        }
    }

    /**
     * Equal tuples and records have equal parts, and equal sets the same elements.
     *
     * @param list<int> $lefts
     * @param list<int> $rights
     */
    private function relateConstructors(array $lefts, array $rights): void
    {
        foreach ($lefts as $left) {
            foreach ($rights as $right) {
                [$one, $two] = [$this->terms[$left], $this->terms[$right]];
                if (isset(self::COMPARED[$one->op], self::COMPARED[$two->op])) {
                    $some = Term::make('cst', [], '%some');
                    $same = Term::bind('forall', $some, Term::iff(Term::make('in', [$some, $one]), Term::make('in', [$some, $two])));
                    $this->derive("{$left}={$right}", $same, $this->explain($left, $right), max($this->generation[$left], $this->generation[$right]));
                    continue;
                }
                if ((self::CONSTRUCTORS[$one->op] ?? 0) === 2 && (self::CONSTRUCTORS[$two->op] ?? 0) === 2 && ($one->op !== $two->op || $one->op === 'fun' || $one->op === 'except')) {
                    $this->derive("{$left}={$right}", self::sameValues($one, $two), $this->explain($left, $right), max($this->generation[$left], $this->generation[$right]));
                    continue;
                }
                $equation = $this->search->relate($one, $two);
                if ($equation !== null) {
                    $this->queue[] = [$equation, $this->explain($left, $right), max($this->generation[$left], $this->generation[$right]), $this->steps];
                }
            }
        }
    }

    /** What two equal functions written out say of their domains and values. */
    private static function sameValues(Term $one, Term $two): Term
    {
        $parts = [Term::equal(Term::make('domain', [$one]), Term::make('domain', [$two]))];
        foreach ([$one, $two] as $function) {
            $indices = match ($function->op) {
                'except' => [$function->args[1]],
                'tuple' => array_map(static fn (int $index) => Term::number($index + 1), array_keys(array_slice($function->args, 0, self::MAX_PARTS))),
                'record' => array_map(static fn (string $field) => Term::make('str', [], $field), array_slice(explode(',', $function->name), 0, self::MAX_PARTS)),
                default => [],
            };
            foreach ($indices as $index) {
                $parts[] = Term::equal(Term::apply($one, $index), Term::apply($two, $index));
            }
        }
        if ($one->op === 'fun' && $two->op === 'fun' && !$one->isModal && !$two->isModal) {
            $some = Term::make('cst', [], '%some');
            $parts[] = Term::bind('forall', $some, Term::implies(Term::make('in', [$some, $one->args[0]]), Term::equal($one->open($some), $two->open($some))));
        }
        return Term::and($parts);
    }

    /** The dependencies of two terms being equal. */
    public function explain(int $left, int $right): int
    {
        if ($left === $right) {
            return 0;
        }
        $seen = [$left => 0];
        $dependencies = 0;
        for ($node = $left; isset($this->edges[$node]); ) {
            [$node, $why] = $this->edges[$node];
            $seen[$node] = $dependencies |= $why;
        }
        $dependencies = 0;
        for ($node = $right; !isset($seen[$node]); ) {
            [$node, $why] = $this->edges[$node];
            $dependencies |= $why;
        }
        return $dependencies | $seen[$node];
    }

    // Rules

    /** Asserts a formula once, for the reason named by the key. */
    private function derive(string $key, Term $formula, int $dependencies, int $generation): void
    {
        if (!isset($this->applied[$key])) {
            $this->applied[$key] = true;
            $this->queue[] = [$this->simplifier->simplify($formula), $dependencies, $generation, $this->steps];
        }
    }

    private function applyRules(int $id): void
    {
        $term = $this->terms[$id];
        $generation = $this->generation[$id];
        if ($this->depth[$id] >= self::MAX_STEPS) {
            return;
        }
        $this->steps = $this->depth[$id] + 1;
        switch ($term->op) {
            case 'in':
                $isTrue = $this->isTrue($id);
                if (!$isTrue && !$this->isFalse($id)) {
                    return;
                }
                [$element, $set] = $term->args;
                foreach ($this->constructors[$this->rep[$set->id]] ?? [] as $constructor) {
                    if (isset($this->applied["{$id},{$constructor}"])) {
                        continue;
                    }
                    $meaning = $this->simplifier->expand($element, $this->terms[$constructor]);
                    if ($meaning !== null) {
                        $why = $this->explain($id, $isTrue ? $this->true : $this->false) | $this->explain($set->id, $constructor);
                        $this->derive("{$id},{$constructor}", $isTrue ? $meaning : Term::not($meaning), $why, $generation);
                    }
                }
                return;
            case '=':
                if ($this->isFalse($id)) {
                    $this->separate($id, $term, $generation);
                }
                return;
            case 'app':
                foreach ($this->constructors[$this->rep[$term->args[0]->id]] ?? [] as $constructor) {
                    if (!isset($this->applied["{$id},{$constructor}"])) {
                        $meaning = $this->apply($term, $this->terms[$constructor]);
                        if ($meaning !== null) {
                            $this->derive("{$id},{$constructor}", $meaning, $this->explain($term->args[0]->id, $constructor), $generation);
                        }
                    }
                }
                return;
            case 'domain':
                foreach ($this->constructors[$this->rep[$term->args[0]->id]] ?? [] as $constructor) {
                    if ((self::CONSTRUCTORS[$this->terms[$constructor]->op] ?? 0) === 2) {
                        $domain = $this->simplifier->simplify(Term::make('domain', [$this->terms[$constructor]]));
                        if ($domain->op !== 'domain' || $domain->args[0] !== $this->terms[$constructor]) {
                            $this->derive("{$id},{$constructor}", Term::equal($term, $domain), $this->explain($term->args[0]->id, $constructor), $generation);
                        }
                    }
                }
                $length = Term::make('opr', [$term->args[0]], '0Len');
                foreach ($this->find($length) === null ? [] : $this->constructors[$this->rep[$id]] ?? [] as $constructor) {
                    $range = $this->terms[$constructor];
                    if ($range->op === 'range' && $range->args[0]->name === '1') {
                        $this->derive("{$id},{$constructor},len", Term::implies(Term::make('in', [$range->args[1], Term::make('Nat')]), Term::equal($length, $range->args[1])), $this->explain($id, $constructor), $generation);
                    }
                }
                return;
            case 'isfun':
                foreach ($this->constructors[$this->rep[$term->args[0]->id]] ?? [] as $constructor) {
                    if ((self::CONSTRUCTORS[$this->terms[$constructor]->op] ?? 0) === 2) {
                        $this->merges[] = [$id, $this->true, $this->explain($term->args[0]->id, $constructor)];
                        break;
                    }
                }
                return;
            case 'ite':
                [$condition, $then, $else] = $term->args;
                if (!isset($this->applied[(string) $id])) {
                    // Not simplified: `(IF c THEN TRUE ELSE FALSE) = TRUE` would become c.
                    $this->applied[(string) $id] = true;
                    $this->queue[] = [Term::or([Term::not($condition), self::equation($term, $then)]), 0, $generation, $this->steps];
                    $this->queue[] = [Term::or([$condition, self::equation($term, $else)]), 0, $generation, $this->steps];
                }
                return;
            case 'choose':
                if (Simplifier::canReplace($term, $term)) {
                    $body = $term->open($term);
                    $this->derive("{$id}", Term::or([Term::make('forall', [Term::not($term->args[0])], '', $term->binds), $body]), 0, $generation);
                }
                return;
            case '*':
                if ($term->args[0]->op !== 'num' && $term->args[1]->op !== 'num' && $generation < 4) {
                    // Many cases, so later than others.
                    $this->derive("{$id}", Arithmetic::sign($term), 0, $generation + 1);
                }
                return;
            case '^':
                [$base, $exponent] = $term->args;
                if ($exponent->op === 'num' && (int) $exponent->name >= 1 && (int) $exponent->name <= self::MAX_POWER) {
                    $product = $base;
                    for ($power = 1; $power < (int) $exponent->name; $power++) {
                        $product = Term::make('*', [$product, $base]);
                    }
                    $this->derive("{$id}", Term::implies(Term::make('in', [$base, Term::make('Int')]), Term::equal($term, $product)), 0, $generation);
                }
                return;
            case 'div':
            case 'mod':
                [$dividend, $divisor] = $term->args;
                $quotient = Term::make('div', $term->args);
                $rest = Term::make('mod', $term->args);
                $int = Term::make('Int');
                $one = Term::number(1);
                $this->derive("div{$dividend->id},{$divisor->id}", Term::or([
                    Term::not(Term::make('in', [$dividend, $int])),
                    Term::not(Term::make('in', [$divisor, $int])),
                    Term::not(Term::make('<', [Term::number(0), $divisor])),
                    Term::and([
                        // The product below is only linear for a number.
                        Term::or([Term::make('<', [$dividend, Term::number(0)]), Term::make('<=', [$divisor, $dividend]), Term::and([Term::equal($rest, $dividend), Term::equal($quotient, Term::number(0))])]),
                        Term::or([Term::not(Term::equal($dividend, $divisor)), Term::and([Term::equal($rest, Term::number(0)), Term::equal($quotient, $one)])]),
                        Term::make('in', [$quotient, $int]), Term::make('in', [$rest, $int]),
                        Term::equal($dividend, Term::make('+', [Term::make('*', [$divisor, $quotient]), $rest])),
                        Term::make('<=', [Term::number(0), $rest]), Term::make('<', [$rest, $divisor]),
                    ]),
                ]), 0, $generation);
                return;
            case 'opr':
                if ($term->name === '0Len') {
                    foreach ($this->constructors[$this->rep[$term->args[0]->id]] ?? [] as $constructor) {
                        $sequence = $this->terms[$constructor];
                        $domain = $this->simplifier->simplify(Term::make('domain', [$sequence]));
                        if ($domain->op === 'range' && $domain->args[0]->name === '1') {
                            $length = $domain->args[1];
                            $this->derive("{$id},{$constructor}", Term::implies(Term::make('in', [$length, Term::make('Nat')]), Term::equal($term, $length)), $this->explain($term->args[0]->id, $constructor), $generation);
                        }
                    }
                    $domain = $this->simplifier->simplify(Term::make('domain', [$term->args[0]]));
                    if ($domain->op === 'domain') {
                        $this->touched[$this->add($domain, $generation)] = true;
                    }
                    return;
                }
                if ($term->name === '0Cardinality' || $term->name === '0IsFiniteSet') {
                    if ($term->name === '0Cardinality') {
                        $isFinite = Term::make('opr', $term->args, '0IsFiniteSet');
                        $this->derive("{$id}:", Term::implies($isFinite, Term::make('in', [$term, Term::make('Nat')])), 0, $generation);
                    }
                    foreach ($this->constructors[$this->rep[$term->args[0]->id]] ?? [] as $constructor) {
                        $set = $this->terms[$constructor];
                        if ($set->op === 'enum' && ($term->name === '0IsFiniteSet' || count($set->args) < 2)) {
                            $value = $term->name === '0IsFiniteSet' ? $term : Term::equal($term, Term::number(count($set->args)));
                            $this->derive("{$id}", $value, $this->explain($term->args[0]->id, $constructor), $generation);
                        }
                    }
                    return;
                }
                $meaning = $this->search->define($term);
                if ($meaning !== null) {
                    $this->derive("{$id}", $meaning, 0, $generation);
                }
                return;
        }
    }

    private static function equation(Term $left, Term $right): Term
    {
        return Term::make('=', $left->id < $right->id ? [$left, $right] : [$right, $left]);
    }

    /** What applying a function written out gives. */
    private function apply(Term $term, Term $function): ?Term
    {
        [, $argument] = $term->args;
        $in = Term::make('in', [$argument, Term::make('domain', [$function])]);
        switch ($function->op) {
            case 'fun':
                return Simplifier::canReplace($function, $argument)
                    ? Term::implies(Term::make('in', [$argument, $function->args[0]]), Term::equal($term, $function->open($argument)))
                    : null;
            case 'except':
                [$old, $index, $value] = $function->args;
                $isIndex = Term::equal($argument, $index);
                return Term::implies($in, Term::and([
                    Term::or([Term::not($isIndex), Term::equal($term, $value)]),
                    Term::or([$isIndex, Term::equal($term, Term::apply($old, $argument))]),
                ]));
            case 'tuple':
            case 'record':
                $cases = [];
                $names = $function->op === 'record' ? explode(',', $function->name) : [];
                foreach ($function->args as $position => $value) {
                    $index = $names === [] ? Term::number($position + 1) : Term::make('str', [], $names[$position]);
                    $cases[] = Term::implies(Term::equal($argument, $index), Term::equal($term, $value));
                }
                return Term::and($cases);
        }
        return null;
    }

    /** Uses that two terms differ. */
    private function separate(int $id, Term $equation, int $generation, bool $isLast = false): void
    {
        [$left, $right] = $equation->args;
        // What a difference makes, a witness mostly, differs from other things too.
        $this->steps = $this->depth[$id] + self::STEPS_OF_DIFFERENCE;
        if ($this->steps > self::MAX_STEPS) {
            return;
        }
        $why = $this->explain($id, $this->false);
        $lefts = $this->constructors[$this->rep[$left->id]] ?? [];
        $rights = $this->constructors[$this->rep[$right->id]] ?? [];
        foreach ($lefts as $one) {
            foreach ($rights as $two) {
                $parts = $this->search->relate($this->terms[$one], $this->terms[$two]);
                if ($parts !== null) {
                    $this->derive("{$id},{$one},{$two}", Term::not($parts), $why | $this->explain($left->id, $one) | $this->explain($right->id, $two), $generation);
                    return;
                }
            }
        }
        $some = Term::make('cst', [], '%some');
        foreach ($this->members[$this->rep[$left->id]] as $one) {
            foreach ($this->terms[$one]->op === 'choose' && !$this->terms[$one]->isModal ? $this->members[$this->rep[$right->id]] : [] as $two) {
                if ($this->terms[$two]->op === 'choose' && !$this->terms[$two]->isModal) {
                    // The same property gives the same choice.
                    $this->derive("{$one}#{$two}", Term::bind('exists', $some, Term::not(Term::iff($this->terms[$one]->open($some), $this->terms[$two]->open($some)))), $why | $this->explain($left->id, $one) | $this->explain($right->id, $two), $generation);
                }
            }
        }
        foreach ([[$left, $right, $lefts], [$right, $left, $rights]] as [$known, $other, $constructors]) {
            foreach ($constructors as $constructor) {
                $term = $this->terms[$constructor];
                if ((self::CONSTRUCTORS[$term->op] ?? 1) === 1) {
                    // Sets that differ have different elements.
                    $this->derive("{$id}", Term::bind('exists', $some, Term::not(Term::iff(Term::make('in', [$some, $term]), Term::make('in', [$some, $other])))), $why | $this->explain($known->id, $constructor), $generation);
                    return;
                }
                // Functions that differ have different domains or values.
                $this->derive("{$id}", $this->differ($known, $other), $why, $generation);
                return;
            }
        }
        $isFunction = $this->find(Term::make('isfun', [$left]));
        $isOther = $this->find(Term::make('isfun', [$right]));
        if ($isFunction !== null && $isOther !== null && $this->isTrue($isFunction) && $this->isTrue($isOther)) {
            $this->derive("{$id}", $this->differ($left, $right), $why, $generation);
            return;
        }
        // Sets about whose elements something is said.
        foreach ($this->isNumber($left) || $this->isNumber($right) ? [] : [$left, $right] as $set) {
            foreach ($this->uses[$this->rep[$set->id]] as $use) {
                $term = $this->terms[$use];
                if ($isLast || in_array($term->op, ['cup', 'cap', 'setminus', 'subset', 'union'], true) || ($term->op === 'in' && $this->rep[$term->args[1]->id] === $this->rep[$set->id])) {
                    $this->derive("{$id}", Term::bind('exists', $some, Term::not(Term::iff(Term::make('in', [$some, $left]), Term::make('in', [$some, $right])))), $why, $generation);
                    return;
                }
            }
        }
    }

    /** Whether a term is known to be a number: nothing is known of its elements, if any. */
    private function isNumber(Term $term): bool
    {
        $class = $this->rep[$term->id];
        if (isset($this->literal[$class])) {
            return true;
        }
        foreach ($this->uses[$class] as $use) {
            $other = $this->terms[$use];
            if (in_array($other->op, ['<=', '<', '+', '-', '*', 'neg', 'range'], true) || ($other->op === 'in' && $other->args[1]->op === 'Int' && $this->isTrue($use))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The results of an operator or function differ only when what it is
     * applied to does. Useful when that is a set or a number, about which more
     * can be said. Whether anything was learned.
     *
     * @param int $limit terms of this generation or later are left for later: differences make witnesses, which differ too
     */
    public function separateArguments(int $limit): bool
    {
        $before = count($this->applied);
        $pairs = [];
        foreach ($this->byOperator['='] ?? [] as $id) {
            if ($this->isFalse($id)) {
                [$left, $right] = $this->terms[$id]->args;
                $pairs[] = [$this->members[$this->rep[$left->id]], $this->members[$this->rep[$right->id]], $this->explain($id, $this->false), $left->id, $right->id];
            }
        }
        $pairs[] = [$this->members[$this->rep[$this->true]], $this->members[$this->rep[$this->false]], 0, $this->true, $this->false];
        foreach ($pairs as [$lefts, $rights, $why, $left, $right]) {
            $byOperator = [];
            foreach ($rights as $id) {
                $term = $this->terms[$id];
                if (in_array($term->op, ['opr', 'app', 'in', '<=', '<'], true) && !self::isOpaque($term)) {
                    $byOperator[$term->op . $term->name][] = $id;
                }
            }
            foreach ($lefts as $one) {
                $term = $this->terms[$one];
                foreach (self::isOpaque($term) ? [] : $byOperator[$term->op . $term->name] ?? [] as $two) {
                    $this->search->tick();
                    $other = $this->terms[$two];
                    $generation = max($this->generation[$one], $this->generation[$two]);
                    if (count($term->args) !== count($other->args) || $generation >= $limit) {
                        continue;
                    }
                    $equal = [];
                    $areKnown = true;
                    $reason = 0;
                    foreach ($term->args as $index => $arg) {
                        $with = $other->args[$index];
                        if ($this->rep[$arg->id] === $this->rep[$with->id]) {
                            $reason |= $this->explain($arg->id, $with->id);
                            continue;
                        }
                        $areKnown = $areKnown && isset($this->constructors[$this->rep[$arg->id]], $this->constructors[$this->rep[$with->id]]);
                        $equal[] = Term::not(Term::equal($arg, $with));
                    }
                    if ($equal !== [] && ($areKnown || count($equal) === 1)) {
                        $this->steps = max($this->depth[$one], $this->depth[$two]) + 1;
                        $this->derive("{$one}#{$two}", Term::or($equal), $why | $reason | $this->explain($left, $one) | $this->explain($right, $two), $generation + 1);
                    }
                }
            }
        }
        return count($this->applied) > $before;
    }

    /**
     * Sets and functions written out as arguments of the same operator, as in
     * `Cardinality({x \in S : P(x)})`, are equal or differ somewhere. Whether anything was learned.
     */
    public function compareArguments(): bool
    {
        $before = count($this->applied);
        $budget = self::MAX_PAIRS;
        foreach ($this->byOperator as $terms) {
            $first = $this->terms[$terms[0]];
            if ($first->op !== 'opr' || $first->args === [] || self::isOpaque($first) || $first->name === '0Seq') {
                continue;
            }
            foreach ($terms as $position => $one) {
                foreach (array_slice($terms, $position + 1) as $two) {
                    $this->search->tick();
                    if ($this->rep[$one] === $this->rep[$two] || count($this->terms[$one]->args) !== count($this->terms[$two]->args)) {
                        continue;
                    }
                    $clauses = [];
                    foreach ($this->terms[$one]->args as $index => $arg) {
                        $other = $this->terms[$two]->args[$index];
                        if ($this->rep[$arg->id] === $this->rep[$other->id]) {
                            continue;
                        }
                        $equation = $this->find(Term::equal($arg, $other));
                        $formula = $equation !== null && $this->isFalse($equation) ? null : $this->compareTerms($arg, $other);
                        if ($formula === null) {
                            continue 2;
                        }
                        $clauses[] = $formula;
                    }
                    $this->steps = max($this->depth[$one], $this->depth[$two]) + self::STEPS_OF_DIFFERENCE;
                    if ($clauses !== [] && $this->steps <= self::MAX_STEPS && $budget-- > 0) {
                        $this->derive("{$one}~{$two}", Term::and($clauses), 0, max($this->generation[$one], $this->generation[$two]));
                    }
                }
            }
        }
        return count($this->applied) > $before;
    }

    /** That two sets or functions written out are equal or differ somewhere, or null when they are something else. */
    private function compareTerms(Term $left, Term $right): ?Term
    {
        $kinds = [];
        foreach ([$left, $right] as $term) {
            foreach ($this->constructors[$this->rep[$term->id]] ?? [] as $constructor) {
                $kinds[] = self::CONSTRUCTORS[$this->terms[$constructor]->op] ?? 1;
                break;
            }
        }
        if (count($kinds) < 2 || $kinds[0] !== $kinds[1]) {
            return null;
        }
        if ($kinds[0] === 2) {
            return Term::or([Term::equal($left, $right), $this->differ($left, $right)]);
        }
        $some = Term::make('cst', [], '%some');
        return Term::or([Term::equal($left, $right), Term::bind('exists', $some, Term::not(Term::iff(Term::make('in', [$some, $left]), Term::make('in', [$some, $right]))))]);
    }

    private function differ(Term $left, Term $right): Term
    {
        $some = Term::make('cst', [], '%some');
        $domain = Term::make('domain', [$left]);
        return Term::or([
            Term::not(Term::make('isfun', [$left])),
            Term::not(Term::make('isfun', [$right])),
            Term::not(Term::equal($domain, Term::make('domain', [$right]))),
            Term::bind('exists', $some, Term::and([Term::make('in', [$some, $domain]), Term::not(Term::equal(Term::apply($left, $some), Term::apply($right, $some)))])),
        ]);
    }

    /** Looks again at pairs that differ, which rules may now say more about. */
    public function retouchDifferences(): bool
    {
        $before = count($this->applied);
        foreach ($this->byOperator['='] ?? [] as $id) {
            if ($this->isFalse($id)) {
                [$left, $right] = $this->terms[$id]->args;
                $isKnown = isset($this->literal[$this->rep[$left->id]]) || isset($this->literal[$this->rep[$right->id]]);
                $this->separate($id, $this->terms[$id], $this->generation[$id], !$isKnown && $this->generation[$id] === 0);
            }
        }
        return count($this->applied) > $before;
    }
}
