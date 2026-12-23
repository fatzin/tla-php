<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

use TlaPhp\Proof\Term;

/**
 * Arithmetic over the integers, for the comparisons known in a branch: linear,
 * with each product of variables as one more variable. What signs and bounds
 * say of a product is added by multiply() and by Branch, as formulas.
 *
 * Only terms known to be integers take part: TLA+ says nothing of `x + 1` or
 * `x <= y` when x is something else. Equations are solved first; what is left
 * goes through Fourier-Motzkin elimination, with constants rounded to integers.
 * This finds contradictions, not every one that integers have.
 *
 * A linear form is a list `[variable => coefficient]` with the constant at key 0:
 * ids of terms start at 1. A product of variables has a negative key.
 *
 * @phpstan-type Form array<int, int>
 */
final class Arithmetic
{
    private const int MAX_CONSTRAINTS = 300;
    private const int MAX_COEFFICIENT = 1 << 30;
    /** How many terms the product of two sums may have. */
    private const int MAX_PRODUCT = 40;
    /** How many products of two differences are looked at each time. */
    private const int MAX_MULTIPLIED = 4;

    /** @var array<int, int|false> dependencies of a class being integers, or false when that is not known */
    private array $integers = [];
    /** @var array<int, array{Form, int}> what a variable was found equal to */
    private array $solved = [];
    /** @var list<array{Form, int}> forms known to be at most zero */
    private array $constraints = [];
    /** @var array<string, int> the key of each product, by its sorted factors */
    private array $products = [];
    /** @var array<int, list<int>> the factors of each product */
    private array $factors = [];
    /** @var array<int, true> variables that are in some product */
    private array $isFactor = [];
    private readonly int $int;

    public function __construct(private readonly Branch $branch)
    {
        $this->int = Term::make('Int')->id;
    }

    /** Learns which terms are integers, which are equal, and which comparisons hold. */
    public function propagate(): void
    {
        $branch = $this->branch;
        foreach ($branch->byOperator['in'] ?? [] as $id) {
            $atom = $branch->terms[$id];
            if ($branch->rep[$atom->args[1]->id] === $branch->rep[$this->int] && !$branch->isTrue($id)) {
                $why = $this->explainInteger($atom->args[0]->id);
                if ($why !== null) {
                    $branch->merge($id, Term::true()->id, $why | $branch->explain($atom->args[1]->id, $this->int));
                }
            }
        }
        $this->collect();
        // Terms with the same form are equal.
        $forms = [];
        foreach ($this->getIntegerClasses() as $class) {
            $branch->tick();
            [$form, $why] = $this->reduce([$class => 1]);
            if (count($form) === 0 || (count($form) === 1 && isset($form[0]))) {
                $number = Term::number($form[0] ?? 0);
                $branch->add($number, $branch->generation[$class]);
                if ($branch->rep[$number->id] !== $branch->rep[$class]) {
                    $branch->merge($class, $number->id, $why);
                }
                continue;
            }
            ksort($form);
            $key = json_encode($form, JSON_THROW_ON_ERROR);
            if (isset($forms[$key])) {
                $branch->merge($class, $forms[$key][0], $why | $forms[$key][1]);
            } else {
                $forms[$key] = [$class, $why];
            }
        }
        foreach (['<=', '<'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                if ($branch->isTrue($id) || $branch->isFalse($id)) {
                    continue;
                }
                $form = $this->compare($branch->terms[$id]);
                if ($form !== null) {
                    [$form, $why] = $form;
                    if ($form === [] || (count($form) === 1 && isset($form[0]))) {
                        $branch->merge($id, ($form[0] ?? 0) <= 0 ? Term::true()->id : Term::false()->id, $why);
                    }
                }
            }
        }
        $this->refute($this->constraints);
    }

