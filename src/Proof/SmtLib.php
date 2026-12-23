<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * Writes an obligation in SMT-LIB 2, for a solver that is not part of TLA-PHP.
 * When the solver answers `unsat`, the facts imply the goal.
 *
 * TLA+ has no types, so every value is of one sort, `U`, with the integers put
 * in it by `int`. What sets, functions and numbers mean is said by axioms, only
 * for the operators in use; any other operator is a symbol about which nothing
 * is said, so leaving one out can lose a proof but not make a false one.
 */
final class SmtLib
{
    /** @var array<string, string> declarations by symbol */
    private array $declarations = [];
    /** @var array<string, string> axioms by what they are about */
    private array $axioms = [];
    /** @var array<int, string> symbols of terms with a binder or of modal terms, by id */
    private array $symbols = [];
    /** @var array<string, string> */
    private array $names = [];

    /** @param list<Term> $facts */
    public static function write(array $facts, Term $goal): string
    {
        $writer = new self();
        $formulas = array_map(static fn (Term $formula) => $writer->formula($formula), [...$facts, Term::not($goal)]);
        return implode("\n", [
            '(set-logic ALL)',
            '(declare-sort U 0)',
            '(declare-fun int (Int) U)',
            '(declare-fun val (U) Int)',
            '(declare-fun in (U U) Bool)',
            '(declare-const Int! U)',
            '(declare-const true! U)',
            '(declare-const false! U)',
            '(assert (distinct true! false!))',
            '(assert (forall ((n Int)) (! (= (val (int n)) n) :pattern ((int n)))))',
            '(assert (forall ((x U)) (! (= (in x Int!) (= x (int (val x)))) :pattern ((in x Int!)))))',
            '(assert (forall ((n Int)) (! (in (int n) Int!) :pattern ((int n)))))',
            // Sets with the same elements are equal.
            '(assert (forall ((s U) (t U)) (=> (forall ((x U)) (= (in x s) (in x t))) (= s t))))',
            ...array_values($writer->declarations),
            ...array_values($writer->axioms),
            ...array_map(static fn (string $formula) => "(assert {$formula})", $formulas),
            '(check-sat)',
        ]) . "\n";
    }

    private function formula(Term $term): string
    {
        $args = $term->args;
        switch ($term->op) {
            case 'true':
            case 'false':
                return $term->op;
            case 'not':
                return "(not {$this->formula($args[0])})";
            case 'and':
            case 'or':
                return $args === [] ? ($term->op === 'and' ? 'true' : 'false') : "({$term->op} " . implode(' ', array_map($this->formula(...), $args)) . ')';
            case 'iff':
                return "(= {$this->formula($args[0])} {$this->formula($args[1])})";
            case 'ite':
                if ($term->isFormula()) {
                    return "(ite {$this->formula($args[0])} {$this->formula($args[1])} {$this->formula($args[2])})";
                }
                break;
            case '=':
                return "(= {$this->value($args[0])} {$this->value($args[1])})";
            case 'in':
                return "(in {$this->value($args[0])} {$this->value($args[1])})";
            case '<=':
            case '<':
                // What it says of anything but integers is not known.
                [$left, $right] = array_map($this->value(...), $args);
                $symbol = $this->declare($term->op === '<=' ? 'atmost' : 'less', 2, 'Bool');
                $this->axioms[$symbol] ??= "(assert (forall ((m Int) (n Int)) (! (= ({$symbol} (int m) (int n)) ({$term->op} m n)) :pattern (({$symbol} (int m) (int n))))))";
                return "({$symbol} {$left} {$right})";
            case 'forall':
            case 'exists':
                return "({$term->op} ((b{$term->binds} U)) {$this->formula($args[0])})";
            case 'isfun':
                return "({$this->declare('isfun', 1, 'Bool')} {$this->value($args[0])})";
        }
        if (in_array($term->op, ['enabled', 'always', 'eventually', 'leadsto', 'wf', 'sf'], true)) {
            return "(= {$this->opaque($term)} true!)";
        }
        return "(= {$this->value($term)} true!)";
    }

