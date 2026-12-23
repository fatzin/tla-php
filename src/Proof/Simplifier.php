<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * Rewrites terms to equal ones that are easier to reason about: membership in
 * a set that is written out becomes a formula, parts of written-out tuples,
 * records and functions are taken, and quantifiers over a known value go away.
 *
 * Adds to the kinds of Term: `isfun(f)`, whether f is a function.
 */
final class Simplifier
{
    /** Sets that stay in the formula `x \in S`. */
    private const array KEPT = ['subset' => 1, 'funset' => 1, 'product' => 1, 'opr0Seq' => 1, 'recordset' => 1];
    /** Intervals up to this size are a list of numbers. */
    private const int MAX_INTERVAL = 12;

    /** @var array<int, Term> */
    private array $done = [];
    /** How many binders are open around the term being rewritten. */
    private int $depth = 0;

    /** The free constant that stands for the variable of a binder while its body is rewritten. */
    private function openHole(): Term
    {
        return Term::make('cst', [], '%' . ++$this->depth);
    }

    public function simplify(Term $term): Term
    {
        if (isset($this->done[$term->id])) {
            return $this->done[$term->id];
        }
        if ($term->args === [] && $term->op !== 'Nat') {
            return $this->done[$term->id] = $term;
        }
        if ($term->binds !== 0) {
            $result = $this->simplifyBinder($term);
        } else {
            $result = $this->rewrite($term->with(array_map($this->simplify(...), $term->args)));
        }
        $this->done[$result->id] = $result;
        return $this->done[$term->id] = $result;
    }

    private function simplifyBinder(Term $term): Term
    {
        $args = array_map($this->simplify(...), array_slice($term->args, 0, -1));
        $hole = $this->openHole();
        $body = $this->simplify($term->open($hole));
        $result = match ($term->op) {
            'forall' => $this->forall($hole, $body),
            'exists' => Term::not($this->forall($hole, Term::not($body))),
            default => $this->rewrite(Term::bind($term->op, $hole, $body, $args)),
        };
        $this->depth--;
        return $result;
    }

    /** The parts of a formula of which one holds. @return list<Term> */
    public static function disjuncts(Term $term): array
    {
        if ($term->op === 'or') {
            return array_merge(...array_map(self::disjuncts(...), $term->args));
        }
        if ($term->op === 'not' && $term->args[0]->op === 'and') {
            return array_merge(...array_map(static fn (Term $part) => self::disjuncts(Term::not($part)), $term->args[0]->args));
        }
        if ($term->op === 'not' && $term->args[0]->op === 'not') {
            return self::disjuncts($term->args[0]->args[0]);
        }
        return [$term];
    }

    /** Whether a bound variable may be replaced by a value, which could change with time. */
    public static function canReplace(Term $body, Term $value): bool
    {
        return $value->level === 0 || !$body->isModal;
    }

    private static function mentions(Term $term, Term $part): bool
    {
        if ($term === $part) {
            return true;
        }
        foreach ($term->args as $arg) {
            if (self::mentions($arg, $part)) {
                return true;
            }
        }
        return false;
    }