    /**
     * When nothing else is left to do: equalities that the comparisons imply,
     * and the two ways in which integers differ. Whether anything was learned.
     */
    public function finish(): bool
    {
        $branch = $this->branch;
        $this->collect();
        $found = false;
        foreach ($branch->byOperator['='] ?? [] as $id) {
            $atom = $branch->terms[$id];
            if (!$branch->isFalse($id) || isset($branch->instances["<{$id}"])) {
                continue;
            }
            $left = $this->explainInteger($atom->args[0]->id);
            $right = $left === null ? null : $this->explainInteger($atom->args[1]->id);
            if ($right === null) {
                continue;
            }
            $branch->instances["<{$id}"] = true;
            $why = $left | $right | $branch->explain($id, Term::false()->id);
            $branch->assert(Term::or([Term::make('<', $atom->args), Term::make('<', array_reverse($atom->args))]), $why, $branch->generation[$id]);
            $found = true;
        }
        if ($found) {
            return true;
        }
        // Integers used as arguments, which are equal when neither is smaller.
        $arguments = [];
        foreach (['app', 'in'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                $argument = $branch->terms[$id]->args[$operator === 'app' ? 1 : 0]->id;
                if ($this->explainInteger($argument) !== null) {
                    $arguments[$branch->rep[$argument]] = true;
                }
            }
        }
        $arguments = array_slice(array_keys($arguments), 0, 12);
        foreach ($arguments as $position => $left) {
            foreach (array_slice($arguments, $position + 1) as $right) {
                $why = $this->explainEqual($left, $right);
                if ($why !== null) {
                    $branch->merge($left, $right, $why);
                    $found = true;
                }
            }
        }
        return $found;
    }

    /**
     * When that was not enough either: multiplies what is known of the factors
     * of products. `a <= b` and `c <= d` give `(b - a) * (d - c) >= 0`, and two
     * products with a common factor are compared by the product of that and the
     * difference of the others. Whether anything was learned.
     */
    public function multiply(): bool
    {
        $branch = $this->branch;
        $products = [];
        foreach ($branch->byOperator['*'] ?? [] as $id) {
            $args = $branch->terms[$id]->args;
            if ($branch->generation[$id] < 2 && $args[0]->op !== 'num' && $args[1]->op !== 'num' && $this->explainInteger($args[0]->id) !== null && $this->explainInteger($args[1]->id) !== null) {
                $products[] = $args;
            }
        }
        if ($products === []) {
            return false;
        }
        $formulas = [];
        $squares = array_values(array_filter($products, static fn (array $factors) => $factors[0] === $factors[1]));
        foreach ($squares as $position => [$one]) {
            foreach (array_slice($squares, $position + 1) as [$two]) {
                // As in `a * a + b * b >= 2 * a * b`.
                foreach (['-', '+'] as $operator) {
                    $sum = Term::make($operator, [$one, $two]);
                    $formulas[] = self::sign(Term::make('*', [$sum, $sum]));
                }
            }
        }
        foreach ($products as $position => [$one, $two]) {
            foreach (array_slice($products, $position + 1) as [$three, $four]) {
                foreach ([[$one, $two, $three, $four], [$one, $two, $four, $three], [$two, $one, $three, $four], [$two, $one, $four, $three]] as [$common, $left, $same, $right]) {
                    if ($branch->rep[$common->id] === $branch->rep[$same->id] && $branch->rep[$left->id] !== $branch->rep[$right->id]) {
                        // Branch says what the sign of a product is.
                        $product = Term::make('*', [$common, Term::make('-', [$left, $right])]);
                        $formulas[] = self::sign($product);
                        break;
                    }
                }
            }
        }
        $known = [];
        foreach (['<=', '<'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                [$small, $large] = $branch->terms[$id]->args;
                if ($branch->isTrue($id) && $branch->generation[$id] < 3) {
                    $known[] = [$branch->terms[$id], $small, $large];
                } elseif ($branch->isFalse($id) && $branch->generation[$id] < 3) {
                    $known[] = [Term::not($branch->terms[$id]), $large, $small];
                }
            }
        }
        foreach ($products as [$one, $two]) {
            foreach ($known as [$first, $small, $large]) {
                if (!$this->isEither($one, $small, $large)) {
                    continue;
                }
                foreach ($known as [$second, $low, $high]) {
                    if ($this->isEither($two, $low, $high)) {
                        $product = Term::make('*', [Term::make('-', [$large, $small]), Term::make('-', [$high, $low])]);
                        $formulas[] = Term::or([Term::not($first), Term::not($second), self::areIntegers([$small, $large, $low, $high], false), Term::make('<=', [Term::number(0), $product])]);
                    }
                }
            }
        }
        $found = 0;
        foreach ($formulas as $formula) {
            $key = "*{$formula->id}";
            if (!isset($branch->instances[$key]) && $formula->op !== 'true') {
                $branch->instances[$key] = true;
                $branch->assert($formula, 0, 2);
                if (++$found === self::MAX_MULTIPLIED) {
                    break;
                }
            }
        }
        return $found > 0;
    }

