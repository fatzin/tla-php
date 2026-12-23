<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * An expression as the provers see it: definitions replaced or opaque, and few
 * kinds of nodes. Equal terms are one object, so `===` compares them.
 *
 * Bound variables are named by how many binders are inside the body, so terms
 * that differ in the names of bound variables only are equal, and replacing one
 * by a closed term captures nothing.
 *
 * Kinds (`op`), with the arguments in order:
 *
 *   cst, var, opr          a constant, a variable (`x` or `x'`), an operator that is not expanded, by name
 *   bound                  a bound variable
 *   num, str, true, false  literals
 *   Int, Nat, Real, STRING, BOOLEAN
 *   not, and, or, iff, =, in, <=, <, ite(c, a, b)
 *   forall, exists(body), choose(body)
 *   app(f, x), fun(S, body), except(f, x, value), domain(f), funset(S, T)
 *   tuple, product, record, recordset (field names in `name`)
 *   enum, cup, cap, setminus, subset (SUBSET S), union (UNION S), filter(S, body), map(S, body), range(a, b)
 *   +, -, *, neg, div, mod, ^
 *   always, eventually, leadsto, enabled(A), wf(v, A), sf(v, A)
 */
final class Term
{
    private const int MAX_SHOWN = 2000;

    /** @var array<string, self> */
    private static array $all = [];
    private static int $count = 0;
    /** @var array<int, self> */
    private static array $integers = [];

    /** @param list<self> $args */
    private function __construct(
        public readonly int $id,
        public readonly string $op,
        public readonly string $name,
        public readonly array $args,
        /** For a binder, the number of the variable it binds in its last argument; else 0. */
        public readonly int $binds,
        /** The highest number of a binder in it. */
        public readonly int $height,
        /** Whether it has bound variables whose binder is outside it. */
        public readonly bool $isOpen,
        /** 0 constant, 1 state, 2 action, 3 temporal */
        public readonly int $level,
        /** Whether every variable in it is primed. */
        public readonly bool $isPrimed,
        /**
         * Whether it has an ENABLED, a temporal operator or an opaque operator that may
         * have one: equal values cannot replace each other inside those.
         */
        public readonly bool $isModal,
    ) {
    }

    /** @param list<self> $args */
    public static function make(string $op, array $args = [], string $name = '', int $binds = 0): self
    {
        $key = "{$op}\x00{$name}\x00{$binds}";
        foreach ($args as $arg) {
            $key .= ",{$arg->id}";
        }
        if (isset(self::$all[$key])) {
            return self::$all[$key];
        }
        $height = $binds;
        $level = match ($op) {
            'var' => str_ends_with($name, "'") ? 2 : 1,
            'opr' => match (true) {
                str_ends_with($name, "'") => 2,
                default => (int) $name[0],
            },
            'always', 'eventually', 'leadsto', 'wf', 'sf' => 3,
            default => 0,
        };
        $isModal = in_array($op, ['enabled', 'always', 'eventually', 'leadsto', 'wf', 'sf'], true) || ($op === 'opr' && $args !== [] && $name[0] >= '2');
        $isPrimed = $op === 'var' ? $level === 2 : ($op !== 'opr' || $name[0] === '0' || $level === 2 && $name[0] === '1');
        $open = $op === 'bound' ? [(int) $name => true] : [];
        foreach ($args as $index => $arg) {
            $height = max($height, $arg->height);
            $level = max($level, $arg->level);
            $isPrimed = $isPrimed && $arg->isPrimed;
            $isModal = $isModal || $arg->isModal;
            if ($arg->isOpen) {
                $free = $arg->getFree();
                if ($binds !== 0 && $index === count($args) - 1) {
                    unset($free[$binds]);
                }
                $open += $free;
            }
        }
        if ($op === 'enabled') {
            $level = $isPrimed && $args[0]->level > 0 ? 2 : min($level, 1);
        }
        $term = new self(++self::$count, $op, $name, $args, $binds, $height, $open !== [], $level, $isPrimed, $isModal);
        if ($open !== []) {
            self::$free[$term->id] = $open;
        }
        return self::$all[$key] = $term;
    }

