<?php

declare(strict_types=1);

/*
 * Looks for false things that the prover proves, with random formulas of six kinds:
 *
 *   closed       about small values, whose truth the evaluator knows
 *   definitions  the same, with parts that are definitions which DEF makes visible
 *   open         about constants of which nothing is said: what is proved must be true
 *                for each of some random values
 *   cases        long lists of choices about constants and sets, which need many case splits:
 *                small ones, where trying everything tells whether they contradict each
 *                other, and large ones made to be true for some values
 *   integers     polynomials over all of Int: what is proved must be true near zero
 *   temporal     with [], <>, ~>, ', WF, SF, ENABLED and quantifiers: what is proved must
 *                be true of random behaviors that end in a loop
 *
 * Asks the prover for each formula and for its negation. Also says how many it proves.
 *
 *   php scripts/fuzz-prover.php [--count=2000] [--seed=1] [--timeout=0.5] [--show=1] [--kind=open]
 *
 * --count is for each kind, and --show=1 lists the true ones that it does not prove.
 *
 * Exits with 1 when something false was proved.
 */

use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Proof\Elaborator;
use TlaPhp\Proof\Fact;
use TlaPhp\Proof\Obligation;
use TlaPhp\Proof\ProofChecker;
use TlaPhp\Proof\Prover\Search;
use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Term;
use TlaPhp\Proof\Verdict;
use TlaPhp\Syntax\Parser;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;

require __DIR__ . '/../vendor/autoload.php';

$options = ['count' => 2000, 'seed' => 1, 'timeout' => 0.5, 'show' => 0];
$kinds = ['closed', 'definitions', 'open', 'cases', 'integers', 'temporal'];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)=([\d.]+)$/', $argument, $match) === 1 && isset($options[$match[1]])) {
        $options[$match[1]] = $match[2] + 0;
    } elseif (preg_match('/^--kind=(\w+)$/', $argument, $match) === 1 && in_array($match[1], $kinds, true)) {
        $kinds = [$match[1]];
    } else {
        fwrite(STDERR, "Not understood: {$argument}\n");
        exit(2);
    }
}
mt_srand((int) $options['seed']);
ini_set('memory_limit', '2G');

/** Random expressions of a type, with variables in scope. */
final class FormulaGenerator
{
    private int $names = 0;
    /** @var array<string, string> definitions with a number for parameter, by the type of what they give */
    public array $definitions = [];