    /** `\A hole : body`, where the body is simplified. */
    private function forall(Term $hole, Term $body): Term
    {
        if (!self::mentions($body, $hole)) {
            return $body;
        }
        $parts = $body->op === 'and' ? $body->args : ($body->op === 'not' && $body->args[0]->op === 'or' ? array_map(Term::not(...), $body->args[0]->args) : []);
        if ($parts !== []) {
            return Term::and(array_map(fn (Term $part) => $this->forall($hole, $part), $parts));
        }
        $disjuncts = self::disjuncts($body);
        $fixed = [];
        $varying = [];
        foreach ($disjuncts as $disjunct) {
            if (self::mentions($disjunct, $hole)) {
                $varying[] = $disjunct;
            } else {
                $fixed[] = $disjunct;
            }
        }
        if ($fixed !== []) {
            return Term::or([...$fixed, $this->forall($hole, Term::or($varying))]);
        }
        foreach ($disjuncts as $index => $disjunct) {
            if ($disjunct->op !== 'not') {
                continue;
            }
            $inner = $disjunct->args[0];
            $value = $this->valueOf($hole, $inner);
            if ($value !== null && self::canReplace($body, $value)) {
                return $this->simplify($body->replace([$hole->id => $value]));
            }
            if ($inner->op === 'or') {
                $values = array_map(fn (Term $choice) => $this->valueOf($hole, $choice), $inner->args);
                $rest = $disjuncts;
                unset($rest[$index]);
                $rest = Term::or(array_values($rest));
                if (!in_array(null, $values, true) && ($rest->level < 2 || !$rest->isModal)) {
                    return $this->simplify(Term::and(array_map(static fn (Term $value) => $rest->replace([$hole->id => $value]), $values)));
                }
            }
            if ($inner->op === 'or' && array_filter($values) !== []) {
                // `\A x : x \in S \/ x = a => Q` is `(\A x \in S : Q) /\ Q(a)`.
                $fixed = array_values(array_filter($values, static fn (?Term $value) => $value !== null && self::canReplace($body, $value)));
                $open = array_values(array_filter($inner->args, static fn (int $position) => $values[$position] === null || !self::canReplace($body, $values[$position]), ARRAY_FILTER_USE_KEY));
                if ($fixed !== [] && $open !== []) {
                    return Term::and([$this->forall($hole, Term::or([Term::not(Term::or($open)), $rest])), ...array_map(fn (Term $value) => $this->simplify($rest->replace([$hole->id => $value])), $fixed)]);
                }
            }
            if ($inner->op === 'or' && $this->fixesInEach($hole, $inner)) {
                // `\A x : A \/ B => Q` is `(\A x : A => Q) /\ (\A x : B => Q)`, useful when A and B give x.
                $rest = $disjuncts;
                unset($rest[$index]);
                return Term::and(array_map(fn (Term $choice) => $this->forall($hole, Term::or([Term::not($choice), ...$rest])), $inner->args));
            }
            // `\A x : (\E y : P) => Q` is `\A y : \A x : P => Q`, useful when P gives x.
            $isExists = $inner->op === 'not' && $inner->args[0]->op === 'forall';
            if ($isExists || $inner->op === 'exists') {
                $quantified = $isExists ? $inner->args[0] : $inner;
                $variable = $this->openHole();
                $part = $quantified->open($variable);
                $guards = array_map(Term::not(...), self::disjuncts($isExists ? $part : Term::not($part)));
                foreach ($guards as $guard) {
                    if ($this->valueOf($hole, $guard) !== null) {
                        $rest = $disjuncts;
                        unset($rest[$index]);
                        $moved = $this->forall($hole, $this->simplify(Term::or([Term::not(Term::and($guards)), ...$rest])));
                        $moved = $this->forall($variable, $moved);
                        $this->depth--;
                        return $moved;
                    }
                }
                $this->depth--;
            }
        }
        return Term::bind('forall', $hole, $body);
    }

    /** Whether each part of a disjunction says what a variable is. */
    private function fixesInEach(Term $hole, Term $disjunction): bool
    {
        foreach ($disjunction->args as $choice) {
            $isFixed = false;
            foreach (self::disjuncts(Term::not($choice)) as $part) {
                $isFixed = $isFixed || ($part->op === 'not' && $this->valueOf($hole, $part->args[0]) !== null);
            }
            if (!$isFixed) {
                return false;
            }
        }
        return true;
    }

    /** The term that an equation says a variable is. */
    private function valueOf(Term $hole, Term $equation): ?Term
    {
        if ($equation->op !== '=') {
            return null;
        }
        [$left, $right] = $equation->args;
        return match (true) {
            $left === $hole && !self::mentions($right, $hole) => $right,
            $right === $hole && !self::mentions($left, $hole) => $left,
            default => null,
        };
    }