    private function isEither(Term $term, Term $one, Term $two): bool
    {
        $class = $this->branch->rep[$term->id];
        return $class === $this->branch->rep[$one->id] || $class === $this->branch->rep[$two->id];
    }

    /** @param list<Term> $terms */
    private static function areIntegers(array $terms, bool $isTrue): Term
    {
        $atoms = array_map(static fn (Term $term) => $term->op === 'num' ? Term::true() : Term::make('in', [$term, Term::make('Int')]), $terms);
        return $isTrue ? Term::and($atoms) : Term::or(array_map(Term::not(...), $atoms));
    }

    /** What the signs of the factors say of a product of integers: its own sign, and that it is no closer to zero than they are. */
    public static function sign(Term $product): Term
    {
        [$left, $right] = $product->args;
        $zero = Term::number(0);
        $one = Term::number(1);
        $atMost = static fn (Term $small, Term $large): Term => Term::make('<=', [$small, $large]);
        $negate = static fn (Term $term): Term => Term::make('-', [$zero, $term]);
        $isZero = Term::equal($product, $zero);
        $cases = [
            Term::and([Term::equal($left, $zero), $isZero]),
            Term::and([$atMost($one, $left), $atMost($one, $right), $atMost($left, $product), $atMost($right, $product)]),
            Term::and([$atMost($left, Term::number(-1)), $atMost($right, Term::number(-1)), $atMost($negate($left), $product), $atMost($negate($right), $product)]),
        ];
        if ($left !== $right) {
            $cases[] = Term::and([Term::equal($right, $zero), $isZero]);
            $cases[] = Term::and([$atMost($one, $left), $atMost($right, Term::number(-1)), $atMost($product, $right), $atMost($product, $negate($left))]);
            $cases[] = Term::and([$atMost($left, Term::number(-1)), $atMost($one, $right), $atMost($product, $left), $atMost($product, $negate($right))]);
        }
        $says = Term::or([self::areIntegers([$left, $right], false), ...$cases]);
        // A square needs no case split to be known not to be negative.
        return $left !== $right ? $says : Term::and([Term::or([self::areIntegers([$left], false), $atMost($zero, $product)]), $says]);
    }

    /**
     * @param Form $left
     * @param Form $right
     * @return Form
     */
    private function product(array $left, array $right): array
    {
        $form = [];
        foreach ($left as $one => $coefficient) {
            foreach ($right as $two => $factor) {
                $factors = [...$this->factors[$one] ?? ($one === 0 ? [] : [$one]), ...$this->factors[$two] ?? ($two === 0 ? [] : [$two])];
                if (count($factors) < 2) {
                    $variable = $factors[0] ?? 0;
                } else {
                    sort($factors);
                    $key = implode(',', $factors);
                    $variable = $this->products[$key] ??= -1 - count($this->products);
                    $this->factors[$variable] = $factors;
                    $this->isFactor += array_fill_keys($factors, true);
                }
                $form = self::sum($form, [$variable => $coefficient * $factor], 1);
            }
        }
        return $form;
    }

