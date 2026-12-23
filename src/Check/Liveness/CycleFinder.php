<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

/**
 * Looks for a behavior in a state graph that satisfies a Branch: a path from an
 * initial state to a cycle that meets every condition.
 */
final class CycleFinder
{
    /** @var array<string, string> conditions met by a step, by its kind; see Product::kindOf */
    private array $met = [];

    public function __construct(private readonly Product $product, private readonly Branch $branch)
    {
    }

    /**
     * The numbers of the states of a behavior: the path to the cycle, whose last
     * state starts the cycle, and the states after it, back to that one.
     *
     * @return array{list<int>, list<int>}|null
     */
    public function find(): ?array
    {
        $start = null;
        $cycle = [];
        $pending = [$this->product->getComponents()];
        while ($pending !== []) {
            foreach (array_pop($pending) as [$nodes, $kinds]) {
                $met = $this->none();
                foreach ($kinds as $kind) {
                    $met |= $this->meet($kind);
                }
                if (str_contains($this->required($met), "\x00")) {
                    continue;
                }
                $starved = $this->starved($met);
                if ($starved !== []) {
                    // A strongly fair action is enabled here and never taken: only cycles that avoid its enabled states count.
                    $pending[] = $this->product->split($this->without($nodes, $starved));
                    continue;
                }
                $first = $this->product->firstOf($nodes);
                if ($start === null || $this->product->isBefore($first, $start)) {
                    [$start, $cycle] = [$first, $nodes];
                }
            }
        }
        return $start === null ? null : [$this->product->pathTo($start), $this->cycle($start, array_fill_keys($cycle, true))];
    }

    // Conditions: one byte each. For each strong fairness, whether the action is
    // enabled and whether it is taken; then each []<>F; then the tableau's.

    private function none(): string
    {
        $count = 2 * count($this->branch->strong) + count($this->branch->infinitelyOften);
        return str_repeat("\x00", $count + strlen($this->product->tableau->accepts[0]));
    }

    /** @param array{int, int, int} $kind */
    private function meet(array $kind): string
    {
        [$values, $step, $q] = $kind;
        $key = "{$values} {$step}";
        if (!isset($this->met[$key])) {
            $holds = $this->product->reader($values, $step);
            $met = '';
            foreach ($this->branch->strong as $formula) {
                $met .= $formula->parts[0]->evaluate($holds) ? "\x01" : "\x00";
                $met .= $formula->parts[1]->evaluate($holds) ? "\x01" : "\x00";
            }
            foreach ($this->branch->infinitelyOften as $formula) {
                $met .= $formula->evaluate($holds) ? "\x01" : "\x00";
            }
            $this->met[$key] = $met;
        }
        return $this->met[$key] . $this->product->tableau->accepts[$q];
    }

    /** The conditions a cycle must meet whatever it does: all but strong fairness. */
    private function required(string $met): string
    {
        return substr($met, 2 * count($this->branch->strong));
    }

    /** @return list<int> the strong fairness conditions whose action is enabled and not taken */
    private function starved(string $met): array
    {
        $starved = [];
        foreach (array_keys($this->branch->strong) as $index) {
            if ($met[2 * $index] === "\x01" && $met[2 * $index + 1] === "\x00") {
                $starved[] = $index;
            }
        }
        return $starved;
    }

    /**
     * @param list<int> $nodes
     * @param list<int> $starved
     * @return list<int>
     */
    private function without(array $nodes, array $starved): array
    {
        $kept = [];
        foreach ($nodes as $node) {
            $values = $this->product->valuesOf($node);
            foreach ($starved as $index) {
                if ($values[$this->branch->strong[$index]->parts[0]->predicate] === "\x01") {
                    continue 2;
                }
            }
            $kept[] = $node;
        }
        return $kept;
    }

    /**
     * A cycle from a node of the component back to it that meets every
     * condition, going each time to the nearest step that meets a missing one.
     *
     * @param array<int, true> $component
     * @return list<int> the states after the first
     */
    private function cycle(int $start, array $component): array
    {
        $states = [];
        $met = $this->none();
        $offset = 2 * count($this->branch->strong);
        $node = $start;
        while (true) {
            $missing = [];
            for ($i = $offset; $i < strlen($met); $i++) {
                if ($met[$i] === "\x00") {
                    $missing[] = $i;
                }
            }
            foreach ($this->starved($met) as $index) {
                $missing[] = 2 * $index + 1;
            }
            if ($missing === [] && $node === $start && $states !== []) {
                return $states;
            }
            $path = $this->walk($node, $component, static function (int $next, string $step) use ($missing, $start): bool {
                foreach ($missing as $i) {
                    if ($step[$i] === "\x01") {
                        return true;
                    }
                }
                return $missing === [] && $next === $start;
            });
            foreach ($path as [$next, $step]) {
                $states[] = $this->product->stateOf($next);
                $met |= $step;
                $node = $next;
            }
        }
    }

    /**
     * The shortest path inside the component whose last step is a goal.
     *
     * @param array<int, true> $component
     * @param \Closure(int, string): bool $isGoal given the node reached and the conditions the step meets
     * @return list<array{int, string}> the nodes after the first, with the conditions each step meets
     */
    private function walk(int $from, array $component, \Closure $isGoal): array
    {
        $reached = [];
        $level = [$from];
        while ($level !== []) {
            $nextLevel = [];
            foreach ($level as $node) {
                foreach ($this->product->steps($node, $component) as $next => $step) {
                    $met = $this->meet($this->product->kindOf($node, $step));
                    if ($isGoal($next, $met)) {
                        $path = [[$next, $met]];
                        while ($node !== $from) {
                            [$previous, $step] = $reached[$node];
                            $path[] = [$node, $step];
                            $node = $previous;
                        }
                        return array_reverse($path);
                    }
                    if (!isset($reached[$next])) {
                        $reached[$next] = [$node, $met];
                        $nextLevel[] = $next;
                    }
                }
            }
            $level = $nextLevel;
        }
        throw new \LogicException('A strongly connected component must reach each of its steps');
    }
}