    private function value(Term $term): string
    {
        $args = $term->args;
        switch ($term->op) {
            case 'true':
            case 'false':
                return "{$term->op}!";
            case 'bound':
                return "b{$term->name}";
            case 'num':
                return '(int ' . ($term->name[0] === '-' ? '(- ' . substr($term->name, 1) . ')' : $term->name) . ')';
            case 'str':
                return $this->literal($term->name);
            case 'cst':
            case 'var':
                return $this->declare("{$term->op} {$term->name}", 0);
            case 'Int':
                return 'Int!';
            case 'ite':
                return "(ite {$this->formula($args[0])} {$this->value($args[1])} {$this->value($args[2])})";
            case 'app':
                return "({$this->declare('app', 2)} {$this->value($args[0])} {$this->value($args[1])})";
            case 'domain':
                return "({$this->declare('domain', 1)} {$this->value($args[0])})";
            case '+':
            case '-':
            case '*':
                $symbol = $this->declare("arithmetic {$term->op}", 2);
                $this->axioms[$symbol] ??= "(assert (forall ((m Int) (n Int)) (! (= ({$symbol} (int m) (int n)) (int ({$term->op} m n))) :pattern (({$symbol} (int m) (int n))))))";
                return "({$symbol} {$this->value($args[0])} {$this->value($args[1])})";
            case 'neg':
                $symbol = $this->declare('arithmetic neg', 1);
                $this->axioms[$symbol] ??= "(assert (forall ((n Int)) (! (= ({$symbol} (int n)) (int (- n))) :pattern (({$symbol} (int n))))))";
                return "({$symbol} {$this->value($args[0])})";
            case 'div':
            case 'mod':
                // The same as in TLA+ for a divisor above zero.
                $symbol = $this->declare("arithmetic {$term->op}", 2);
                $this->axioms[$symbol] ??= "(assert (forall ((m Int) (n Int)) (! (=> (< 0 n) (= ({$symbol} (int m) (int n)) (int ({$term->op} m n)))) :pattern (({$symbol} (int m) (int n))))))";
                return "({$symbol} {$this->value($args[0])} {$this->value($args[1])})";
        }
        if ($term->isFormula()) {
            return "(ite {$this->formula($term)} true! false!)";
        }
        if ($term->isModal && ($term->op !== 'opr' || $term->name[0] >= '2')) {
            return $this->opaque($term);
        }
        if ($term->binds !== 0) {
            return $this->binder($term);
        }
        if ($term->op === 'opr' && array_filter($args, static fn (Term $arg) => $arg->isModal) !== []) {
            return $this->opaque($term);
        }
        $symbol = $this->declare(implode(' ', [$term->op, $term->name, count($args)]), count($args));
        $this->define($symbol, $term);
        return $args === [] ? $symbol : "({$symbol} " . implode(' ', array_map($this->value(...), $args)) . ')';
    }

    /** Says what is in a set, or what a function is, in terms of its parts. */
    private function define(string $symbol, Term $term): void
    {
        if (isset($this->axioms[$symbol])) {
            return;
        }
        $this->axioms[$symbol] = '';
        $parts = array_map(static fn (int $index) => Term::make('cst', [], "%{$index}"), array_keys($term->args));
        $variables = array_map(fn (Term $part) => $this->value($part), $parts);
        $this->axioms[$symbol] = $this->describe($term->with($parts), $variables, $variables === [] ? $symbol : "({$symbol} " . implode(' ', $variables) . ')');
    }

