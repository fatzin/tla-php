<?php

declare(strict_types=1);

/*
 * Evaluates random expressions with TLC and with `tla check`, and compares the values.
 *
 *   php scripts/compare-values-with-tlc.php path/to/tla2tools.jar [--count=400] [--wild=60] [--seed=1] [--jobs=4]
 *
 * --count is how many expressions that have a value go into each of the --jobs modules. --wild is how many get a module of
 * their own, because they mix kinds of values and often have none: there both must fail, or give the same value. The same seed
 * makes the same expressions.
 *
 * Exits with 1 when a value differs. It needs Java.
 */

use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\Values;

require dirname(__DIR__) . '/vendor/autoload.php';

final class Expressions
{
    /** @var list<string> names bound around the expression, by kind */
    private array $bound = ['int' => [], 'bool' => [], 'str' => []];
    private int $names = 0;

    public function __construct(private readonly \Random\Randomizer $random, private readonly bool $isWild)
    {
    }

    private function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    public function make(string $kind, int $depth): string
    {
        if ($this->isWild && $this->random->getInt(0, 11) === 0) {
            $kind = $this->pick(['int', 'bool', 'str', 'ints', 'strs', 'seq', 'text', 'fun', 'rec', 'sets']);
        }
        if ($depth <= 0) {
            return $this->makeSmall($kind);
        }
        $d = $depth - 1;
        $e = fn (string $of) => $this->make($of, $d);
        [$s, $t, $f, $x, $y] = ['s' . ++$this->names, 't' . $this->names, 'f' . $this->names, 'x' . $this->names, 'y' . $this->names];
        return match ($kind) {
            'int' => $this->pick([
                fn () => "({$e('int')} " . $this->pick(['+', '-', '*']) . " {$e('int')})",
                fn () => "({$e('int')} " . $this->pick(['%', '\\div']) . ' ' . $this->pick(['1', '2', '3', '7']) . ')',
                fn () => "({$e('int')} \\div (-3))",
                fn () => "(-{$e('int')})",
                fn () => "Cardinality({$e('ints')})",
                fn () => "Cardinality({$e('strs')})",
                fn () => "Cardinality({$e('sets')})",
                fn () => "Len({$e('seq')})",
                fn () => "Len({$e('text')})",
                fn () => "{$e('rec')}.a",
                fn () => "(IF {$e('bool')} THEN {$e('int')} ELSE {$e('int')})",
                fn () => $this->bind('int', 'ints', $d, fn (string $x, string $set, string $body) => "(LET {$s} == {$set} IN IF \\E {$x} \\in {$s} : {$body} THEN CHOOSE {$x} \\in {$s} : {$body} ELSE 0)"),
                fn () => "(LET {$s} == {$e('seq')} IN IF {$s} = <<>> THEN 7 ELSE Head({$s}))",
                fn () => "(CASE {$e('bool')} -> {$e('int')} [] OTHER -> {$e('int')})",
                fn () => "(2 ^ ({$e('int')} % 5))",
                fn () => "FoldSet(LAMBDA {$x}, {$y} : {$x} + {$y}, 0, {$e('ints')})",
            ])(),
            'bool' => $this->pick([
                fn () => "({$e('int')} " . $this->pick(['<', '>', '\\leq', '>=', '=', '#']) . " {$e('int')})",
                fn () => "({$e('bool')} " . $this->pick(['/\\', '\\/', '=>', '<=>', '\\equiv']) . " {$e('bool')})",
                fn () => "(~{$e('bool')})",
                fn () => "({$e('int')} " . $this->pick(['\\in', '\\notin']) . " {$e('ints')})",
                fn () => "({$e('text')} \\in {$e('strs')})",
                fn () => "({$e('ints')} " . $this->pick(['\\subseteq', '=', '#']) . " {$e('ints')})",
                fn () => "({$e('text')} = {$e('text')})",
                fn () => "({$e('seq')} = {$e('seq')})",
                fn () => "({$e('fun')} = {$e('fun')})",
                fn () => "({$e('ints')} \\in {$e('sets')})",
                fn () => "({$e('ints')} \\in SUBSET {$e('ints')})",
                fn () => "({$e('seq')} \\in Seq({$e('ints')}))",
                fn () => "({$e('fun')} \\in [{$e('ints')} -> {$e('ints')}])",
                fn () => "({$e('rec')} \\in [a : {$e('ints')}, b : {$e('strs')}])",
                fn () => "IsFiniteSet({$e('ints')})",
                fn () => $this->bind('int', 'ints', $d, fn (string $x, string $set, string $body) => '(' . $this->pick(['\\A', '\\E']) . " {$x} \\in {$set} : {$body})"),
            ])(),
            'text' => $this->pick([
                fn () => "({$e('text')} \\o {$e('text')})",
                fn () => "(LET {$t} == {$e('text')} IN SubSeq({$t}, 2, Len({$t}) - " . $this->pick(['0', '1']) . '))',
                fn () => "(LET {$t} == {$e('text')} IN IF Len({$t}) > 1 THEN SubSeq({$t}, 1, 2) ELSE {$t})",
                fn () => 'ToString(' . $e($this->pick(['int', 'bool', 'seq', 'text'])) . ')',
                fn () => "{$e('rec')}.b",
            ])(),
            'str' => $this->make('text', $depth),
            'ints' => $this->pick([
                fn () => "({$e('ints')} " . $this->pick(['\\cup', '\\cap', '\\']) . " {$e('ints')})",
                fn () => "({$this->makeSmall('int')}..{$this->makeSmall('int')})",
                fn () => "{{$e('int')}, {$e('int')}, {$e('int')}}",
                fn () => $this->bind('int', 'ints', $d, fn (string $x, string $set, string $body) => "{{$x} \\in {$set} : {$body}}"),
                fn () => $this->bind('int', 'ints', $d, fn (string $x, string $set, string $body) => "{{$body} : {$x} \\in {$set}}", 'int'),
                fn () => "(UNION {$e('sets')})",
                fn () => "(DOMAIN {$e('seq')})",
                fn () => "(DOMAIN {$e('fun')})",
                fn () => "{{$e('fun')}[{$x}] : {$x} \\in {}}",
                fn () => "Range({$e('fun')})",
            ])(),
            'strs' => $this->pick([
                fn () => "({$e('strs')} " . $this->pick(['\\cup', '\\cap', '\\']) . " {$e('strs')})",
                fn () => "{{$e('text')}, {$e('text')}}",
                fn () => "(DOMAIN {$e('rec')})",
            ])(),
            'sets' => $this->pick([
                fn () => "(SUBSET ({$e('ints')} \\cap (0..3)))",
                fn () => "{{$e('ints')}, {$e('ints')}}",
                fn () => "({$e('sets')} \\cup {$e('sets')})",
                fn () => "{{$x} \\in {$e('sets')} : Cardinality({$x}) < 3}",
            ])(),
            'seq' => $this->pick([
                fn () => "<<{$e('int')}, {$e('int')}>>",
                fn () => "({$e('seq')} \\o {$e('seq')})",
                fn () => "Append({$e('seq')}, {$e('int')})",
                fn () => "(LET {$s} == {$e('seq')} IN IF {$s} = <<>> THEN {$s} ELSE Tail({$s}))",
                fn () => "SubSeq({$e('seq')}, 1, 0)",
                fn () => "SelectSeq({$e('seq')}, LAMBDA {$x} : {$x} > {$e('int')})",
                fn () => "SortSeq({$e('seq')}, LAMBDA {$x}, {$y} : {$x} < {$y})",
                fn () => "[{$x} \\in 1..3 |-> {$x} * {$e('int')}]",
                fn () => "SetToSortSeq({$e('ints')}, LAMBDA {$x}, {$y} : {$x} > {$y})",
            ])(),
            'fun' => $this->pick([
                fn () => $this->bind('int', 'ints', $d, fn (string $x, string $set, string $body) => "[{$x} \\in {$set} |-> {$body}]", 'int'),
                fn () => "({$this->makeSmall('int')} :> {$e('int')})",
                fn () => "({$e('fun')} @@ {$e('fun')})",
                fn () => "[{$e('fun')} EXCEPT ![{$this->makeSmall('int')}] = {$e('int')}]",
                fn () => "[{$e('fun')} EXCEPT ![{$this->makeSmall('int')}] = @ + 1]",
                fn () => "(LET {$f} == {$e('fun')} IN [{$x} \\in DOMAIN {$f} |-> {$f}[{$x}] + 1])",
                fn () => $e('seq'),
            ])(),
            'rec' => $this->pick([
                fn () => "[a |-> {$e('int')}, b |-> {$e('text')}]",
                fn () => "[{$e('rec')} EXCEPT !.a = @ + {$e('int')}]",
                fn () => "[{$e('rec')} EXCEPT !.b = {$e('text')}]",
            ])(),
        };
    }

