<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\Text;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Operators of the bundled modules written in PHP: those that TLA+ cannot
 * define (files, random choices), and those whose definition would enumerate
 * too much. The others are evaluated as their module defines them.
 */
final class BundledOverrides
{
    /** @var array<string, array<string, BuiltinOperator>> */
    private static array $cache = [];

    public static function get(string $module, string $name): ?BuiltinOperator
    {
        self::$cache[$module] ??= match ($module) {
            'Folds' => self::folds(),
            'FiniteSetsExt' => self::finiteSetsExt(),
            'Functions' => self::functions(),
            'SequencesExt' => self::sequencesExt(),
            'Bitwise' => self::bitwise(),
            'Combinatorics' => self::combinatorics(),
            'Graphs' => self::graphs(isDirected: true),
            'UndirectedGraphs' => self::graphs(isDirected: false),
            'Randomization' => self::randomization(),
            'Json' => self::json(),
            'CSV' => self::csv(),
            'IOUtils' => self::ioUtils(),
            'SVG' => self::svg(),
            'Statistics' => self::statistics(),
            'VectorClocks' => self::vectorClocks(),
            default => [],
        };
        return self::$cache[$module][$name] ?? null;
    }

    /** @param array<int, mixed> $args */
    private static function call(Evaluator $evaluator, mixed $operator, array $args): Value
    {
        return $operator->call($evaluator, $args, StandardModules::span());
    }

    /**
     * `op(x1, op(x2, ... base))`.
     *
     * @param list<Value> $elements
     */
    private static function foldRight(Evaluator $evaluator, mixed $operator, array $elements, Value $base): Value
    {
        for ($index = count($elements) - 1; $index >= 0; $index--) {
            $base = self::call($evaluator, $operator, [$elements[$index], $base]);
        }
        return $base;
    }

    /** @return list<Value> */
    private static function elements(Evaluator $evaluator, mixed $set): array
    {
        return $evaluator->toSet($set)->getElements();
    }

    /** @return list<Value> */
    private static function sequence(mixed $value, string $operator, string $position = 'first'): array
    {
        return StandardModules::toSeq($value, $position, $operator);
    }

