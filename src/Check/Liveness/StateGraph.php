<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

use TlaPhp\Check\StateSet;

/**
 * The states found and the steps between them, with the values of the
 * predicates on each. States have the numbers they have in $states. The
 * values are strings of "\x00" and "\x01", one byte per predicate, kept once
 * per distinct string: a graph has few of them.
 */
final class StateGraph
{
    /** @var list<int> position in $stateValues of each state's */
    public array $values = [];
    /** @var list<string> for each state, pairs of 32-bit integers: the next state and the position in $stepValues */
    public array $steps = [];
    /** @var list<int> */
    public array $initial = [];
    /** @var list<string> */
    public array $stateValues = [];
    /** @var list<string> */
    public array $stepValues = [];
    /** @var array<string, int> */
    private array $stateValueIds = [];
    /** @var array<string, int> */
    private array $stepValueIds = [];

    public function __construct(public readonly StateSet $states)
    {
    }

    /** Tells the values of the state last added to $states. Every state added there must be told here. */
    public function addState(string $values, bool $isInitial = false): void
    {
        if (!isset($this->stateValueIds[$values])) {
            $this->stateValueIds[$values] = count($this->stateValues);
            $this->stateValues[] = $values;
        }
        $this->values[] = $this->stateValueIds[$values];
        $this->steps[] = '';
        if ($isInitial) {
            $this->initial[] = count($this->values) - 1;
        }
    }

    /** @return iterable<array<int|string, mixed>> the graph in parts, for restore */
    public function export(): iterable
    {
        yield ['initial' => $this->initial, 'stateValues' => $this->stateValues, 'stepValues' => $this->stepValues];
        for ($at = 0; $at < count($this->values); $at += 10000) {
            yield ['values' => pack('V*', ...array_slice($this->values, $at, 10000)), 'steps' => array_slice($this->steps, $at, 10000)];
        }
    }

    /** @param array<int|string, mixed> $part */
    public function restore(array $part): void
    {
        if (isset($part['initial'])) {
            [$this->initial, $this->stateValues, $this->stepValues] = [$part['initial'], $part['stateValues'], $part['stepValues']];
            $this->stateValueIds = array_flip($this->stateValues);
            $this->stepValueIds = array_flip($this->stepValues);
            return;
        }
        array_push($this->values, ...array_values(unpack('V*', $part['values'])));
        array_push($this->steps, ...$part['steps']);
    }

    /** @param list<array{string, string}> $steps fingerprint of each next state, and the values of the predicates on the step */
    public function setSteps(string $fingerprint, array $steps): void
    {
        $unique = [];
        foreach ($steps as [$next, $values]) {
            if (!isset($this->stepValueIds[$values])) {
                $this->stepValueIds[$values] = count($this->stepValues);
                $this->stepValues[] = $values;
            }
            $unique[pack('VV', $this->states->find($next), $this->stepValueIds[$values])] = true;
        }
        $this->steps[$this->states->find($fingerprint)] = implode('', array_keys($unique));
    }
}