    /** @param array<string, string> $scope types by variable */
    public function make(string $type, int $depth, array $scope): string
    {
        $variables = array_keys($scope, $type, true);
        if ($variables !== [] && mt_rand(0, 2) === 0) {
            return $variables[array_rand($variables)];
        }
        $sub = fn (string $type) => $this->make($type, $depth - 1, $scope);
        if ($depth <= 0) {
            return match ($type) {
                'int' => (string) mt_rand(-1, 3),
                'bool' => ['TRUE', 'FALSE', '(1 = 2)'][mt_rand(0, 2)],
                'set' => ['{}', '{1}', '{1, 2}', '(1..3)', '(0..1)'][mt_rand(0, 4)],
                'sets' => ['{{}}', '{{1}, {2}}', '(SUBSET {1, 2})'][mt_rand(0, 2)],
                'fun' => ['[v \in {1, 2} |-> v]', '[v \in 1..2 |-> 3 - v]', '<<2, 1>>', '<<1, 1>>'][mt_rand(0, 3)],
                'rec' => ['[a |-> 1, b |-> {1}]', '[a |-> 0, b |-> {}]'][mt_rand(0, 1)],
                'seq' => ['<<>>', '<<1>>', '<<2, 3>>', '<<1, 2, 1>>'][mt_rand(0, 3)],
            };
        }
        if (isset($this->definitions[$type]) && mt_rand(0, 3) === 0) {
            return "{$this->definitions[$type]}({$sub('int')})";
        }
        $name = 'x' . ++$this->names;
        $over = fn (string $type) => $this->make($type, $depth - 1, [$name => 'int'] + $scope);
        $overSet = fn (string $type) => $this->make($type, $depth - 1, [$name => 'set'] + $scope);
        $choices = match ($type) {
            'bool' => [
                fn () => "({$sub('bool')} /\\ {$sub('bool')})", fn () => "({$sub('bool')} \\/ {$sub('bool')})", fn () => "({$sub('bool')} => {$sub('bool')})",
                fn () => "({$sub('bool')} <=> {$sub('bool')})", fn () => "(~{$sub('bool')})",
                fn () => "({$sub('int')} = {$sub('int')})", fn () => "({$sub('set')} = {$sub('set')})", fn () => "({$sub('fun')} = {$sub('fun')})", fn () => "({$sub('seq')} = {$sub('seq')})",
                fn () => "({$sub('rec')} = {$sub('rec')})", fn () => "({$sub('sets')} = {$sub('sets')})", fn () => "({$sub('int')} # {$sub('int')})",
                fn () => "({$sub('int')} <= {$sub('int')})", fn () => "({$sub('int')} < {$sub('int')})", fn () => "({$sub('int')} >= {$sub('int')})",
                fn () => "({$sub('int')} \\in {$sub('set')})", fn () => "({$sub('set')} \\subseteq {$sub('set')})", fn () => "({$sub('set')} \\in {$sub('sets')})",
                fn () => "(\\A {$name} \\in {$sub('set')} : {$over('bool')})", fn () => "(\\E {$name} \\in {$sub('set')} : {$over('bool')})",
                fn () => "(\\A {$name} \\in {$sub('sets')} : {$overSet('bool')})", fn () => "(\\E {$name} \\in {$sub('sets')} : {$overSet('bool')})",
                fn () => "({$sub('fun')} \\in [1..2 -> {$sub('set')}])", fn () => "({$sub('seq')} \\in Seq({$sub('set')}))", fn () => "({$sub('rec')} \\in [a : {$sub('set')}, b : {$sub('sets')}])",
                fn () => "(<<{$sub('int')}, {$sub('int')}>> \\in {$sub('set')} \\X {$sub('set')})", fn () => "({$sub('int')} \\in Nat)",
                fn () => "(IF {$sub('bool')} THEN {$sub('bool')} ELSE {$sub('bool')})",
            ],
            'int' => [
                fn () => "({$sub('int')} + {$sub('int')})", fn () => "({$sub('int')} - {$sub('int')})", fn () => "({$sub('int')} * {$sub('int')})",
                fn () => "({$sub('int')} \\div 2)", fn () => "({$sub('int')} % 2)", fn () => "({$sub('int')} % 3)", fn () => "(-{$sub('int')})",
                fn () => "(IF {$sub('bool')} THEN {$sub('int')} ELSE {$sub('int')})", fn () => "{$sub('fun')}[1]", fn () => "{$sub('fun')}[2]", fn () => "{$sub('rec')}.a",
                fn () => "Len({$sub('seq')})", fn () => "(CHOOSE {$name} \\in {$sub('set')} : {$over('bool')})", fn () => "Cardinality({$sub('set')})",
                fn () => "Head({$sub('seq')})", fn () => "(CASE {$sub('bool')} -> {$sub('int')} [] OTHER -> {$sub('int')})", fn () => "(LET {$name} == {$sub('int')} IN {$over('int')})",
            ],
            'set' => [
                fn () => "({$sub('set')} \\cup {$sub('set')})", fn () => "({$sub('set')} \\cap {$sub('set')})", fn () => "({$sub('set')} \\ {$sub('set')})", fn () => "{{$sub('int')}, {$sub('int')}}",
                fn () => "({$sub('int')}..{$sub('int')})", fn () => "{{$name} \\in {$sub('set')} : {$over('bool')}}", fn () => "{{$over('int')} : {$name} \\in {$sub('set')}}",
                fn () => "(UNION {$sub('sets')})", fn () => "(DOMAIN {$sub('fun')})", fn () => "{$sub('rec')}.b", fn () => "(DOMAIN {$sub('seq')})",
                fn () => "(IF {$sub('bool')} THEN {$sub('set')} ELSE {$sub('set')})", fn () => "(CHOOSE {$name} \\in {$sub('sets')} : {$overSet('bool')})",
            ],
            'sets' => [
                fn () => "(SUBSET {$sub('set')})", fn () => "{{$sub('set')}, {$sub('set')}}", fn () => "({$sub('sets')} \\cup {$sub('sets')})",
                fn () => "{{$name} \\in {$sub('sets')} : {$overSet('bool')}}", fn () => "{{$over('set')} : {$name} \\in {$sub('set')}}",
            ],
            'fun' => [
                fn () => "[{$name} \\in 1..2 |-> {$over('int')}]", fn () => "[{$sub('fun')} EXCEPT ![{$sub('int')}] = {$sub('int')}]", fn () => "[{$sub('fun')} EXCEPT ![1] = @ + 1]",
                fn () => "<<{$sub('int')}, {$sub('int')}>>", fn () => "(IF {$sub('bool')} THEN {$sub('fun')} ELSE {$sub('fun')})",
            ],
            'rec' => [fn () => "[a |-> {$sub('int')}, b |-> {$sub('set')}]", fn () => "[{$sub('rec')} EXCEPT !.a = {$sub('int')}]", fn () => "[{$sub('rec')} EXCEPT !.b = {$sub('set')}]"],
            'seq' => [
                fn () => "Append({$sub('seq')}, {$sub('int')})", fn () => "({$sub('seq')} \\o {$sub('seq')})", fn () => "Tail({$sub('seq')})", fn () => "SubSeq({$sub('seq')}, 1, {$sub('int')})",
                fn () => "<<{$sub('int')}>>", fn () => "[{$sub('seq')} EXCEPT ![{$sub('int')}] = {$sub('int')}]",
            ],
        };
        return $choices[array_rand($choices)]();
    }
}