    private function explainEqual(int $left, int $right): ?int
    {
        $why = 0;
        foreach ([[$left, $right], [$right, $left]] as [$small, $large]) {
            [$form, $reduced] = $this->reduce([$small => 1, $large => -1, 0 => 1]);
            if (count($form) === 1 && isset($form[0])) {
                return null;
            }
            try {
                $this->refute([...$this->constraints, [$form, $reduced]]);
                return null;
            } catch (Conflict $conflict) {
                $why |= $conflict->dependencies;
            }
        }
        return $why;
    }

    /** The dependencies of a term being an integer, or null when that is not known. */
    private function explainInteger(int $id): ?int
    {
        $branch = $this->branch;
        $class = $branch->rep[$id];
        if (!isset($this->integers[$class])) {
            $this->integers[$class] = false;
            $literal = $branch->literal[$class] ?? null;
            if ($literal !== null) {
                $this->integers[$class] = $branch->terms[$literal]->op === 'num' ? $branch->explain($class, $literal) : false;
            } else {
                $atom = $branch->find(Term::make('in', [$branch->terms[$class], Term::make('Int')]));
                if ($atom !== null && $branch->isTrue($atom)) {
                    $term = $branch->terms[$atom];
                    $this->integers[$class] = $branch->explain($atom, Term::true()->id) | $branch->explain($term->args[0]->id, $class) | $branch->explain($term->args[1]->id, $this->int);
                } else {
                    foreach ($branch->members[$class] as $member) {
                        $term = $branch->terms[$member];
                        if (!in_array($term->op, ['+', '-', '*', 'neg'], true)) {
                            continue;
                        }
                        $why = $branch->explain($member, $class);
                        foreach ($term->args as $arg) {
                            $part = $this->explainInteger($arg->id);
                            if ($part === null) {
                                continue 2;
                            }
                            $why |= $part;
                        }
                        $this->integers[$class] = $why;
                        break;
                    }
                }
            }
        }
        $why = $this->integers[$class];
        return $why === false ? null : $why | $branch->explain($id, $class);
    }

    /** @return list<int> */
    private function getIntegerClasses(): array
    {
        return array_keys(array_filter($this->integers, static fn (int|false $why) => $why !== false));
    }

    private function collect(): void
    {
        $branch = $this->branch;
        $this->solved = [];
        $this->constraints = [];
        $this->products = $this->factors = $this->isFactor = [];
        foreach ($branch->byOperator['num'] ?? [] as $id) {
            $this->equate([$branch->rep[$id] => 1, 0 => -(int) $branch->terms[$id]->name], $branch->explain($id, $branch->rep[$id]));
            $this->explainInteger($id);
        }
        foreach (['+', '-', '*', 'neg'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                $term = $branch->terms[$id];
                $why = $branch->explain($id, $branch->rep[$id]);
                $forms = [];
                foreach ($term->args as $arg) {
                    $integer = $this->explainInteger($arg->id);
                    if ($integer === null) {
                        continue 2;
                    }
                    [$forms[], $reduced] = $this->reduce([$branch->rep[$arg->id] => 1]);
                    $why |= $integer | $reduced | $branch->explain($arg->id, $branch->rep[$arg->id]);
                }
                $this->explainInteger($id);
                if ($operator === '*') {
                    $isConstant = array_map(static fn (array $form) => $form === [] || array_keys($form) === [0], $forms);
                    if (!$isConstant[0] && !$isConstant[1]) {
                        if (count($forms[0]) * count($forms[1]) > self::MAX_PRODUCT) {
                            continue;
                        }
                        $form = $this->product($forms[0], $forms[1]);
                    } else {
                        $form = $isConstant[0] ? self::scale($forms[1], $forms[0][0] ?? 0) : self::scale($forms[0], $forms[1][0] ?? 0);
                    }
                } elseif ($operator === 'neg') {
                    $form = self::scale($forms[0], -1);
                } else {
                    $form = self::sum($forms[0], $forms[1], $operator === '+' ? 1 : -1);
                }
                $this->equate(self::sum([$branch->rep[$id] => 1], $form, -1), $why);
            }
        }
        foreach (['<=', '<'] as $operator) {
            foreach ($branch->byOperator[$operator] ?? [] as $id) {
                $isTrue = $branch->isTrue($id);
                if (!$isTrue && !$branch->isFalse($id)) {
                    continue;
                }
                $form = $this->compare($branch->terms[$id]);
                if ($form === null) {
                    continue;
                }
                [$form, $why] = $form;
                $why |= $branch->explain($id, $isTrue ? Term::true()->id : Term::false()->id);
                // Not `form <= 0` is `form >= 1`.
                $this->constraints[] = [$isTrue ? $form : self::sum([0 => 1], $form, -1), $why];
            }
        }
        // Equations found after a constraint was reduced.
        foreach ($this->constraints as $index => [$form, $why]) {
            [$form, $more] = $this->reduce($form);
            $this->constraints[$index] = [$form, $why | $more];
        }
    }