    /** @var array<int, array<int, true>> free bound variables of open terms, by id */
    private static array $free = [];

    /** @return array<int, true> the numbers of its bound variables whose binder is outside it */
    public function getFree(): array
    {
        return self::$free[$this->id] ?? [];
    }

    /** Forgets every term. Terms made before must not be used with those made after. */
    public static function reset(): void
    {
        self::$all = [];
        self::$free = [];
        self::$integers = [];
    }

    /**
     * Forgets the terms made while `$work` runs, which must not keep any.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function forgetting(\Closure $work): mixed
    {
        $kept = count(self::$all);
        $keptFree = count(self::$free);
        $keptIntegers = count(self::$integers);
        try {
            return $work();
        } finally {
            self::$all = array_slice(self::$all, 0, $kept, true);
            self::$free = array_slice(self::$free, 0, $keptFree, true);
            self::$integers = array_slice(self::$integers, 0, $keptIntegers, true);
        }
    }

    public static function true(): self
    {
        return self::make('true');
    }

    public static function false(): self
    {
        return self::make('false');
    }

    public static function number(int $value): self
    {
        return self::$integers[$value] ??= self::make('num', [], (string) $value);
    }

    public static function not(self $term): self
    {
        return match ($term->op) {
            'not' => $term->args[0]->isFormula() ? $term->args[0] : self::make('not', [$term]),
            'true' => self::false(),
            'false' => self::true(),
            default => self::make('not', [$term]),
        };
    }

    /** @param list<self> $terms */
    public static function and(array $terms): self
    {
        return self::junction('and', 'true', 'false', $terms);
    }

    /** @param list<self> $terms */
    public static function or(array $terms): self
    {
        return self::junction('or', 'false', 'true', $terms);
    }

    /** @param list<self> $terms */
    private static function junction(string $op, string $unit, string $zero, array $terms): self
    {
        $parts = [];
        foreach ($terms as $term) {
            if ($term->op === $zero) {
                return $term;
            }
            foreach ($term->op === $op ? $term->args : [$term] as $part) {
                if ($part->op !== $unit) {
                    $parts[$part->id] = $part;
                }
            }
        }
        foreach ($parts as $part) {
            if ($part->op === 'not' && isset($parts[$part->args[0]->id])) {
                return self::make($zero);
            }
        }
        return match (count($parts)) {
            0 => self::make($unit),
            1 => reset($parts)->isFormula() ? reset($parts) : self::make($op, array_values($parts)),
            default => self::make($op, array_values($parts)),
        };
    }

    public static function implies(self $left, self $right): self
    {
        return self::or([self::not($left), $right]);
    }

    public static function equal(self $left, self $right): self
    {
        if ($left === $right) {
            return self::true();
        }
        if ($left->isLiteral() && $right->isLiteral() && ($left->op === $right->op || ($left->isFormula() && $right->isFormula()))) {
            return self::false();
        }
        return self::make('=', $left->id < $right->id ? [$left, $right] : [$right, $left]);
    }

    public static function iff(self $left, self $right): self
    {
        return match (true) {
            $left === $right => self::true(),
            $left->op === 'true' => $right,
            $right->op === 'true' => $left,
            $left->op === 'false' => self::not($right),
            $right->op === 'false' => self::not($left),
            default => self::make('iff', $left->id < $right->id ? [$left, $right] : [$right, $left]),
        };
    }

    public static function ite(self $condition, self $then, self $else): self
    {
        return match (true) {
            $condition->op === 'true', $then === $else => $then,
            $condition->op === 'false' => $else,
            default => self::make('ite', [$condition, $then, $else]),
        };
    }

    /** `f[x]` for a tuple of arguments, `x` when it is one. */
    public static function apply(self $function, self $argument): self
    {
        return self::make('app', [$function, $argument]);
    }

    /**
     * A binder over a placeholder: the free constant `$variable` of `$body`
     * becomes the bound variable.
     *
     * @param list<self> $args before the body
     */
    public static function bind(string $op, self $variable, self $body, array $args = []): self
    {
        $number = $body->height + 1;
        return self::make($op, [...$args, $body->replace([$variable->id => self::make('bound', [], (string) $number)])], '', $number);
    }

