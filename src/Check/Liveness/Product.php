<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

/**
 * The product of a state graph with a tableau. Its node (s, q) is numbered
 * s * (tableau size) + q. Branches that differ only in what must happen
 * infinitely often have the same product and the same candidates for a cycle,
 * so they share one: a property such as `\A i \in 1..30 : <>[]P(i)` has 30.
 */
final class Product
{
    public readonly Tableau $tableau;
    private readonly int $width;
    /** @var array<int, int> each reachable node's predecessor on a shortest path, -1 for initial ones; in breadth-first order */
    private array $parents = [];
    /** @var array<int, int> position of each node in $parents */
    private array $order;
    /** @var list<array{list<int>, array<string, array{int, int, int}>}>|null see getComponents */
    private ?array $components = null;
    /** @var array<int, bool> whether a tableau node allows a state, by node and values */
    private array $allows = [];
    /** @var array<int, bool> whether a cycle may take a step, by the values of its predicates */
    private array $permits = [];

    /** @param list<Formula> $almostAlways propositional F of each `<>[]F`, which every step of a cycle must satisfy */
    public function __construct(
        private readonly StateGraph $graph,
        Formula $rest,
        private readonly array $almostAlways,
    ) {
        $this->tableau = new Tableau($rest);
        $this->width = count($this->tableau->literals);
        $this->explore();
        $this->order = array_flip(array_keys($this->parents));
    }

    public static function keyOf(Branch $branch): string
    {
        return $branch->rest->getKey() . '|' . implode('|', array_map(static fn (Formula $formula) => $formula->getKey(), $branch->almostAlways));
    }

    public function stateOf(int $node): int
    {
        return intdiv($node, $this->width);
    }

    /** @return string the values of the state predicates in a node's state */
    public function valuesOf(int $node): string
    {
        return $this->graph->stateValues[$this->graph->values[$this->stateOf($node)]];
    }

    /** @param non-empty-list<int> $nodes */
    public function firstOf(array $nodes): int
    {
        $first = $nodes[0];
        foreach ($nodes as $node) {
            if ($this->order[$node] < $this->order[$first]) {
                $first = $node;
            }
        }
        return $first;
    }

    public function isBefore(int $node, int $other): bool
    {
        return $this->order[$node] < $this->order[$other];
    }

    /**
     * The states of a shortest path after which the formula holds whatever
     * comes next, if there is one.
     *
     * @return list<int>|null
     */
    public function settledPath(): ?array
    {
        foreach ($this->parents as $node => $_parent) {
            if ($this->tableau->isSettled[$node % $this->width]) {
                return $this->pathTo($node);
            }
        }
        return null;
    }

    /** @return list<int> the states of a shortest path to a node, both ends included */
    public function pathTo(int $node): array
    {
        $path = [];
        for (; $node !== -1; $node = $this->parents[$node]) {
            $path[] = $this->stateOf($node);
        }
        return array_reverse($path);
    }

    private function explore(): void
    {
        $level = [];
        foreach ($this->graph->initial as $state) {
            foreach ($this->tableau->initial as $q) {
                if ($this->allows($q, $state)) {
                    $level[] = $node = $state * $this->width + $q;
                    $this->parents[$node] = -1;
                }
            }
        }
        while ($level !== []) {
            $next = [];
            foreach ($level as $node) {
                $q = $node % $this->width;
                $steps = unpack('V*', $this->graph->steps[$this->stateOf($node)]);
                for ($i = 1, $count = count($steps); $i < $count; $i += 2) {
                    foreach ($this->tableau->successors[$q] as $nextQ) {
                        $successor = $steps[$i] * $this->width + $nextQ;
                        if (!isset($this->parents[$successor]) && $this->allows($nextQ, $steps[$i])) {
                            $this->parents[$successor] = $node;
                            $next[] = $successor;
                        }
                    }
                }
            }
            $level = $next;
        }
    }

    private function allows(int $q, int $state): bool
    {
        $values = $this->graph->values[$state];
        $key = $values * $this->width + $q;
        if (!isset($this->allows[$key])) {
            $this->allows[$key] = true;
            foreach ($this->tableau->literals[$q] as $predicate => $value) {
                if (($this->graph->stateValues[$values][$predicate] === "\x01") !== $value) {
                    $this->allows[$key] = false;
                    break;
                }
            }
        }
        return $this->allows[$key];
    }