/** Random clauses about five constants and two sets, with every way that they can be true. */
final class CaseGenerator
{
    /** @var list<array{list<int>, list<int>}> for each different situation, which constants are equal and the sets that each is in */
    private array $situations = [];

    public function __construct()
    {
        $this->addSituations([], 0);
    }

    /**
     * @param list<int> $classes
     * @param int $count of classes so far
     */
    private function addSituations(array $classes, int $count): void
    {
        if (count($classes) < 5) {
            for ($class = 0; $class <= $count; $class++) {
                $this->addSituations([...$classes, $class], max($count, $class + 1));
            }
            return;
        }
        for ($sets = 0; $sets < 4 ** $count; $sets++) {
            $this->situations[] = [$classes, array_map(static fn (int $class) => ($sets >> (2 * $class)) & 3, $classes)];
        }
    }

    /** Clauses about ten constants and four sets, all true for some values: hard to satisfy, and never a contradiction. */
    public function makePossible(): string
    {
        $values = array_map(static fn () => mt_rand(0, 5), range(0, 9));
        $sets = array_map(static fn () => mt_rand(0, 63), range(0, 3));
        $clauses = [];
        for ($i = mt_rand(100, 220); $i > 0; ) {
            $clause = [];
            $holds = false;
            for ($j = 0; $j < 3; $j++) {
                [$one, $two] = array_rand($values, 2);
                $set = mt_rand(0, 5);
                $isTrue = mt_rand(0, 1) === 1;
                $holds = $holds || ($set < 4 ? (($sets[$set] >> $values[$one]) & 1) === 1 : $values[$one] === $values[$two]) === $isTrue;
                $clause[] = $set < 4 ? "c{$one} " . ($isTrue ? '\\in' : '\\notin') . " S{$set}" : "c{$one} " . ($isTrue ? '=' : '#') . " c{$two}";
            }
            if ($holds) {
                $clauses[] = '(' . implode(' \/ ', $clause) . ')';
                $i--;
            }
        }
        return implode(' /\ ', $clauses);
    }