    /** @param \Closure(string, string, string): string $write */
    private function bind(string $of, string $set, int $depth, \Closure $write, string $body = 'bool'): string
    {
        $over = $this->make($set, $depth);
        $name = 'v' . ++$this->names;
        $this->bound[$of][] = $name;
        $inner = $this->make($body, $depth);
        array_pop($this->bound[$of]);
        return $write($name, $over, $inner);
    }

    private function makeSmall(string $kind): string
    {
        if (($this->bound[$kind] ?? []) !== [] && $this->random->getInt(0, 1) === 0) {
            return $this->pick($this->bound[$kind]);
        }
        return match ($kind) {
            'int' => $this->pick(['0', '1', '2', '3', '5', '(-1)', '(-4)', '12']),
            'bool' => $this->pick(['TRUE', 'FALSE']),
            'str', 'text' => $this->pick(['""', '"a"', '"ab"', '"b"', '"é"', '"日本"', '"x😀y"', '"｡"', '"😀"', '"q\\"\\\\"', '"\\t\\n"', '"A B"']),
            'ints' => $this->pick(['{}', '{1}', '{3, 1, 2}', '(0..2)', '((-1)..1)', '{5, 0}']),
            'strs' => $this->pick(['{}', '{"b", "a"}', '{"é", "z", "｡", "😀"}']),
            'sets' => $this->pick(['{}', '{{}}', '{{1, 2}, {0}}', '(SUBSET {1, 2})']),
            'seq' => $this->pick(['<<>>', '<<1>>', '<<3, 1, 2>>', '<<2, 2>>']),
            'fun' => $this->pick(['<<>>', '<<4, 5>>', '(0 :> 1)', '[j \\in {3, 5} |-> j]', '[j \\in 0..1 |-> j + 1]']),
            'rec' => $this->pick(['[a |-> 1, b |-> "é"]', '[b |-> "", a |-> 0]']),
        };
    }