    /** One step at the top of a term whose arguments are simplified. */
    private function rewrite(Term $term): Term
    {
        $args = $term->args;
        switch ($term->op) {
            case 'in':
                if (isset(self::KEPT[$args[1]->op . ($args[1]->op === 'opr' ? $args[1]->name : '')]) && !in_array($args[0]->op, ['tuple', 'record', 'fun', 'enum'], true)) {
                    // Theorems are often about such a membership as it is; Branch uses its meaning when it is known.
                    return $term;
                }
                $expanded = $this->expand($args[0], $args[1]);
                return $expanded === null ? $term : $this->simplify($expanded);
            case '=':
                return $this->equal($args[0], $args[1]);
            case 'ite':
                // IF whose value is used as a formula.
                return $term->isFormula()
                    && !($args[1]->op === 'true' && $args[2]->op === 'false')
                    ? Term::and([Term::or([Term::not($args[0]), $args[1]]), Term::or([$args[0], $args[2]])])
                    : $term;
            case 'and':
            case 'or':
            case 'not':
            case 'iff':
                $formulas = array_map(self::formula(...), $args);
                return $formulas === $args ? $term : $term->with($formulas);
            case 'app':
                return $this->apply($args[0], $args[1]);
            case 'domain':
                return $this->domain($args[0]) ?? $term;
            case 'isfun':
                return in_array($args[0]->op, ['fun', 'except', 'tuple', 'record'], true) ? Term::true() : $term;
            case '<=':
            case '<':
                if ($args[0] === $args[1] && $term->op === '<' && $args[0]->op === 'num') {
                    return Term::false();
                }
                if ($args[0]->op === 'num' && $args[1]->op === 'num') {
                    $compared = (int) $args[0]->name <=> (int) $args[1]->name;
                    return $compared < 0 || ($term->op === '<=' && $compared === 0) ? Term::true() : Term::false();
                }
                return $term;
            case '+':
            case '-':
            case '*':
                if ($args[0]->op === 'num' && $args[1]->op === 'num') {
                    [$left, $right] = [(int) $args[0]->name, (int) $args[1]->name];
                    $value = match ($term->op) {
                        '+' => $left + $right,
                        '-' => $left - $right,
                        '*' => $left * $right,
                    };
                    return is_int($value) ? Term::number($value) : $term;
                }
                return $term;
            case 'neg':
                return $args[0]->op === 'num' ? Term::number(-(int) $args[0]->name) : $term;
            case 'opr':
                return $this->sequence($term) ?? $term;
            case 'cup':
                return $args[0] === $args[1] || self::isEmpty($args[1]) ? $args[0] : (self::isEmpty($args[0]) ? $args[1] : $term);
            case 'cap':
                return $args[0] === $args[1] || self::isEmpty($args[0]) ? $args[0] : (self::isEmpty($args[1]) ? $args[1] : $term);
            case 'setminus':
                if ($args[0]->op === 'enum' && $args[1]->op === 'enum') {
                    $left = array_values(array_filter($args[0]->args, static fn (Term $member) => !in_array($member, $args[1]->args, true)));
                    return $left === [] ? Term::make('enum') : ($left === $args[0]->args ? $term : Term::make('setminus', [Term::make('enum', $left), $args[1]]));
                }
                return $args[0] === $args[1] ? Term::make('enum') : (self::isEmpty($args[0]) || self::isEmpty($args[1]) ? $args[0] : $term);
        }
        return $term;
    }

    private static function isEmpty(Term $set): bool
    {
        return $set->op === 'enum' && $set->args === [];
    }

    /** A truth value written as a term, used as a formula. */
    private static function formula(Term $term): Term
    {
        return $term->op === 'ite' && $term->args[1]->op === 'true' && $term->args[2]->op === 'false' ? $term->args[0] : $term;
    }

    private function equal(Term $left, Term $right): Term
    {
        if ($left->op === $right->op && ($left->op === 'tuple' || $left->op === 'record')) {
            if (count($left->args) !== count($right->args) || $left->name !== $right->name) {
                return Term::false();
            }
            $parts = [];
            foreach ($left->args as $index => $arg) {
                $parts[] = $this->equal($arg, $right->args[$index]);
            }
            return Term::and($parts);
        }
        $leftFormula = self::formula($left);
        $rightFormula = self::formula($right);
        if ($leftFormula->isFormula() && $rightFormula->isFormula()) {
            return Term::iff($leftFormula, $rightFormula);
        }
        return Term::equal($left, $right);
    }

    private function apply(Term $function, Term $argument): Term
    {
        if ($function->op === 'tuple' && $argument->op === 'num') {
            return $function->args[(int) $argument->name - 1] ?? Term::apply($function, $argument);
        }
        if ($function->op === 'record' && $argument->op === 'str') {
            $index = array_search($argument->name, explode(',', $function->name), true);
            if ($index !== false && $function->args !== []) {
                return $function->args[$index];
            }
        }
        return Term::apply($function, $argument);
    }

    private function domain(Term $function): ?Term
    {
        return match ($function->op) {
            'fun' => $function->args[0],
            'except' => $this->simplify(Term::make('domain', [$function->args[0]])),
            'tuple' => Term::make('range', [Term::number(1), Term::number(count($function->args))]),
            'record' => Term::make('enum', array_map(static fn (string $field) => Term::make('str', [], $field), explode(',', $function->name))),
            default => null,
        };
    }