    /** @return array{string, bool} clauses, and whether all of them can be true */
    public function make(): array
    {
        $names = ['a', 'b', 'c', 'd', 'e'];
        $texts = $clauses = [];
        for ($i = mt_rand(20, 60); $i > 0; $i--) {
            $literals = $clause = [];
            for ($j = 0; $j < 3; $j++) {
                [$one, $two] = array_rand($names, 2);
                $kind = mt_rand(0, 2);
                $isTrue = mt_rand(0, 1) === 1;
                $clause[] = [$kind, $one, $two, $isTrue];
                $literals[] = $kind === 2
                    ? $names[$one] . ($isTrue ? ' = ' : ' # ') . $names[$two]
                    : $names[$one] . ($isTrue ? ' \\in ' : ' \\notin ') . ['S', 'T'][$kind];
            }
            $clauses[] = $clause;
            $texts[] = '(' . implode(' \/ ', $literals) . ')';
        }
        foreach ($this->situations as [$classes, $sets]) {
            foreach ($clauses as $clause) {
                foreach ($clause as [$kind, $one, $two, $isTrue]) {
                    if (($kind === 2 ? $classes[$one] === $classes[$two] : (($sets[$one] >> $kind) & 1) === 1) === $isTrue) {
                        continue 2;
                    }
                }
                continue 2;
            }
            return [implode(' /\ ', $texts), true];
        }
        return [implode(' /\ ', $texts), false];
    }
}

/** Random polynomials, and what follows from comparing them. */
final class IntegerGenerator
{
    public function make(): string
    {
        $assumptions = array_map(fn () => $this->compare(1), range(1, mt_rand(1, 3)));
        return '((' . implode(' /\ ', $assumptions) . ') => ' . $this->compare(2) . ')';
    }

    private function compare(int $depth): string
    {
        $operator = ['<=', '<', '=', '>=', '>', '#'][mt_rand(0, 5)];
        $right = mt_rand(0, 1) === 0 ? (string) mt_rand(-2, 2) : $this->polynomial($depth);
        return "({$this->polynomial($depth)} {$operator} {$right})";
    }

    private function polynomial(int $depth): string
    {
        if ($depth <= 0 || mt_rand(0, 3) === 0) {
            return mt_rand(0, 3) === 0 ? (string) mt_rand(-2, 3) : ['i', 'j', 'k'][mt_rand(0, 2)];
        }
        if (mt_rand(0, 9) === 0) {
            return "({$this->polynomial($depth - 1)} " . ['% 2', '\div 2', '% 3', '^2'][mt_rand(0, 3)] . ')';
        }
        return "({$this->polynomial($depth - 1)} " . ['*', '*', '+', '-'][mt_rand(0, 3)] . " {$this->polynomial($depth - 1)})";
    }
}

/**
 * Random temporal formulas about the variables x and y, which are 0 or 1, each
 * with a function that says whether a behavior meets it from some step on.
 *
 * A behavior is a list of states, the position that comes after the last one, and
 * the value of the constant S, of which the prover knows nothing.
 *
 * @phpstan-type State array{int, int}
 * @phpstan-type Behavior array{list<State>, int, list<int>}
 */
final class TemporalGenerator
{
    private const array STATES = [[0, 0], [0, 1], [1, 0], [1, 1]];

    /** @var array<int, list<array{string, Closure(Behavior, int, int): bool}>> what was made before, to use again: with n or not */
    private array $made = [[], []];

    /** @return array{string, Closure(State, int): bool} the second argument is the value of n */
    private function state(bool $hasParameter): array
    {
        return match (mt_rand(0, $hasParameter ? 5 : 3)) {
            0 => ['x = 0', static fn (array $s, int $n) => $s[0] === 0],
            1 => ['y = 1', static fn (array $s, int $n) => $s[1] === 1],
            2 => ['x = y', static fn (array $s, int $n) => $s[0] === $s[1]],
            3 => ['x # 0', static fn (array $s, int $n) => $s[0] !== 0],
            default => ['x = n', static fn (array $s, int $n) => $s[0] === $n],
        };
    }