    /** @return array<string, BuiltinOperator> */
    private static function folds(): array
    {
        return [
            'MapThenFoldSet' => StandardModules::op('MapThenFoldSet', 5, function (Evaluator $evaluator, array $args): Value {
                [$operator, $base, $map, $choose, $set] = $args;
                $left = [];
                foreach (self::elements($evaluator, $set) as $element) {
                    $left[$element->getKey()] = $element;
                }
                $chosen = [];
                while ($left !== []) {
                    $element = self::call($evaluator, $choose, [Values::makeSet(array_values($left))]);
                    if (!isset($left[$element->getKey()])) {
                        throw new TlaEvaluationError('The choose operator of MapThenFoldSet returned ' . Values::format($element) . ', which is not in the set.');
                    }
                    unset($left[$element->getKey()]);
                    $chosen[] = $element;
                }
                foreach (array_reverse($chosen) as $element) {
                    $base = self::call($evaluator, $operator, [self::call($evaluator, $map, [$element]), $base]);
                }
                return $base;
            }, operatorParams: [0, 2, 3]),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function finiteSetsExt(): array
    {
        $extreme = static fn (string $name, int $sign) => StandardModules::op($name, 1, function (Evaluator $evaluator, array $args) use ($name, $sign): Value {
            $best = null;
            foreach (self::elements($evaluator, $args[0]) as $element) {
                $value = StandardModules::toInt($element, 'first', $name === 'Max' ? '>=' : '<=');
                $best = $best === null ? $value : ($sign * $value > $sign * $best ? $value : $best);
            }
            if ($best === null) {
                throw new TlaEvaluationError("Attempted to compute the value of an expression of form\nCHOOSE x \\in S: P, but no element of S satisfied P.\n{$name} of the empty set");
            }
            return IntValue::of($best);
        });
        return [
            'FoldSet' => StandardModules::op('FoldSet', 3, fn (Evaluator $evaluator, array $args) => self::foldRight($evaluator, $args[0], self::elements($evaluator, $args[2]), $args[1]), operatorParams: [0]),
            'MapThenSumSet' => StandardModules::op('MapThenSumSet', 2, function (Evaluator $evaluator, array $args): Value {
                $sum = 0;
                foreach (self::elements($evaluator, $args[1]) as $element) {
                    $term = StandardModules::toInt(self::call($evaluator, $args[0], [$element]), 'first', '+');
                    $sum = IntValue::of($sum + $term, "{$sum}+{$term}")->value;
                }
                return IntValue::of($sum);
            }, operatorParams: [0]),
            'Max' => $extreme('Max', 1),
            'Min' => $extreme('Min', -1),
            'kSubset' => StandardModules::op('kSubset', 2, function (Evaluator $evaluator, array $args): Value {
                $size = StandardModules::toInt($args[0], 'first', 'kSubset');
                $elements = self::elements($evaluator, $args[1]);
                $subsets = [];
                foreach (self::combinations($elements, $size) as $subset) {
                    $subsets[] = Values::makeSet($subset);
                }
                return Values::makeSet($subsets);
            }),
        ];
    }

    /**
     * @param list<Value> $elements
     * @return \Generator<list<Value>>
     */
    private static function combinations(array $elements, int $size, int $from = 0): \Generator
    {
        if ($size === 0) {
            yield [];
            return;
        }
        for ($index = $from; $size > 0 && $index <= count($elements) - $size; $index++) {
            foreach (self::combinations($elements, $size - 1, $index + 1) as $rest) {
                yield [$elements[$index], ...$rest];
            }
        }
    }

    /** @return array<string, BuiltinOperator> */
    private static function functions(): array
    {
        $fold = static function (Evaluator $evaluator, mixed $operator, Value $base, mixed $function, array $indices): Value {
            $function = StandardModules::toFunction($function, 'third', 'FoldFunction');
            foreach (array_reverse($indices) as $index) {
                $image = $function->apply($index)
                    ?? throw new TlaEvaluationError('Attempted to apply function:' . "\n" . Values::format($function) . "\nto argument " . Values::format($index) . ', which is not in the domain of the function.');
                $base = self::call($evaluator, $operator, [$image, $base]);
            }
            return $base;
        };
        return [
            'FoldFunction' => StandardModules::op('FoldFunction', 3, fn (Evaluator $evaluator, array $args) => $fold(
                $evaluator,
                $args[0],
                $args[1],
                $args[2],
                StandardModules::toFunction($args[2], 'third', 'FoldFunction')->getDomain()->getElements(),
            ), operatorParams: [0]),
            'FoldFunctionOnSet' => StandardModules::op('FoldFunctionOnSet', 4, fn (Evaluator $evaluator, array $args) => $fold(
                $evaluator,
                $args[0],
                $args[1],
                $args[2],
                self::elements($evaluator, $args[3]),
            ), operatorParams: [0]),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function sequencesExt(): array
    {
        $permutations = static function (array $elements): array {
            $tuples = [];
            foreach (StandardModules::permute($elements) as $permutation) {
                $tuples[] = new TupleValue($permutation);
            }
            return $tuples;
        };
        $foldLeft = static function (Evaluator $evaluator, mixed $operator, Value $base, array $elements): Value {
            foreach ($elements as $element) {
                $base = self::call($evaluator, $operator, [$base, $element]);
            }
            return $base;
        };
        $indices = static fn (array $elements) => array_map(IntValue::of(...), $elements === [] ? [] : range(1, count($elements)));
        return [
            'SetToSeq' => StandardModules::op('SetToSeq', 1, fn (Evaluator $evaluator, array $args) => new TupleValue(self::elements($evaluator, $args[0]))),
            'SetToSeqs' => StandardModules::op('SetToSeqs', 1, fn (Evaluator $evaluator, array $args) => Values::makeSet($permutations(self::elements($evaluator, $args[0])))),
            'SetToAllKPermutations' => StandardModules::op('SetToAllKPermutations', 1, function (Evaluator $evaluator, array $args) use ($permutations): Value {
                $elements = self::elements($evaluator, $args[0]);
                $tuples = [];
                for ($size = 0; $size <= count($elements); $size++) {
                    foreach (self::combinations($elements, $size) as $subset) {
                        array_push($tuples, ...$permutations($subset));
                    }
                }
                return Values::makeSet($tuples);
            }),
            'FoldSeq' => StandardModules::op('FoldSeq', 3, fn (Evaluator $evaluator, array $args) => self::foldRight($evaluator, $args[0], self::sequence($args[2], 'FoldSeq', 'third'), $args[1]), operatorParams: [0]),
            'FoldLeft' => StandardModules::op('FoldLeft', 3, fn (Evaluator $evaluator, array $args) => $foldLeft($evaluator, $args[0], $args[1], self::sequence($args[2], 'FoldLeft', 'third')), operatorParams: [0]),
            'FoldRight' => StandardModules::op('FoldRight', 3, fn (Evaluator $evaluator, array $args) => self::foldRight($evaluator, $args[0], self::sequence($args[1], 'FoldRight', 'second'), $args[2]), operatorParams: [0]),
            'FoldLeftDomain' => StandardModules::op('FoldLeftDomain', 3, fn (Evaluator $evaluator, array $args) => $foldLeft($evaluator, $args[0], $args[1], $indices(self::sequence($args[2], 'FoldLeftDomain', 'third'))), operatorParams: [0]),
            'FoldRightDomain' => StandardModules::op('FoldRightDomain', 3, fn (Evaluator $evaluator, array $args) => self::foldRight($evaluator, $args[0], $indices(self::sequence($args[1], 'FoldRightDomain', 'second')), $args[2]), operatorParams: [0]),
            'ReplaceAllSubSeqs' => StandardModules::op('ReplaceAllSubSeqs', 3, function (Evaluator $_evaluator, array $args): Value {
                [$new, $old, $text] = $args;
                if ($text instanceof StringValue) {
                    [$new, $old] = [StandardModules::toString($new, 'first', 'ReplaceAllSubSeqs'), StandardModules::toString($old, 'second', 'ReplaceAllSubSeqs')];
                    return new StringValue($old !== ''
                        ? str_replace($old, $new, $text->value)
                        : ($text->value === '' ? $new : $new . implode($new, Text::getUnits($text->value))));
                }
                $new = self::sequence($new, 'ReplaceAllSubSeqs');
                $old = self::sequence($old, 'ReplaceAllSubSeqs', 'second');
                $text = self::sequence($text, 'ReplaceAllSubSeqs', 'third');
                if ($text === [] && $old === []) {
                    return new TupleValue($new);
                }
                $result = [];
                $keys = array_map(static fn (Value $value) => $value->getKey(), $text);
                $oldKeys = array_map(static fn (Value $value) => $value->getKey(), $old);
                for ($index = 0; $index < count($text);) {
                    if ($old === []) {
                        array_push($result, ...$new);
                    } elseif (array_slice($keys, $index, count($old)) === $oldKeys) {
                        array_push($result, ...$new);
                        $index += count($old);
                        continue;
                    }
                    $result[] = $text[$index++];
                }
                return new TupleValue($result);
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function bitwise(): array
    {
        $operator = static fn (string $name, \Closure $compute) => StandardModules::op($name, 2, fn (Evaluator $_evaluator, array $args) => IntValue::of(
            $compute(StandardModules::toInt($args[0], 'first', $name), StandardModules::toInt($args[1], 'second', $name)),
        ));
        return [
            '&' => $operator('&', static fn (int $left, int $right) => $left & $right),
            '|' => $operator('|', static fn (int $left, int $right) => $left | $right),
            '^^' => $operator('^^', static fn (int $left, int $right) => $left ^ $right),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function combinatorics(): array
    {
        return [
            'choose' => StandardModules::op('choose', 2, function (Evaluator $_evaluator, array $args): Value {
                $n = StandardModules::toInt($args[0], 'first', 'choose');
                $k = StandardModules::toInt($args[1], 'second', 'choose');
                if ($k < 0 || $n < $k) {
                    throw new TlaEvaluationError("choose({$n}, {$k}) is defined for 0 <= k <= n only.");
                }
                $result = 1;
                for ($index = 1; $index <= min($k, $n - $k); $index++) {
                    $result = IntValue::of(intdiv($result * ($n - $index + 1), $index), "choose({$n}, {$k})")->value;
                }
                return IntValue::of($result);
            }),
        ];
    }

    /**
     * Reachability without enumerating every path, of which a graph has
     * infinitely many.
     *
     * @return array<string, BuiltinOperator>
     */
    private static function graphs(bool $isDirected): array
    {
        /** @return array{array<string, Value>, array<string, array<string, true>>} nodes and successors, by key */
        $read = static function (Evaluator $evaluator, mixed $graph) use ($isDirected): array {
            $graph = StandardModules::toFunction($graph, 'first', 'a graph operator');
            $nodes = $next = [];
            foreach (self::elements($evaluator, self::field($graph, 'node')) as $node) {
                $nodes[$node->getKey()] = $node;
                $next[$node->getKey()] = [];
            }
            foreach (self::elements($evaluator, self::field($graph, 'edge')) as $edge) {
                $ends = $isDirected ? self::sequence($edge, 'an edge') : self::elements($evaluator, $edge);
                $from = $ends[0]->getKey();
                $to = ($ends[1] ?? $ends[0])->getKey();
                $next[$from][$to] = true;
                if (!$isDirected) {
                    $next[$to][$from] = true;
                }
            }
            return [$nodes, $next];
        };
        $reach = static function (string $from, array $next): array {
            $reached = [$from => true];
            $pending = [$from];
            while ($pending !== []) {
                foreach ($next[array_pop($pending)] ?? [] as $node => $_) {
                    if (!isset($reached[$node])) {
                        $reached[$node] = true;
                        $pending[] = (string) $node;
                    }
                }
            }
            return $reached;
        };
        $operators = [
            'AreConnectedIn' => StandardModules::op('AreConnectedIn', 3, function (Evaluator $evaluator, array $args) use ($read, $reach): Value {
                [$nodes, $next] = $read($evaluator, $args[2]);
                [$from, $to] = [$args[0]->getKey(), $args[1]->getKey()];
                return BoolValue::of(isset($nodes[$from], $nodes[$to]) && isset($reach($from, $next)[$to]));
            }),
            'SimplePath' => StandardModules::op('SimplePath', 1, function (Evaluator $evaluator, array $args) use ($read): Value {
                [$nodes, $next] = $read($evaluator, $args[0]);
                $paths = [];
                $extend = function (array $path) use (&$extend, &$paths, $nodes, $next): void {
                    $paths[] = new TupleValue(array_values(array_map(static fn (string $key) => $nodes[$key], $path)));
                    foreach ($next[end($path)] as $node => $_) {
                        if (!in_array((string) $node, $path, true)) {
                            $extend([...$path, (string) $node]);
                        }
                    }
                };
                foreach (array_keys($nodes) as $node) {
                    $extend([(string) $node]);
                }
                return Values::makeSet($paths);
            }),
            'IsStronglyConnected' => StandardModules::op('IsStronglyConnected', 1, function (Evaluator $evaluator, array $args) use ($read, $reach, $isDirected): Value {
                [$nodes, $next] = $read($evaluator, $args[0]);
                foreach (array_keys($nodes) as $node) {
                    if (count($reach((string) $node, $next)) < count($nodes)) {
                        return BoolValue::of(false);
                    }
                }
                // ConnectedComponents(G) = {G.node} is false when there is no node, as a component is not empty.
                return BoolValue::of($isDirected || $nodes !== []);
            }),
        ];
        if (!$isDirected) {
            $operators['ConnectedComponents'] = StandardModules::op('ConnectedComponents', 1, function (Evaluator $evaluator, array $args) use ($read, $reach): Value {
                [$nodes, $next] = $read($evaluator, $args[0]);
                $components = [];
                $left = $nodes;
                while ($left !== []) {
                    $component = $reach((string) array_key_first($left), $next);
                    $components[] = Values::makeSet(array_values(array_intersect_key($nodes, $component)));
                    $left = array_diff_key($left, $component);
                }
                return Values::makeSet($components);
            });
        }
        return $operators;
    }

    private static function field(FunctionLike $record, string $name): Value
    {
        return $record->apply(new StringValue($name))
            ?? throw new TlaEvaluationError("Attempted to select nonexistent field \"{$name}\" from the record\n" . Values::format($record));
    }

    /** @return array<string, BuiltinOperator> */
    private static function randomization(): array
    {
        // Each element is in a set with probability n / Cardinality(S).
        $subsets = static function (Evaluator $evaluator, array $args, string $name): Value {
            $count = StandardModules::toInt($args[0], 'first', $name);
            $average = StandardModules::toInt($args[1], 'second', $name);
            $elements = self::elements($evaluator, $args[2]);
            if ($count < 0) {
                throw StandardModules::argumentError('first', $name, 'nonnegative integer', $args[0]);
            }
            if ($average < 0 || $average > count($elements)) {
                throw StandardModules::argumentError('second', $name, 'nonnegative integer that is smaller than the subset\'s size', $args[1]);
            }
            $sets = [];
            for ($set = 0; $set < $count; $set++) {
                $sets[] = Values::makeSet(array_values(array_filter($elements, static fn () => $evaluator->randomness->pick(count($elements)) < $average)));
            }
            return Values::makeSet($sets);
        };
        return [
            'RandomSubset' => StandardModules::op('RandomSubset', 2, function (Evaluator $evaluator, array $args): Value {
                $size = StandardModules::toInt($args[0], 'first', 'RandomSubset');
                if ($size < 0) {
                    throw StandardModules::argumentError('first', 'RandomSubset', 'nonnegative integer', $args[0]);
                }
                $set = $evaluator->toSet($args[1]);
                $chosen = [];
                if (Randomness::estimateSize($set) >= 1000 + 2 * $size) {
                    while (count($chosen) < $size) {
                        $element = $evaluator->randomness->pickElement($set) ?? throw new \LogicException('A large set has elements');
                        $chosen[$element->getKey()] = $element;
                    }
                    return Values::makeSet(array_values($chosen));
                }
                $elements = $set->getElements();
                // A subset larger than the set is the set, as in TLC.
                $size = min($size, count($elements));
                for ($index = 0; $index < $size; $index++) {
                    $other = $index + $evaluator->randomness->pick(count($elements) - $index);
                    [$elements[$index], $elements[$other]] = [$elements[$other], $elements[$index]];
                }
                return Values::makeSet(array_slice($elements, 0, $size));
            }),
            'RandomSetOfSubsets' => StandardModules::op('RandomSetOfSubsets', 3, fn (Evaluator $evaluator, array $args) => $subsets($evaluator, $args, 'RandomSetOfSubsets')),
        ];
    }

    // Files and text

    /** @return array<string, BuiltinOperator> */
    private static function json(): array
    {
        $write = static function (Value $path, string $text): Value {
            self::writeFile($path, $text, 'JsonSerialize');
            return BoolValue::of(true);
        };
        return [
            'ToJson' => StandardModules::op('ToJson', 1, fn (Evaluator $_evaluator, array $args) => new StringValue(self::encode(self::toPlain($args[0])))),
            'ToJsonArray' => StandardModules::op('ToJsonArray', 1, function (Evaluator $evaluator, array $args): Value {
                $values = $args[0] instanceof SetValue ? $args[0]->getElements() : StandardModules::toFunction($args[0], 'first', 'ToJsonArray')->getPairs()[1];
                return new StringValue(self::encode(array_map(self::toPlain(...), $values)));
            }),
            'ToJsonObject' => StandardModules::op('ToJsonObject', 1, fn (Evaluator $_evaluator, array $args) => new StringValue(self::encode(self::toObject(StandardModules::toFunction($args[0], 'first', 'ToJsonObject'))))),
            'JsonSerialize' => StandardModules::op('JsonSerialize', 2, fn (Evaluator $_evaluator, array $args) => $write($args[0], self::encode(self::toPlain($args[1])))),
            'ndJsonSerialize' => StandardModules::op('ndJsonSerialize', 2, fn (Evaluator $_evaluator, array $args) => $write(
                $args[0],
                implode('', array_map(static fn (Value $value) => self::encode(self::toPlain($value)) . "\n", self::sequence($args[1], 'ndJsonSerialize', 'second'))),
            )),
            'JsonDeserialize' => StandardModules::op('JsonDeserialize', 1, fn (Evaluator $_evaluator, array $args) => self::fromJson(self::readFile($args[0], 'JsonDeserialize'))),
            'ndJsonDeserialize' => StandardModules::op('ndJsonDeserialize', 1, fn (Evaluator $_evaluator, array $args) => new TupleValue(array_map(
                self::fromJson(...),
                array_values(array_filter(explode("\n", self::readFile($args[0], 'ndJsonDeserialize')), static fn (string $line) => trim($line) !== '')),
            ))),
        ];
    }

    public static function toJson(Value $value): string
    {
        return self::encode(self::toPlain($value));
    }

    private static function encode(mixed $plain): string
    {
        return json_encode($plain, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function toPlain(Value $value): mixed
    {
        $value = Values::canonical($value);
        return match (true) {
            $value instanceof IntValue, $value instanceof BoolValue, $value instanceof StringValue => $value->value,
            $value instanceof TupleValue => array_map(self::toPlain(...), $value->elements),
            $value instanceof SetValue => array_map(self::toPlain(...), $value->getElements()),
            $value instanceof FunctionLike => self::toObject($value),
            default => Values::format($value),
        };
    }

    private static function toObject(FunctionLike $function): \stdClass
    {
        $object = new \stdClass();
        [$domain, $values] = $function->getPairs();
        foreach ($domain as $index => $key) {
            $object->{$key instanceof StringValue ? $key->value : Values::format($key)} = self::toPlain($values[$index]);
        }
        return $object;
    }

    private static function fromJson(string $text): Value
    {
        try {
            return self::fromPlain(json_decode($text, false, 512, JSON_THROW_ON_ERROR));
        } catch (\JsonException $error) {
            throw new TlaEvaluationError("Cannot read JSON: {$error->getMessage()}");
        }
    }

    private static function fromPlain(mixed $plain): Value
    {
        return match (true) {
            is_int($plain) => IntValue::of($plain),
            is_bool($plain) => BoolValue::of($plain),
            is_string($plain) => new StringValue($plain),
            is_array($plain) => new TupleValue(array_map(self::fromPlain(...), $plain)),
            $plain instanceof \stdClass => Values::makeFunction(
                array_map(static fn (int|string $key) => new StringValue((string) $key), array_keys(get_object_vars($plain))),
                array_map(self::fromPlain(...), array_values(get_object_vars($plain))),
            ),
            default => throw new TlaEvaluationError('TLA+ has no value for the JSON value ' . json_encode($plain)),
        };
    }

    private static function readFile(mixed $path, string $operator): string
    {
        $path = StandardModules::toString($path, 'first', $operator);
        $text = @file_get_contents($path);
        return $text !== false ? $text : throw new TlaEvaluationError("{$operator} cannot read the file {$path}");
    }

    private static function writeFile(mixed $path, string $text, string $operator, bool $append = false): void
    {
        $path = StandardModules::toString($path, 'first', $operator);
        if (@file_put_contents($path, $text, $append ? FILE_APPEND | LOCK_EX : 0) === false) {
            throw new TlaEvaluationError("{$operator} cannot write the file {$path}");
        }
    }

    /** @return array<string, BuiltinOperator> */
    private static function csv(): array
    {
        $append = static function (mixed $path, string $line): Value {
            self::writeFile($path, "{$line}\n", 'CSVWrite', append: true);
            return BoolValue::of(true);
        };
        $lines = static fn (string $text) => $text === '' ? [] : explode("\n", rtrim($text, "\n"));
        $toText = static fn (Value $value) => $value instanceof StringValue ? $value->value : Values::format($value);
        return [
            'CSVWrite' => StandardModules::op('CSVWrite', 3, function (Evaluator $_evaluator, array $args) use ($append): Value {
                $values = array_map(static fn (Value $value) => $value instanceof IntValue ? $value->value : Values::format($value), self::sequence($args[1], 'CSVWrite', 'second'));
                try {
                    return $append($args[2], vsprintf(StandardModules::toString($args[0], 'first', 'CSVWrite'), $values));
                } catch (\ValueError|\ArgumentCountError $error) {
                    throw new TlaEvaluationError("CSVWrite cannot format its values: {$error->getMessage()}");
                }
            }),
            'CSVWriteRecord' => StandardModules::op('CSVWriteRecord', 4, function (Evaluator $_evaluator, array $args) use ($append, $toText): Value {
                [$fields, $values] = StandardModules::toFunction($args[0], 'first', 'CSVWriteRecord')->getPairs();
                $delimiter = StandardModules::toString($args[1], 'second', 'CSVWriteRecord');
                $path = StandardModules::toString($args[3], 'fourth', 'CSVWriteRecord');
                $isNew = !is_file($path) || filesize($path) === 0;
                $header = $args[2] instanceof BoolValue && $args[2]->value && $isNew ? implode($delimiter, array_map($toText, $fields)) . "\n" : '';
                return $append($args[3], $header . implode($delimiter, array_map($toText, $values)));
            }),
            'CSVRead' => StandardModules::op('CSVRead', 3, function (Evaluator $_evaluator, array $args) use ($lines, $toText): Value {
                $columns = array_map($toText, self::sequence($args[0], 'CSVRead'));
                $delimiter = StandardModules::toString($args[1], 'second', 'CSVRead');
                $records = [];
                foreach ($lines(self::readFile($args[2], 'CSVRead')) as $line) {
                    $cells = $delimiter === '' ? [$line] : explode($delimiter, $line);
                    $record = [];
                    foreach ($columns as $index => $column) {
                        $record[$column] = new StringValue($cells[$index] ?? '');
                    }
                    $records[] = $record === [] ? new TupleValue([]) : new RecordValue($record);
                }
                return new TupleValue($records);
            }),
            'CSVRecords' => StandardModules::op('CSVRecords', 1, function (Evaluator $_evaluator, array $args) use ($lines): Value {
                $path = StandardModules::toString($args[0], 'first', 'CSVRecords');
                return IntValue::of(is_file($path) ? count($lines((string) file_get_contents($path))) : 0);
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function ioUtils(): array
    {
        $refuse = static fn (string $name, int $arity) => StandardModules::op($name, $arity, function () use ($name): never {
            throw new TlaUnsupportedError("{$name} runs a program, which TLA-PHP does not do on behalf of a specification", StandardModules::span());
        });
        $result = static fn () => new RecordValue(['exitValue' => IntValue::of(0), 'stdout' => new StringValue(''), 'stderr' => new StringValue('')]);
        $asText = static fn (Value $options) => $options instanceof FunctionLike && ($options->apply(new StringValue('format')) instanceof StringValue)
            && $options->apply(new StringValue('format'))->value === 'TXT';
        return [
            'IOExec' => $refuse('IOExec', 1),
            'IOEnvExec' => $refuse('IOEnvExec', 2),
            'IOExecTemplate' => $refuse('IOExecTemplate', 2),
            'IOEnvExecTemplate' => $refuse('IOEnvExecTemplate', 3),
            'IOSerialize' => StandardModules::op('IOSerialize', 3, function (): never {
                throw new TlaUnsupportedError('IOSerialize writes the binary format of TLC; use JsonSerialize', StandardModules::span());
            }),
            'IODeserialize' => StandardModules::op('IODeserialize', 2, function (): never {
                throw new TlaUnsupportedError('IODeserialize reads the binary format of TLC; use JsonDeserialize', StandardModules::span());
            }),
            'Serialize' => StandardModules::op('Serialize', 3, function (Evaluator $_evaluator, array $args) use ($result, $asText): Value {
                if (!$asText($args[2])) {
                    throw new TlaUnsupportedError('Serialize supports [format |-> "TXT"] only', StandardModules::span());
                }
                $open = self::field($args[2], 'openOptions');
                $append = $open instanceof TupleValue && array_filter($open->elements, static fn (Value $option) => $option instanceof StringValue && $option->value === 'APPEND') !== [];
                self::writeFile($args[1], StandardModules::toString($args[0], 'first', 'Serialize'), 'Serialize', $append);
                return $result();
            }),
            'Deserialize' => StandardModules::op('Deserialize', 2, function (Evaluator $_evaluator, array $args) use ($asText): Value {
                if (!$asText($args[1])) {
                    throw new TlaUnsupportedError('Deserialize supports [format |-> "TXT"] only', StandardModules::span());
                }
                return new RecordValue(['exitValue' => IntValue::of(0), 'stdout' => new StringValue(self::readFile($args[0], 'Deserialize')), 'stderr' => new StringValue('')]);
            }),
            'IOEnv' => StandardModules::op('IOEnv', 0, fn () => new RecordValue(array_map(static fn (string $value) => new StringValue($value), getenv()))),
            'atoi' => StandardModules::op('atoi', 1, function (Evaluator $_evaluator, array $args): Value {
                $text = StandardModules::toString($args[0], 'first', 'atoi');
                if (preg_match('/^[+-]?\d+$/', $text) !== 1) {
                    throw StandardModules::argumentError('first', 'atoi', 'string of digits', $args[0]);
                }
                return IntValue::of((int) $text);
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function svg(): array
    {
        $print = static function (Value $element) use (&$print): string {
            $element = StandardModules::toFunction($element, 'first', 'SVGElemToString');
            $escape = static fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_XML1);
            $name = StandardModules::toString(self::field($element, 'name'), 'first', 'SVGElemToString');
            $attributes = '';
            [$names, $values] = StandardModules::toFunction(self::field($element, 'attrs'), 'first', 'SVGElemToString')->getPairs();
            foreach ($names as $index => $attribute) {
                $value = $values[$index];
                $attributes .= ' ' . StandardModules::toString($attribute, 'first', 'SVGElemToString') . '="'
                    . $escape($value instanceof StringValue ? $value->value : Values::format($value)) . '"';
            }
            $children = implode('', array_map($print, StandardModules::toFunction(self::field($element, 'children'), 'first', 'SVGElemToString')->getPairs()[1]));
            $text = self::field($element, 'innerText');
            return "<{$name}{$attributes}>" . $children . ($text instanceof StringValue ? $escape($text->value) : Values::format($text)) . "</{$name}>";
        };
        return [
            'SVGElemToString' => StandardModules::op('SVGElemToString', 1, fn (Evaluator $_evaluator, array $args) => new StringValue($print($args[0]))),
            'NodeOfRingNetwork' => StandardModules::op('NodeOfRingNetwork', 5, function (Evaluator $_evaluator, array $args): Value {
                [$x, $y, $radius, $node, $count] = array_map(static fn (mixed $arg) => StandardModules::toInt($arg, 'first', 'NodeOfRingNetwork'), $args);
                $angle = 2 * M_PI / $count * $node;
                return new RecordValue(['x' => IntValue::of((int) ($x + $radius * cos($angle))), 'y' => IntValue::of((int) ($y + $radius * sin($angle)))]);
            }),
            // TLC lays the graph out in layers with a Java library; here its nodes are on an ellipse.
            'NodesOfDirectedMultiGraph' => StandardModules::op('NodesOfDirectedMultiGraph', 3, function (Evaluator $evaluator, array $args): Value {
                $nodes = self::elements($evaluator, $args[0]);
                $size = static function (string $name, int $default) use ($args): int {
                    $value = $args[2] instanceof FunctionLike ? $args[2]->apply(new StringValue($name)) : null;
                    return $value instanceof IntValue ? $value->value : $default;
                };
                [$width, $height] = [($size('view_width', 1000) - $size('node_width', 0)) / 2, ($size('view_height', 1000) - $size('node_height', 0)) / 2];
                $positions = [];
                foreach (array_keys($nodes) as $index) {
                    $angle = 2 * M_PI * $index / count($nodes) - M_PI / 2;
                    $positions[] = new RecordValue(['x' => IntValue::of((int) round($width * (1 + cos($angle)))), 'y' => IntValue::of((int) round($height * (1 + sin($angle))))]);
                }
                return Values::makeFunction($nodes, $positions);
            }),
        ];
    }

    /** @return array<string, BuiltinOperator> */
    private static function statistics(): array
    {
        return [
            'ChiSquare' => StandardModules::op('ChiSquare', 3, function (Evaluator $_evaluator, array $args): Value {
                // As in TLC, the values correspond by position: the domains may be 1..2 and {"a", "b"}.
                [, $expected] = StandardModules::toFunction($args[0], 'first', 'ChiSquare')->getPairs();
                [, $actual] = StandardModules::toFunction($args[1], 'second', 'ChiSquare')->getPairs();
                if (count($expected) !== count($actual)) {
                    throw new TlaEvaluationError('ChiSquare needs as many expected as actual values.');
                }
                $statistic = 0.0;
                $number = static fn (Value $value) => $value instanceof IntValue ? (float) $value->value : (float) StandardModules::toString($value, 'first', 'ChiSquare');
                foreach ($actual as $index => $observed) {
                    $statistic += ($number($observed) - $number($expected[$index])) ** 2 / $number($expected[$index]);
                }
                return BoolValue::of(self::chiSquareTail($statistic, count($actual) - 1) >= $number($args[2]));
            }),
        ];
    }

    /** The probability of a chi-square value at least this large: the regularized upper incomplete gamma function. */
    private static function chiSquareTail(float $statistic, int $freedom): float
    {
        [$a, $x] = [$freedom / 2, $statistic / 2];
        if ($x <= 0) {
            return 1.0;
        }
        // Gamma(a) for a multiple of 1/2, by recurrence from Gamma(1) or Gamma(1/2).
        $logGamma = $freedom % 2 === 0 ? 0.0 : log(M_PI) / 2;
        for ($step = $freedom % 2 === 0 ? 1.0 : 0.5; $step < $a; $step++) {
            $logGamma += log($step);
        }
        $term = $sum = 1 / $a;
        for ($n = 1; $n < 10000 && abs($term) > abs($sum) * 1e-15; $n++) {
            $sum += $term *= $x / ($a + $n);
        }
        return max(0.0, 1 - $sum * exp(-$x + $a * log($x) - $logGamma));
    }

    /** @return array<string, BuiltinOperator> */
    private static function vectorClocks(): array
    {
        return [
            'CausalOrder' => StandardModules::op('CausalOrder', 4, function (Evaluator $evaluator, array $args): Value {
                $entries = [];
                foreach (self::sequence($args[0], 'CausalOrder') as $index => $entry) {
                    [$domain, $counts] = StandardModules::toFunction(self::call($evaluator, $args[1], [$entry]), 'first', 'CausalOrder')->getPairs();
                    // A clock after another has a larger sum, so the sum orders the log causally.
                    $entries[] = [array_sum(array_map(static fn (Value $count) => StandardModules::toInt($count, 'first', 'CausalOrder'), $counts)), $index, $entry];
                }
                usort($entries, static fn (array $left, array $right) => [$left[0], $left[1]] <=> [$right[0], $right[1]]);
                return new TupleValue(array_column($entries, 2));
            }, operatorParams: [1, 2, 3]),
        ];
    }
}