    /**
     * @param list<string> $variables what the axiom is about, beside the element
     * @param string $shown the term, written
     */
    private function describe(Term $term, array $variables, string $shown): string
    {
        $bounds = implode(' ', array_map(static fn (string $variable) => "({$variable} U)", $variables));
        if (in_array($term->op, ['tuple', 'record', 'fun', 'except'], true)) {
            $app = $this->declare('app', 2);
            $says = ["({$this->declare('isfun', 1, 'Bool')} {$shown})"];
            $domain = "({$this->declare('domain', 1)} {$shown})";
            switch ($term->op) {
                case 'tuple':
                    $says[] = "(= {$domain} {$this->value(Term::make('range', [Term::number(1), Term::number(count($term->args))]))})";
                    foreach ($term->args as $index => $arg) {
                        $says[] = "(= ({$app} {$shown} (int " . ($index + 1) . ")) {$this->value($arg)})";
                    }
                    break;
                case 'record':
                    $fields = explode(',', $term->name);
                    $says[] = "(= {$domain} {$this->value(Term::make('enum', array_map(static fn (string $field) => Term::make('str', [], $field), $fields)))})";
                    foreach ($fields as $index => $field) {
                        $says[] = "(= ({$app} {$shown} {$this->literal($field)}) {$this->value($term->args[$index])})";
                    }
                    break;
                case 'fun':
                    $set = $this->value($term->args[0]);
                    $says[] = "(= {$domain} {$set})";
                    $says[] = "(forall ((b{$term->binds} U)) (! (=> (in b{$term->binds} {$set}) (= ({$app} {$shown} b{$term->binds}) {$this->value($term->args[1])})) :pattern (({$app} {$shown} b{$term->binds}))))";
                    break;
                case 'except':
                    [$old, $index, $value] = array_map($this->value(...), $term->args);
                    $says[] = "(= {$domain} ({$this->declare('domain', 1)} {$old}))";
                    $says[] = "(forall ((e U)) (! (=> (in e {$domain}) (= ({$app} {$shown} e) (ite (= e {$index}) {$value} ({$app} {$old} e)))) :pattern (({$app} {$shown} e))))";
                    break;
            }
            $body = '(and ' . implode(' ', $says) . ')';
            return $variables === [] ? "(assert {$body})" : "(assert (forall ({$bounds}) (! {$body} :pattern ({$shown}))))";
        }
        $element = Term::make('cst', [], '%e');
        $meaning = (new Simplifier())->expand($element, $term);
        if ($meaning === null) {
            return '';
        }
        $name = $this->value($element);
        return "(assert (forall ({$bounds} ({$name} U)) (! (= (in {$name} {$shown}) {$this->formula($meaning)}) :pattern ((in {$name} {$shown})))))";
    }

    /** A term with a binder is a symbol applied to the bound variables around it. */
    private function binder(Term $term): string
    {
        $free = array_keys($term->getFree());
        sort($free);
        $variables = array_map(static fn (int $number) => "b{$number}", $free);
        $shown = $this->symbols[$term->id] ?? null;
        if ($shown === null) {
            $symbol = $this->declare("term {$term->id}", count($free));
            $shown = $this->symbols[$term->id] = $free === [] ? $symbol : "({$symbol} " . implode(' ', $variables) . ')';
            $this->axioms[$symbol] = '';
            if ($term->op === 'choose') {
                // It has the property when anything does.
                $bounds = implode(' ', array_map(static fn (string $variable) => "({$variable} U)", $variables));
                $body = "(=> (exists ((b{$term->binds} U)) {$this->formula($term->args[0])}) (let ((b{$term->binds} {$shown})) {$this->formula($term->args[0])}))";
                $this->axioms[$symbol] = $free === [] ? "(assert {$body})" : "(assert (forall ({$bounds}) (! {$body} :pattern ({$shown}))))";
            } elseif (in_array($term->op, ['filter', 'map', 'fun'], true) && !$term->isModal) {
                $this->axioms[$symbol] = $this->describe($term, $variables, $shown);
            }
        }
        return $shown;
    }

    /** A term in which equal values cannot replace each other. */
    private function opaque(Term $term): string
    {
        $free = array_keys($term->getFree());
        sort($free);
        $symbol = $this->declare("opaque {$term->id}", count($free));
        return $free === [] ? $symbol : "({$symbol} " . implode(' ', array_map(static fn (int $number) => "b{$number}", $free)) . ')';
    }

    private function literal(string $text): string
    {
        // Different strings have different numbers.
        $symbol = $this->declare('string', 0, 'U', '(declare-fun string! (Int) U)');
        $this->axioms[$symbol] ??= "(declare-fun string-number (U) Int)\n(assert (forall ((n Int)) (! (= (string-number (string! n)) n) :pattern ((string! n)))))";
        $this->names["text {$text}"] ??= (string) count($this->names);
        return "(string! {$this->names["text {$text}"]})";
    }

    private function declare(string $name, int $arity, string $sort = 'U', ?string $declaration = null): string
    {
        if (!isset($this->names[$name])) {
            $this->names[$name] = 's' . count($this->names) . '_' . preg_replace('/[^A-Za-z0-9]+/', '_', $name);
        }
        $symbol = $this->names[$name];
        $this->declarations[$symbol] ??= $declaration ?? "(declare-fun {$symbol} (" . implode(' ', array_fill(0, $arity, 'U')) . ") {$sort})";
        return $symbol;
    }
}