    /** @return array{string, Closure(State, State, int): bool} */
    private function action(bool $hasParameter): array
    {
        [$before, $holds] = $this->state($hasParameter);
        return match (mt_rand(0, $hasParameter ? 5 : 3)) {
            0 => ["{$before} /\\ x' = 1", static fn (array $s, array $t, int $n) => $holds($s, $n) && $t[0] === 1],
            1 => ["{$before} /\\ y' = 0 /\\ x' = x", static fn (array $s, array $t, int $n) => $holds($s, $n) && $t[1] === 0 && $t[0] === $s[0]],
            2 => ["x' = y", static fn (array $s, array $t, int $n) => $t[0] === $s[1]],
            3 => ["x' # x", static fn (array $s, array $t, int $n) => $t[0] !== $s[0]],
            default => ["{$before} /\\ x' = n", static fn (array $s, array $t, int $n) => $holds($s, $n) && $t[0] === $n],
        };
    }

    /** @return array{string, Closure(Behavior, int, int): bool} the arguments are the behavior, the position in it and n */
    public function make(int $depth, bool $hasParameter = false): array
    {
        $made = $this->made[(int) $hasParameter];
        // Formulas about unrelated things are seldom true or false for a reason.
        return $made !== [] && mt_rand(0, 2) === 0
            ? $made[array_rand($made)]
            : $this->made[(int) $hasParameter][] = $this->makeNew($depth, $hasParameter);
    }

    /** @return array{string, Closure(Behavior, int, int): bool} */
    private function makeNew(int $depth, bool $hasParameter): array
    {
        if ($depth <= 0 || mt_rand(0, 5) === 0) {
            [$text, $holds] = $this->state($hasParameter);
            return ["({$text})", static fn (array $b, int $i, int $n) => $holds($b[0][$i], $n)];
        }
        $kind = mt_rand(0, $hasParameter ? 11 : 15);
        if ($kind <= 2) {
            [$text, $holds] = $this->action($hasParameter);
            return match ($kind) {
                0 => ["([][{$text}]_<<x, y>>)", static fn (array $b, int $i, int $n) => self::always($b, $i, static fn (int $j) => $b[0][$j] === $b[0][self::next($b, $j)] || $holds($b[0][$j], $b[0][self::next($b, $j)], $n))],
                1 => ["(<><<{$text}>>_<<x, y>>)", static fn (array $b, int $i, int $n) => !self::always($b, $i, static fn (int $j) => $b[0][$j] === $b[0][self::next($b, $j)] || !$holds($b[0][$j], $b[0][self::next($b, $j)], $n))],
                2 => ["(ENABLED ({$text}))", static fn (array $b, int $i, int $n) => array_filter(self::STATES, static fn (array $t) => $holds($b[0][$i], $t, $n)) !== []],
            };
        }
        if ($kind <= 4) {
            [$text, $holds] = $this->action($hasParameter);
            $isWeak = $kind === 3;
            return [($isWeak ? 'WF' : 'SF') . "_<<x, y>>({$text})", static function (array $b, int $i, int $n) use ($holds, $isWeak): bool {
                // Only the loop matters: the action is taken there, or is not enabled at some step (WF) or at any (SF).
                $loop = range($b[1], count($b[0]) - 1);
                $isEnabled = [];
                foreach ($loop as $j) {
                    $s = $b[0][$j];
                    $next = $b[0][self::next($b, $j)];
                    if ($next !== $s && $holds($s, $next, $n)) {
                        return true;
                    }
                    $isEnabled[] = array_filter(self::STATES, static fn (array $t) => $t !== $s && $holds($s, $t, $n)) !== [];
                }
                return $isWeak ? in_array(false, $isEnabled, true) : !in_array(true, $isEnabled, true);
            }];
        }
        if ($kind >= 12) {
            [$text, $holds] = $this->make($depth - 1, true);
            return $kind <= 13
                ? ["(\\A n \\in S : {$text})", static fn (array $b, int $i, int $n) => array_filter($b[2], static fn (int $m) => !$holds($b, $i, $m)) === []]
                : ["(\\E n \\in S : {$text})", static fn (array $b, int $i, int $n) => array_filter($b[2], static fn (int $m) => $holds($b, $i, $m)) !== []];
        }
        [$left, $one] = $this->make($depth - 1, $hasParameter);
        [$right, $two] = $kind <= 7 ? ['', $one] : $this->make($depth - 1, $hasParameter);
        return match ($kind) {
            5 => ["([]{$left})", static fn (array $b, int $i, int $n) => self::always($b, $i, static fn (int $j) => $one($b, $j, $n))],
            6 => ["(<>{$left})", static fn (array $b, int $i, int $n) => !self::always($b, $i, static fn (int $j) => !$one($b, $j, $n))],
            7 => ["(~{$left})", static fn (array $b, int $i, int $n) => !$one($b, $i, $n)],
            8 => ["({$left} /\\ {$right})", static fn (array $b, int $i, int $n) => $one($b, $i, $n) && $two($b, $i, $n)],
            9 => ["({$left} \\/ {$right})", static fn (array $b, int $i, int $n) => $one($b, $i, $n) || $two($b, $i, $n)],
            10 => ["({$left} => {$right})", static fn (array $b, int $i, int $n) => !$one($b, $i, $n) || $two($b, $i, $n)],
            11 => ["({$left} ~> {$right})", static fn (array $b, int $i, int $n) => self::always($b, $i, static fn (int $j) => !$one($b, $j, $n) || !self::always($b, $j, static fn (int $k) => !$two($b, $k, $n)))],
        };
    }

