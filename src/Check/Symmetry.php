<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Finds one text for all the states that the permutations of a symmetry set
 * map to each other: the smallest of the encodings of the permuted states.
 *
 * No permuted state is built. The encoding is that of Value::getKey, but with
 * the elements of sets and of domains ordered by their encodings, as their
 * order in TLC would need the values.
 */
final class Symmetry
{
    /** How many encodings to remember, of all the permutations. */
    private const int MAX_KEYS = 400000;

    /** @var list<array<string, string>> by permutation, the encoding of what each model value becomes */
    private array $images;
    /** @var list<array<string, string>> by permutation, the encodings of values inside states: messages, for example, stay in many states */
    private array $keys;
    private int $remembered = 0;

    /** @param list<array<string, ModelValue>> $group a group without its identity, as maps from the names of model values */
    public function __construct(array $group)
    {
        $this->images = [[]];
        foreach ($group as $map) {
            $this->images[] = array_map(static fn (ModelValue $image) => $image->getKey(), $map);
        }
        $this->keys = array_fill(0, count($this->images), []);
    }

    /** @param array<string, Value> $state */
    public function getKey(array $state): string
    {
        $key = '';
        $candidates = array_keys($this->images);
        // Variable by variable, going on with the permutations that gave the smallest so far.
        foreach ($state as $value) {
            $smallest = null;
            $next = [];
            foreach ($candidates as $permutation) {
                $permuted = $this->permute($value, $permutation, true);
                $order = $smallest === null ? -1 : strcmp($permuted, $smallest);
                if ($order < 0) {
                    $smallest = $permuted;
                    $next = [$permutation];
                } elseif ($order === 0) {
                    $next[] = $permutation;
                }
            }
            $candidates = $next;
            $key .= $smallest;
        }
        return $key;
    }

    private function permute(Value $value, int $permutation, bool $isWhole = false): string
    {
        if ($value instanceof ModelValue) {
            return $this->images[$permutation][$value->name] ?? $value->getKey();
        }
        if ($value instanceof IntValue || $value instanceof StringValue || $value instanceof BoolValue) {
            return $value->getKey();
        }
        $plain = $value->getKey();
        if (isset($this->keys[$permutation][$plain])) {
            return $this->keys[$permutation][$plain];
        }
        $key = $this->encode($value, $permutation);
        if (!$isWhole) {
            if (++$this->remembered > self::MAX_KEYS) {
                $this->keys = array_fill(0, count($this->images), []);
                $this->remembered = 1;
            }
            $this->keys[$permutation][$plain] = $key;
        }
        return $key;
    }

    private function encode(Value $value, int $permutation): string
    {
        $value = Values::canonical($value);
        if ($value instanceof TupleValue) {
            $key = '<';
            foreach ($value->elements as $element) {
                $key .= $this->permute($element, $permutation);
            }
            return $key . '>';
        }
        if ($value instanceof RecordValue) {
            $key = '[';
            foreach ($value->fields as $name => $field) {
                $key .= strlen((string) $name) . ':' . $name . $this->permute($field, $permutation);
            }
            return $key . ']';
        }
        $parts = [];
        if ($value instanceof FunctionLike) {
            [$domain, $values] = $value->getPairs();
            foreach ($domain as $index => $element) {
                $parts[] = $this->permute($element, $permutation) . $this->permute($values[$index], $permutation);
            }
            sort($parts, SORT_STRING);
            return '(' . implode('', $parts) . ')';
        }
        if ($value instanceof SetValue && $value->isFinite()) {
            foreach ($value->getElements() as $element) {
                $parts[] = $this->permute($element, $permutation);
            }
            sort($parts, SORT_STRING);
            return '{' . implode('', $parts) . '}';
        }
        return $value->getKey();
    }
}