    /** The form that is at most zero when a comparison holds. @return array{Form, int}|null */
    private function compare(Term $atom): ?array
    {
        [$left, $right] = [$atom->args[0]->id, $atom->args[1]->id];
        $one = $this->explainInteger($left);
        $two = $one === null ? null : $this->explainInteger($right);
        if ($two === null) {
            return null;
        }
        $branch = $this->branch;
        $form = self::sum([$branch->rep[$left] => 1], [$branch->rep[$right] => 1], -1);
        if ($atom->op === '<') {
            $form = self::sum($form, [0 => 1], 1);
        }
        [$form, $why] = $this->reduce($form);
        return [$form, $why | $one | $two | $branch->explain($left, $branch->rep[$left]) | $branch->explain($right, $branch->rep[$right])];
    }

    /**
     * Uses that a form is zero.
     *
     * @param Form $form
     */
    private function equate(array $form, int $why): void
    {
        [$form, $reduced] = $this->reduce($form);
        $why |= $reduced;
        $constant = $form[0] ?? 0;
        unset($form[0]);
        if ($form === []) {
            if ($constant !== 0) {
                throw new Conflict($why);
            }
            return;
        }
        $divisor = 0;
        foreach ($form as $coefficient) {
            $divisor = self::gcd($divisor, $coefficient);
        }
        if ($constant % $divisor !== 0) {
            throw new Conflict($why);
        }
        $variable = null;
        foreach ($form as $candidate => $coefficient) {
            $form[$candidate] = $coefficient = intdiv($coefficient, $divisor);
            // A product keeps its factors as they are, so those must not be replaced.
            if (abs($coefficient) === 1 && !isset($this->isFactor[$candidate])) {
                $variable = $candidate;
            }
        }
        if ($constant !== 0) {
            $form[0] = intdiv($constant, $divisor);
        }
        if ($variable === null) {
            $this->constraints[] = [$form, $why];
            $this->constraints[] = [self::scale($form, -1), $why];
            return;
        }
        $value = self::scale($form, -$form[$variable]);
        unset($value[$variable]);
        foreach ($this->solved as $other => [$known, $reason]) {
            if (isset($known[$variable])) {
                $coefficient = $known[$variable];
                unset($known[$variable]);
                $this->solved[$other] = [self::sum($known, $value, $coefficient), $reason | $why];
            }
        }
        $this->solved[$variable] = [$value, $why];
    }

    /**
     * A form in terms of the variables that are not solved, and the
     * dependencies of the equations used.
     *
     * @param Form $form
     * @return array{Form, int}
     */
    private function reduce(array $form): array
    {
        $why = 0;
        foreach ($form as $variable => $coefficient) {
            if ($variable !== 0 && isset($this->solved[$variable])) {
                unset($form[$variable]);
                $form = self::sum($form, $this->solved[$variable][0], $coefficient);
                $why |= $this->solved[$variable][1];
            }
        }
        return [$form, $why];
    }

    /**
     * @param Form $left
     * @param Form $right
     * @return Form
     */
    private static function sum(array $left, array $right, int $factor): array
    {
        foreach ($right as $variable => $coefficient) {
            $value = ($left[$variable] ?? 0) + $coefficient * $factor;
            if (!is_int($value) || abs($value) > self::MAX_COEFFICIENT) {
                throw new Unproved(false);
            }
            if ($value === 0) {
                unset($left[$variable]);
            } else {
                $left[$variable] = $value;
            }
        }
        return $left;
    }