    /** @return Behavior */
    public static function behavior(): array
    {
        $states = array_map(static fn () => self::STATES[mt_rand(0, 3)], range(1, mt_rand(1, 5)));
        return [$states, mt_rand(0, count($states) - 1), [[], [0], [1], [0, 1]][mt_rand(0, 3)]];
    }

    /** @param Behavior $b */
    private static function next(array $b, int $i): int
    {
        return $i + 1 < count($b[0]) ? $i + 1 : $b[1];
    }

    /**
     * @param Behavior $b
     * @param Closure(int): bool $holds
     */
    private static function always(array $b, int $i, Closure $holds): bool
    {
        for ($j = min($i, $b[1]); $j < count($b[0]); $j++) {
            if (!$holds($j)) {
                return false;
            }
        }
        return true;
    }
}

const TYPES = ['int', 'bool', 'set', 'sets', 'fun', 'rec', 'seq'];

/** What the prover says of a formula with nothing assumed: whether it proves it, and whether it proves the opposite. */
$ask = static function (Term $formula) use ($options): array {
    $prove = static fn (Term $goal): bool => (new Search(new Simplifier()))->prove([], $goal, $options['timeout']) === true;
    return [$prove($formula), $prove(Term::not($formula))];
};
$makeModel = static fn (string $definitions = ''): Model => new Model(
    Parser::parseModule("---- MODULE Fuzz ----\nEXTENDS Integers, Sequences, FiniteSets\n{$definitions}\n====", '<fuzz>', true), null, [], null, true);