    /** The body of a binder with a term in place of its variable. */
    public function open(self $term): self
    {
        return $this->args[count($this->args) - 1]->replaceBound($this->binds, $term);
    }

    public function replaceBound(int $number, self $term): self
    {
        if (!$this->isOpen || !isset($this->getFree()[$number])) {
            return $this;
        }
        if ($this->op === 'bound') {
            return $term;
        }
        // An inner binder of the same number has its own variable, which getFree already left out.
        $args = [];
        $last = count($this->args) - 1;
        foreach ($this->args as $index => $arg) {
            $args[] = $this->binds === $number && $index === $last ? $arg : $arg->replaceBound($number, $term);
        }
        return $this->with($args);
    }

    /**
     * Replaces whole subterms, by id.
     *
     * @param array<int, self> $map
     */
    public function replace(array $map): self
    {
        $done = [];
        return $this->replaceIn($map, $done);
    }

    /**
     * @param array<int, self> $map
     * @param array<int, self> $done
     */
    private function replaceIn(array $map, array &$done): self
    {
        if (isset($map[$this->id])) {
            return $map[$this->id];
        }
        if ($this->args === []) {
            return $this;
        }
        return $done[$this->id] ??= $this->with(array_map(static function (self $arg) use ($map, &$done): self {
            return $arg->replaceIn($map, $done);
        }, $this->args));
    }

    /**
     * The same node with other arguments, simplified again.
     *
     * @param list<self> $args
     */
    public function with(array $args): self
    {
        if ($args === $this->args) {
            return $this;
        }
        return match ($this->op) {
            'not' => self::not($args[0]),
            'and' => self::and($args),
            'or' => self::or($args),
            '=' => self::equal($args[0], $args[1]),
            'iff' => self::iff($args[0], $args[1]),
            'ite' => self::ite($args[0], $args[1], $args[2]),
            default => self::make($this->op, $args, $this->name, $this->binds),
        };
    }

    /** Whether its value is TRUE or FALSE whatever the values in it. */
    public function isFormula(): bool
    {
        return match ($this->op) {
            'true', 'false', 'not', 'and', 'or', 'iff', '=', 'in', '<=', '<', 'forall', 'exists', 'always', 'eventually', 'leadsto', 'enabled', 'wf', 'sf' => true,
            'ite' => $this->args[1]->isFormula() && $this->args[2]->isFormula(),
            default => false,
        };
    }

    /** Whether it is a number, a string or a truth value written out: different ones of a kind have different values. */
    public function isLiteral(): bool
    {
        return in_array($this->op, ['num', 'str', 'true', 'false'], true);
    }

    /** The term in the next state. Null when it already mentions the next state or is temporal. */
    public function prime(): ?self
    {
        if ($this->level === 0) {
            return $this;
        }
        if ($this->level > 1) {
            return null;
        }
        if ($this->op === 'var' || ($this->op === 'opr' && $this->name[0] === '1')) {
            return self::make($this->op, array_map(static fn (self $arg) => $arg->prime(), $this->args), $this->name . "'");
        }
        if ($this->op === 'enabled') {
            return $this->with([$this->args[0]->renamePrimed()]);
        }
        return $this->with(array_map(static fn (self $arg) => $arg->prime(), $this->args));
    }

    /**
     * For the action of an ENABLED that is primed: what it says of the current
     * state it now says of the next, and what it said of the next, of one after.
     */
    private function renamePrimed(): self
    {
        if ($this->op === 'var' || ($this->op === 'opr' && $this->name[0] !== '0')) {
            return self::make($this->op, array_map(static fn (self $arg) => $arg->renamePrimed(), $this->args), $this->name . "'");
        }
        return $this->args === [] ? $this : $this->with(array_map(static fn (self $arg) => $arg->renamePrimed(), $this->args));
    }