    public function makeAny(): string
    {
        return $this->make($this->pick(['int', 'bool', 'text', 'ints', 'strs', 'sets', 'seq', 'fun', 'rec']), $this->random->getInt(1, 4));
    }
}

/** @return array<int, string> what each expression gives, by its number */
function readValues(string $output): array
{
    preg_match_all('/^<<\s*"@(\d+)",(.*?)>>$(?=\s*(?:<<\s*"@\d+"|[A-Z]|\z))/sm', $output, $match, PREG_SET_ORDER);
    return array_map(normalize(...), array_column($match, 2, 1));
}

/**
 * The same text for the same value. The order in which TLC writes a set of strings or a record depends on what it read before,
 * and it writes some sets of integers as `1..2` and others as `{1, 2}`.
 */
function normalize(string $value): string
{
    static $model = new Model(Parser::parseModule("---- MODULE Values ----\nEXTENDS Integers, Sequences, TLC\n====", '<values>'), null, [], static function (): void {
    });
    try {
        return $model->evaluate(trim($value))->getKey();
    } catch (TlaError) {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}

$options = ['count' => '400', 'wild' => '60', 'seed' => '1', 'jobs' => '4'];
$paths = [];
foreach (array_slice($argv, 1) as $argument) {
    preg_match('/^--(\w+)=(.*)$/', $argument, $match) === 1 && isset($options[$match[1]]) ? $options[$match[1]] = $match[2] : $paths[] = $argument;
}
if (count($paths) !== 1 || !is_file($paths[0])) {
    fwrite(STDERR, "php scripts/compare-values-with-tlc.php path/to/tla2tools.jar [--count=400] [--wild=60] [--seed=1] [--jobs=4]\n");
    exit(2);
}
$directory = sys_get_temp_dir() . '/tla-values-' . getmypid();
mkdir($directory);
$jobs = max(1, (int) $options['jobs']);
$folds = "FoldSet(op(_,_), base, set) ==\n  LET F[s \\in SUBSET set] == IF s = {} THEN base ELSE LET x == CHOOSE x \\in s : TRUE IN op(x, F[s \\ {x}]) IN F[set]\n"
    . "Range(f) == {f[x] : x \\in DOMAIN f}\nSetToSortSeq(set, op(_,_)) == SortSeq(LET G[s \\in SUBSET set] == IF s = {} THEN <<>> ELSE LET x == CHOOSE x \\in s : TRUE IN Append(G[s \\ {x}], x) IN G[set], op)\n";
$modules = [];
for ($part = 0; $part < $jobs + (int) $options['wild']; $part++) {
    $isWild = $part >= $jobs;
    $made = new Expressions(new \Random\Randomizer(new \Random\Engine\Mt19937((int) $options['seed'] * 100_003 + $part)), $isWild);
    for ($i = 0; $i < ($isWild ? 1 : (int) $options['count']); $i++) {
        $modules["Values{$part}"][$i] = $made->makeAny();
    }
}
[$same, $different, $failed, $refused] = [0, 0, 0, 0];
// Both stop at the first expression without a value, so what comes after it gets another module.
for ($round = 1; $modules !== [] && $round <= 40; $round++) {
    $commands = [];
    foreach ($modules as $name => $texts) {
        $assumes = implode('', array_map(static fn (string $text, int $i) => "ASSUME PrintT(<<\"@{$i}\", {$text}>>)\n", $texts, array_keys($texts)));
        file_put_contents("{$directory}/{$name}.tla", "---- MODULE {$name} ----\nEXTENDS Integers, Sequences, FiniteSets, TLC\n{$folds}{$assumes}====\n");
        file_put_contents("{$directory}/{$name}.cfg", '');
        $commands[] = [$name, 'tlc', ['java', '-Xmx600m', '-XX:+UseSerialGC', '-XX:TieredStopAtLevel=1', '-cp', realpath($paths[0]), 'tlc2.TLC', '-metadir', "{$directory}/{$name}.meta", '-config', "{$name}.cfg", "{$name}.tla"]];
        $commands[] = [$name, 'ours', [PHP_BINARY, dirname(__DIR__) . '/bin/tla', 'check', "{$name}.tla", '-config', "{$name}.cfg", '-metadir', "{$directory}/{$name}.meta"]];
    }
    $running = [];
    while ($commands !== [] || $running !== []) {
        while ($commands !== [] && count($running) < $jobs) {
            [$name, $who, $command] = array_shift($commands);
            $running[] = proc_open($command, [['file', '/dev/null', 'r'], ['file', "{$directory}/{$name}.{$who}", 'w'], ['file', "{$directory}/{$name}.{$who}", 'a']], $pipes, $directory);
        }
        usleep(5_000);
        $running = array_filter($running, static fn ($process) => proc_get_status($process)['running']);
    }
    foreach ($modules as $name => $texts) {
        $outputs = [(string) file_get_contents("{$directory}/{$name}.tlc"), (string) file_get_contents("{$directory}/{$name}.ours")];
        [$expected, $actual] = array_map(readValues(...), $outputs);
        $shown = static fn (?string $value, string $output): string => $value ?? trim(substr((string) preg_replace('/\s+/', ' ', strstr($output, 'Error:') ?: $output), 0, 300));
        unset($modules[$name]);
        if (preg_match('/Parsing or semantic analysis failed|Could not parse/', $outputs[0]) === 1) {
            echo "{$name}: TLC cannot read this module: {$directory}/{$name}.tla\n";
            $refused++;
            continue;
        }
        foreach ($texts as $i => $text) {
            unset($texts[$i]);
            if (isset($expected[$i], $actual[$i]) && $expected[$i] === $actual[$i]) {
                $same++;
                continue;
            }
            if (isset($expected[$i]) || isset($actual[$i])) {
                $different++;
                echo "{$name} {$i}: {$text}\n  TLC:  ", $shown($expected[$i] ?? null, $outputs[0]), "\n  here: ", $shown($actual[$i] ?? null, $outputs[1]), "\n";
            } else {
                $failed++;
            }
            if (!isset($expected[$i], $actual[$i])) {
                if ($texts !== []) {
                    $modules[$name] = $texts;
                }
                break;
            }
        }
    }
}
$left = array_sum(array_map(count(...), $modules));
echo "{$same} the same, {$different} different, {$failed} without a value in both", $left === 0 ? '' : ", {$left} not reached", ". The last modules are in {$directory}\n";
exit($different + $refused === 0 ? 0 : 1);