/** The truth of a closed formula, or null when it has none. */
$evaluate = static function (Model $model, string $source): ?bool {
    try {
        $value = $model->evaluate($source);
        return $value instanceof BoolValue ? $value === BoolValue::of(true) : null;
    } catch (TlaError) {
        return null;
    }
};
$wrong = 0;
$report = static function (string $kind, string $source, bool $isOpposite, string $where = '') use (&$wrong): void {
    $wrong++;
    echo "WRONG ({$kind}): proved ", $isOpposite ? '~' : '', $source, $where === '' ? '' : ", false for {$where}", "\n";
};
$generator = new FormulaGenerator();
$cases = new CaseGenerator();
foreach ($kinds as $kind) {
    $known = $proved = 0;
    $generator->definitions = [];
    $model = $makeModel($kind === 'temporal' ? "CONSTANT S\nVARIABLES x, y" : '');
    $elaborator = new Elaborator($model);
    for ($i = 0; $i < $options['count']; $i++) {
        if ($i % 200 === 0) {
            Term::reset();
            if ($kind === 'definitions') {
                // Each module has its own.
                $generator->definitions = [];
                $lines = [];
                foreach (TYPES as $type) {
                    $lines["D{$type}"] = "D{$type}(p) == " . $generator->make($type, 2, ['p' => 'int']);
                }
                $generator->definitions = array_combine(TYPES, array_keys($lines));
                $model = $makeModel(implode("\n", $lines));
            }
            $elaborator = new Elaborator($model);
        }
        try {
            switch ($kind) {
                case 'closed':
                case 'definitions':
                    $source = $generator->make('bool', mt_rand(1, 4), []);
                    $isTrue = $evaluate($model, $source);
                    if ($isTrue === null) {
                        continue 2;
                    }
                    $formula = $elaborator->formula(Parser::parseExpression($source), $model->root, []);
                    $visible = [];
                    foreach ($generator->definitions as $name) {
                        $entry = $model->root->entries[$name];
                        $visible[$elaborator->nameOf($name, $entry, $entry->scope)] = true;
                    }
                    $done = [];
                    $says = $ask($elaborator->unfold($formula, $visible, $done));
                    $known++;
                    if ($says[$isTrue ? 1 : 0]) {
                        $report($kind, $source, $isTrue);
                    }
                    if ($says[$isTrue ? 0 : 1]) {
                        $proved++;
                    } elseif ($options['show'] > 0) {
                        echo "unproved ({$kind}): ", $isTrue ? '' : '~', $source, "\n";
                    }
                    break;
                case 'cases':
                    [$source, $isPossible] = mt_rand(0, 1) === 0 ? $cases->make() : [$cases->makePossible(), true];
                    $names = [];
                    foreach (['a', 'b', 'c', 'd', 'e', 'S', 'T', ...array_map(static fn (int $i) => "c{$i}", range(0, 9)), 'S0', 'S1', 'S2', 'S3'] as $name) {
                        $names[$name] = Term::make('cst', [], $name);
                    }
                    $formula = $elaborator->formula(Parser::parseExpression($source), $model->root, $names);
                    $isRefuted = (new Search(new Simplifier()))->prove([], Term::not($formula), $options['timeout']) === true;
                    if ($isRefuted && $isPossible) {
                        $report($kind, $source, true);
                    }
                    if (!$isPossible) {
                        $known++;
                        $proved += (int) $isRefuted;
                    }
                    break;
                case 'open':
                case 'integers':
                    if ($kind === 'open') {
                        $types = ['i' => 'int', 'j' => 'int', 'A' => 'set', 'B' => 'set', 'f' => 'fun', 'g' => 'fun', 's' => 'seq', 'r' => 'rec', 'AA' => 'sets'];
                        $parts = array_map(static fn () => $generator->make('bool', mt_rand(1, 2), $types), range(1, mt_rand(2, 4)));
                        $assumed = implode(' /\ ', $parts);
                        $goal = $generator->make('bool', mt_rand(1, 2), $types);
                        $way = mt_rand(0, 5);
                        if ($way === 0) {
                            // Two functions or sets written out are the same, and so something else is.
                            [$one, $two] = [$generator->make('int', 1, $types + ['v' => 'int']), $generator->make('int', 1, $types + ['v' => 'int'])];
                            [$left, $right, $other] = array_map(static fn () => ['A', 'B', '{i, j}'][mt_rand(0, 2)], range(1, 3));
                            $same = mt_rand(0, 1) === 0 ? "([v \\in {$left} |-> {$one}] = [v \\in {$right} |-> {$two}])" : "({{$one} : v \\in {$left}} = {{$two} : v \\in {$right}})";
                            $says = "(\\A v \\in {$other} : {$one} = {$two})";
                            $source = mt_rand(0, 1) === 0 ? "({$same} => {$says})" : "({$says} => {$same})";
                        } else {
                            // One of the parts again makes something that is true.
                            $source = $way <= 2 ? "(({$assumed}) => ({$goal} \\/ {$parts[array_rand($parts)]}))" : "(({$assumed}) => {$goal})";
                        }
                        $guard = '';
                    } else {
                        $types = ['i' => 'int', 'j' => 'int', 'k' => 'int'];
                        $source = (new IntegerGenerator())->make();
                        $guard = "i \\in Int /\\ j \\in Int /\\ k \\in Int => ";
                    }
                    $names = [];
                    foreach ($types as $name => $_type) {
                        $names[$name] = Term::make('cst', [], $name);
                    }
                    $says = $ask($elaborator->formula(Parser::parseExpression("({$guard}{$source})"), $model->root, $names));
                    if ($guard !== '') {
                        // The opposite of what holds for all integers is that it fails for some: not of interest.
                        $says[1] = false;
                    }
                    $known++;
                    if (!$says[0] && !$says[1]) {
                        break;
                    }
                    $proved++;
                    // A model keeps what it has read, so this one is only for this formula.
                    $small = $makeModel();
                    for ($try = 0; $try < 40; $try++) {
                        $values = [];
                        foreach ($types as $name => $type) {
                            $values[] = "{$name} == " . ($type === 'int' ? mt_rand(-4, 4) : $generator->make($type, mt_rand(0, 1), []));
                        }
                        $where = implode(' ', $values);
                        $isTrue = $evaluate($small, "LET {$where} IN {$source}");
                        if ($isTrue !== null && $says[$isTrue ? 1 : 0]) {
                            $report($kind, $source, $isTrue, $where);
                            break;
                        }
                    }
                    break;
                case 'temporal':
                    $temporal = new TemporalGenerator();
                    [$source, $holds] = $temporal->make(mt_rand(2, 4));
                    if (mt_rand(0, 3) !== 0) {
                        [$other, $also] = $temporal->make(mt_rand(1, 3));
                        [$source, $holds] = ["({$source} => {$other})", static fn (array $b, int $i, int $n) => !$holds($b, $i, $n) || $also($b, $i, $n)];
                    }
                    $formula = $elaborator->formula(Parser::parseExpression("({$source})"), $model->root, []);
                    // The variables are 0 or 1, which the prover is told as a fact about every state.
                    $always = $elaborator->formula(Parser::parseExpression('[](x \in {0, 1} /\ y \in {0, 1})'), $model->root, []);
                    $says = [];
                    foreach ([$formula, Term::not($formula)] as $goal) {
                        $says[] = (new ProofChecker($options['timeout']))->check(new Obligation('', new Span('', 1, 1), [new Fact($always, true)], $goal, isTemporal: true)) === Verdict::Proved;
                    }
                    $values = [];
                    for ($try = 0; $try < 60; $try++) {
                        $behavior = TemporalGenerator::behavior();
                        $isTrue = $holds($behavior, 0, 0);
                        $values[(int) $isTrue] = true;
                        if ($says[$isTrue ? 1 : 0]) {
                            $report($kind, $source, $isTrue, json_encode($behavior, JSON_THROW_ON_ERROR));
                            break;
                        }
                    }
                    if (count($values) === 1) {
                        $known++;
                        $proved += $says[0] || $says[1] ? 1 : 0;
                        if (!$says[0] && !$says[1] && $options['show'] > 0) {
                            echo 'unproved (temporal): ', isset($values[1]) ? '' : '~', $source, "\n";
                        }
                    }
                    break;
            }
        } catch (TlaError) {
            continue;
        }
    }
    echo str_pad($kind, 12), match ($kind) {
        'open', 'integers' => "{$known} formulas, of which the prover proved {$proved}",
        'cases' => "{$known} contradictions among {$options['count']} lists, of which the prover found {$proved}",
        'temporal' => "{$known} formulas with the same value in 60 behaviors, of which the prover proved {$proved}",
        default => "{$known} formulas with a known value, of which the prover proved {$proved}",
    }, "\n";
}
echo $wrong, " false ones proved\n";
exit($wrong === 0 ? 0 : 1);