    /** The state formula whose prime this is, or null when it mentions the current state or no variable. */
    public function unprime(): ?self
    {
        if (!$this->isPrimed || $this->level !== 2) {
            return $this->level === 0 ? $this : null;
        }
        $args = [];
        foreach ($this->args as $arg) {
            $arg = $arg->unprime();
            if ($arg === null) {
                return null;
            }
            $args[] = $arg;
        }
        if ($this->op === 'var' || ($this->op === 'opr' && $this->name[0] === '1')) {
            return self::make($this->op, $args, substr($this->name, 0, -1));
        }
        return $this->with($args);
    }

    /** As TLA+, for messages. */
    public function __toString(): string
    {
        $budget = self::MAX_SHOWN;
        return $this->show($budget);
    }

    /** @param int $budget how many more terms to show: one with shared parts may be huge when written out */
    private function show(int &$budget): string
    {
        if (--$budget < 0) {
            return '...';
        }
        $plain = $args = [];
        foreach ($this->args as $arg) {
            $shown = $arg->show($budget);
            $plain[] = $shown;
            $args[] = $arg->isAtom() ? $shown : "({$shown})";
        }
        $list = implode(', ', $plain);
        $variable = 'v' . $this->binds;
        return match ($this->op) {
            'cst', 'var', 'num' => $this->name,
            'opr' => substr($this->name, 1) . ($list === '' ? '' : "({$list})"),
            'bound' => "v{$this->name}",
            'str' => '"' . $this->name . '"',
            'true', 'false' => strtoupper($this->op),
            'not' => '~' . $args[0],
            'and' => implode(' /\\ ', $args),
            'or' => implode(' \/ ', $args),
            'iff' => "{$args[0]} <=> {$args[1]}",
            'in' => "{$args[0]} \\in {$args[1]}",
            '=', '<=', '<', '+', '-', '*', '^' => implode(" {$this->op} ", $args),
            'div' => implode(' \div ', $args),
            'mod' => implode(' % ', $args),
            'neg' => '-' . $args[0],
            'ite' => "IF {$plain[0]} THEN {$plain[1]} ELSE {$plain[2]}",
            'forall' => "\\A {$variable} : {$plain[0]}",
            'exists' => "\\E {$variable} : {$plain[0]}",
            'choose' => "CHOOSE {$variable} : {$plain[0]}",
            'app' => "{$args[0]}[{$plain[1]}]",
            'fun' => "[{$variable} \\in {$plain[0]} |-> {$plain[1]}]",
            'except' => "[{$plain[0]} EXCEPT ![{$plain[1]}] = {$plain[2]}]",
            'domain' => "DOMAIN {$args[0]}",
            'funset' => "[{$plain[0]} -> {$plain[1]}]",
            'tuple' => "<<{$list}>>",
            'product' => implode(' \X ', $args),
            'record' => '[' . implode(', ', array_map(static fn (string $field, string $value) => "{$field} |-> {$value}", explode(',', $this->name), $plain)) . ']',
            'recordset' => '[' . implode(', ', array_map(static fn (string $field, string $value) => "{$field} : {$value}", explode(',', $this->name), $plain)) . ']',
            'enum' => '{' . $list . '}',
            'cup' => implode(' \cup ', $args),
            'cap' => implode(' \cap ', $args),
            'setminus' => implode(' \\ ', $args),
            'subset' => "SUBSET {$args[0]}",
            'union' => "UNION {$args[0]}",
            'filter' => "{{$variable} \\in {$plain[0]} : {$plain[1]}}",
            'map' => "{{$plain[1]} : {$variable} \\in {$plain[0]}}",
            'range' => "{$args[0]}..{$args[1]}",
            'always' => "[]{$args[0]}",
            'eventually' => "<>{$args[0]}",
            'leadsto' => "{$args[0]} ~> {$args[1]}",
            'enabled' => "ENABLED {$args[0]}",
            'wf', 'sf' => strtoupper($this->op) . "_({$plain[0]})({$plain[1]})",
            default => $this->op . ($list === '' ? '' : "({$list})"),
        };
    }

    private function isAtom(): bool
    {
        return $this->args === [] || in_array($this->op, ['opr', 'app', 'tuple', 'record', 'recordset', 'enum', 'filter', 'map', 'fun', 'except', 'funset', 'wf', 'sf'], true);
    }
}