    /** What operators of Sequences give for written-out arguments. */
    private function sequence(Term $term): ?Term
    {
        $args = $term->args;
        switch ($term->name) {
            case '0Head':
                return $this->apply($args[0], Term::number(1));
            case '0Append':
                return $args[0]->op === 'tuple' ? Term::make('tuple', [...$args[0]->args, $args[1]]) : null;
            case '0\o':
                return $args[0]->op === 'tuple' && $args[1]->op === 'tuple' ? Term::make('tuple', [...$args[0]->args, ...$args[1]->args]) : null;
            case '0Tail':
                return $args[0]->op === 'tuple' && $args[0]->args !== [] ? Term::make('tuple', array_slice($args[0]->args, 1)) : null;
        }
        return null;
    }

    /** What it means to be in a set written out, or null when the set says nothing. */
    public function expand(Term $element, Term $set): ?Term
    {
        $in = static fn (Term $x, Term $s): Term => Term::make('in', [$x, $s]);
        $args = $set->args;
        $some = Term::make('cst', [], '%some');
        switch ($set->op) {
            case 'Nat':
                return Term::and([$in($element, Term::make('Int')), Term::make('<=', [Term::number(0), $element])]);
            case 'Int':
                return $element->op === 'num' ? Term::true() : null;
            case 'STRING':
                return $element->op === 'str' ? Term::true() : null;
            case 'BOOLEAN':
                return $element->isLiteral() && $element->isFormula() || self::formula($element) !== $element
                    ? Term::true()
                    : Term::or([Term::equal($element, Term::true()), Term::equal($element, Term::false())]);
            case 'enum':
                return Term::or(array_map(static fn (Term $member) => Term::equal($element, $member), $args));
            case 'cup':
                return Term::or([$in($element, $args[0]), $in($element, $args[1])]);
            case 'cap':
                return Term::and([$in($element, $args[0]), $in($element, $args[1])]);
            case 'setminus':
                return Term::and([$in($element, $args[0]), Term::not($in($element, $args[1]))]);
            case 'filter':
                return self::canReplace($set, $element) ? Term::and([$in($element, $args[0]), self::formula($set->open($element))]) : null;
            case 'map':
                return Term::bind('exists', $some, Term::and([$in($some, $args[0]), Term::equal($element, $set->open($some))]));
            case 'subset':
                return Term::bind('forall', $some, Term::implies($in($some, $element), $in($some, $args[0])));
            case 'union':
                return Term::bind('exists', $some, Term::and([$in($some, $args[0]), $in($element, $some)]));
            case 'range':
                if ($args[0]->op === 'num' && $args[1]->op === 'num' && (int) $args[1]->name - (int) $args[0]->name < self::MAX_INTERVAL) {
                    $values = (int) $args[1]->name < (int) $args[0]->name ? [] : range((int) $args[0]->name, (int) $args[1]->name);
                    return Term::or(array_map(static fn (int $value) => Term::equal($element, Term::number($value)), $values));
                }
                return Term::and([$in($element, Term::make('Int')), Term::make('<=', [$args[0], $element]), Term::make('<=', [$element, $args[1]])]);
            case 'funset':
                if ($element->op === 'fun') {
                    return self::canReplace($element, $some) ? Term::and([
                        Term::equal($element->args[0], $args[0]),
                        Term::bind('forall', $some, Term::implies($in($some, $element->args[0]), $in($element->open($some), $args[1]))),
                    ]) : null;
                }
                return Term::and([
                    Term::make('isfun', [$element]),
                    Term::equal(Term::make('domain', [$element]), $args[0]),
                    Term::bind('forall', $some, Term::implies($in($some, $args[0]), $in(Term::apply($element, $some), $args[1]))),
                ]);
            case 'product':
                $parts = array_map(static fn (int $index) => Term::apply($element, Term::number($index + 1)), array_keys($args));
                return Term::and([Term::equal($element, Term::make('tuple', $parts)), ...array_map($in, $parts, $args)]);
            case 'recordset':
                $parts = array_map(static fn (string $field) => Term::apply($element, Term::make('str', [], $field)), explode(',', $set->name));
                return Term::and([Term::equal($element, Term::make('record', $parts, $set->name)), ...array_map($in, $parts, $args)]);
            case 'opr':
                if ($set->name !== '0Seq') {
                    return null;
                }
                $length = Term::make('opr', [$element], '0Len');
                return Term::and([
                    Term::make('isfun', [$element]),
                    $in($length, Term::make('Nat')),
                    Term::equal(Term::make('domain', [$element]), Term::make('range', [Term::number(1), $length])),
                    Term::bind('forall', $some, Term::implies($in($some, Term::make('range', [Term::number(1), $length])), $in(Term::apply($element, $some), $args[0]))),
                ]);
        }
        return null;
    }
}