    /**
     * The steps from a node that a cycle may take and that stay inside a set of
     * nodes: the position in StateGraph::$stepValues of each, by next node.
     *
     * @param array<int, mixed> $inside
     * @return array<int, int>
     */
    public function steps(int $node, array $inside): array
    {
        $state = $this->stateOf($node);
        $values = $this->graph->values[$state];
        $successors = $this->tableau->successors[$node % $this->width];
        $steps = unpack('V*', $this->graph->steps[$state]);
        $found = [];
        for ($i = 1, $count = count($steps); $i < $count; $i += 2) {
            foreach ($successors as $next) {
                $successor = $steps[$i] * $this->width + $next;
                if (isset($inside[$successor])) {
                    $step = $steps[$i + 1];
                    if ($this->permits[$values << 31 | $step] ??= $this->permits($values, $step)) {
                        $found[$successor] = $step;
                    }
                }
            }
        }
        return $found;
    }

    private function permits(int $values, int $step): bool
    {
        $holds = $this->reader($values, $step);
        foreach ($this->almostAlways as $formula) {
            if (!$formula->evaluate($holds)) {
                return false;
            }
        }
        return true;
    }

    /**
     * What Formula::evaluate needs to read the predicates on a step.
     *
     * @return \Closure(int): bool
     */
    public function reader(int $values, int $step): \Closure
    {
        $state = $this->graph->stateValues[$values];
        $step = $this->graph->stepValues[$step];
        // Each predicate has a value in one of the two, by its kind; the other has a "\x02".
        return static fn (int $predicate) => ($state[$predicate] === "\x02" ? $step : $state)[$predicate] === "\x01";
    }

    /**
     * What tells a step's conditions apart: the positions of its values in the
     * graph, and the tableau node it leaves.
     *
     * @return array{int, int, int}
     */
    public function kindOf(int $node, int $step): array
    {
        return [$this->graph->values[$this->stateOf($node)], $step, $node % $this->width];
    }

    /**
     * The strongly connected components with some step inside, and the different
     * kinds of steps inside each.
     *
     * @return list<array{list<int>, array<string, array{int, int, int}>}>
     */
    public function getComponents(): array
    {
        return $this->components ??= $this->split(array_keys($this->parents));
    }

    /**
     * The components of the graph between some nodes only; see getComponents.
     *
     * Tarjan's algorithm, written with a stack of its own as paths may be long.
     *
     * @param list<int> $nodes
     * @return list<array{list<int>, array<string, array{int, int, int}>}>
     */
    public function split(array $nodes): array
    {
        $inside = array_fill_keys($nodes, true);
        $components = [];
        $index = [];
        $low = [];
        $onStack = [];
        $stack = [];
        foreach ($nodes as $root) {
            if (isset($index[$root])) {
                continue;
            }
            $index[$root] = $low[$root] = count($index);
            $stack[] = $root;
            $onStack[$root] = true;
            $path = [$root];
            $successors = [array_keys($this->steps($root, $inside))];
            $top = 0;
            while ($top >= 0) {
                $node = $path[$top];
                // From the last to the first; the order does not matter here.
                $next = array_pop($successors[$top]);
                if ($next !== null) {
                    if (!isset($index[$next])) {
                        $index[$next] = $low[$next] = count($index);
                        $stack[] = $next;
                        $onStack[$next] = true;
                        $path[++$top] = $next;
                        $successors[$top] = array_keys($this->steps($next, $inside));
                    } elseif (isset($onStack[$next]) && $index[$next] < $low[$node]) {
                        $low[$node] = $index[$next];
                    }
                    continue;
                }
                $top--;
                if ($top >= 0 && $low[$node] < $low[$path[$top]]) {
                    $low[$path[$top]] = $low[$node];
                }
                if ($low[$node] === $index[$node]) {
                    $members = [];
                    do {
                        $member = array_pop($stack);
                        unset($onStack[$member]);
                        $members[] = $member;
                    } while ($member !== $node);
                    $kinds = $this->kindsInside($members);
                    if ($kinds !== []) {
                        $components[] = [$members, $kinds];
                    }
                }
            }
        }
        return $components;
    }

    /**
     * @param list<int> $nodes
     * @return array<string, array{int, int, int}>
     */
    private function kindsInside(array $nodes): array
    {
        $inside = array_fill_keys($nodes, true);
        $kinds = [];
        foreach ($nodes as $node) {
            foreach ($this->steps($node, $inside) as $step) {
                $kind = $this->kindOf($node, $step);
                $kinds["{$kind[0]} {$kind[1]} {$kind[2]}"] ??= $kind;
            }
        }
        return $kinds;
    }
}