    /**
     * @param Form $form
     * @return Form
     */
    private static function scale(array $form, int $factor): array
    {
        return self::sum([], $form, $factor);
    }

    private static function gcd(int $left, int $right): int
    {
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }
        return abs($left);
    }

    /**
     * Throws a conflict when some forms cannot all be at most zero.
     *
     * @param list<array{Form, int}> $constraints
     */
    private function refute(array $constraints): void
    {
        $system = [];
        foreach ($constraints as [$form, $why]) {
            self::include($system, $form, $why);
        }
        foreach ($system as [$form, $why]) {
            // Two that contradict each other, which elimination may give up before it finds.
            $opposite = self::scale($form, -1);
            $constant = $opposite[0] ?? 0;
            unset($opposite[0]);
            $other = $system[json_encode($opposite, JSON_THROW_ON_ERROR)] ?? null;
            if ($other !== null && ($other[0][0] ?? 0) > $constant) {
                throw new Conflict($why | $other[1]);
            }
        }
        while ($system !== []) {
            // Eliminate the variable that makes the fewest new forms.
            $counts = [];
            foreach ($system as [$form]) {
                foreach ($form as $variable => $coefficient) {
                    if ($variable !== 0) {
                        $counts[$variable][$coefficient > 0 ? 1 : 0] = ($counts[$variable][$coefficient > 0 ? 1 : 0] ?? 0) + 1;
                    }
                }
            }
            $best = null;
            $bestCost = INF;
            foreach ($counts as $variable => $sides) {
                $cost = ($sides[0] ?? 0) * ($sides[1] ?? 0) - ($sides[0] ?? 0) - ($sides[1] ?? 0);
                if ($cost < $bestCost) {
                    $best = $variable;
                    $bestCost = $cost;
                }
            }
            $rest = [];
            $above = [];
            $below = [];
            foreach ($system as $key => [$form, $why]) {
                $coefficient = $form[$best] ?? 0;
                if ($coefficient === 0) {
                    $rest[$key] = [$form, $why];
                } elseif ($coefficient > 0) {
                    $above[] = [$form, $why];
                } else {
                    $below[] = [$form, $why];
                }
            }
            if (count($rest) + count($above) * count($below) > self::MAX_CONSTRAINTS) {
                return;
            }
            foreach ($above as [$upper, $why]) {
                $this->branch->tick();
                foreach ($below as [$lower, $other]) {
                    $common = self::gcd($upper[$best], $lower[$best]);
                    $form = self::sum(self::scale($upper, intdiv(-$lower[$best], $common)), $lower, intdiv($upper[$best], $common));
                    self::include($rest, $form, $why | $other);
                }
            }
            $system = $rest;
        }
    }

    /**
     * @param array<string, array{Form, int}> $system the tightest form for each direction
     * @param Form $form
     */
    private static function include(array &$system, array $form, int $why): void
    {
        $constant = $form[0] ?? 0;
        unset($form[0]);
        if ($form === []) {
            if ($constant > 0) {
                throw new Conflict($why);
            }
            return;
        }
        $divisor = 0;
        foreach ($form as $coefficient) {
            $divisor = self::gcd($divisor, $coefficient);
        }
        if ($divisor > 1) {
            foreach ($form as $variable => $coefficient) {
                $form[$variable] = intdiv($coefficient, $divisor);
            }
            // form + c/d <= 0 over the integers is form + ceil(c/d) <= 0.
            $constant = (int) ceil($constant / $divisor);
        }
        ksort($form);
        $key = json_encode($form, JSON_THROW_ON_ERROR);
        if (!isset($system[$key]) || ($system[$key][0][0] ?? 0) < $constant) {
            if ($constant !== 0) {
                $form[0] = $constant;
            }
            $system[$key] = [$form, $why];
        }
    }
}
