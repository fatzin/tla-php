<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

/**
 * A generalized Büchi automaton for a formula over states, built as in Gerth,
 * Peled, Vardi and Wolper, "Simple On-the-fly Automatic Verification of Linear
 * Temporal Logic". A behavior satisfies the formula when some run over it
 * visits, for each `<>F` in the formula, infinitely many nodes that do not
 * still owe F.
 */
final class Tableau
{
    /** @var list<array<int, bool>> the predicates each node fixes, and their values */
    public array $literals = [];
    /** @var list<list<int>> */
    public array $successors = [];
    /** @var list<int> */
    public array $initial;
    /** @var list<string> for each node, a byte per `<>F`: "\x01" when the node does not owe F */
    public array $accepts = [];

    /** @var list<bool> for each node, whether the formula holds whatever comes after it */
    public array $isSettled = [];

    /** @var array<string, Formula> each `<>F` of the formula, by key */
    private array $promises = [];
    /** @var array<string, int> nodes by what they hold now and next */
    private array $nodes = [];
    /** @var list<array<string, Formula>> what must hold from the next state, per node */
    private array $next = [];
    /** @var array<string, list<int>> nodes that satisfy a set of formulas */
    private array $covers = [];

    public function __construct(Formula $formula)
    {
        $this->collectPromises($formula);
        $this->initial = $this->cover([$formula->getKey() => $formula]);
        for ($node = 0; $node < count($this->next); $node++) {
            $this->successors[$node] = $this->cover($this->next[$node]);
        }
    }

    private function collectPromises(Formula $formula): void
    {
        if ($formula->kind === Formula::EVENTUALLY) {
            $this->promises[$formula->getKey()] = $formula;
        }
        foreach ($formula->parts as $part) {
            $this->collectPromises($part);
        }
    }

    /**
     * @param array<string, Formula> $formulas
     * @return list<int>
     */
    private function cover(array $formulas): array
    {
        ksort($formulas, SORT_STRING);
        $key = implode(';', array_keys($formulas));
        if (!isset($this->covers[$key])) {
            $found = [];
            $this->expand(array_values($formulas), [], [], [], $found);
            $this->covers[$key] = array_keys($found);
        }
        return $this->covers[$key];
    }

    /**
     * @param list<Formula> $new still to satisfy
     * @param array<string, Formula> $old satisfied now
     * @param array<int, bool> $literals
     * @param array<string, Formula> $next
     * @param array<int, true> $found receives the nodes
     */
    private function expand(array $new, array $old, array $literals, array $next, array &$found): void
    {
        while ($new !== []) {
            $formula = array_pop($new);
            $key = $formula->getKey();
            if (isset($old[$key])) {
                continue;
            }
            $old[$key] = $formula;
            switch ($formula->kind) {
                case Formula::FALSE:
                    return;
                case Formula::LITERAL:
                    if (($literals[$formula->predicate] ?? $formula->isPositive) !== $formula->isPositive) {
                        return;
                    }
                    $literals[$formula->predicate] = $formula->isPositive;
                    break;
                case Formula::AND:
                    array_push($new, ...$formula->parts);
                    break;
                case Formula::OR:
                    foreach ($formula->parts as $part) {
                        $this->expand([...$new, $part], $old, $literals, $next, $found);
                    }
                    return;
                case Formula::ALWAYS:
                    $new[] = $formula->parts[0];
                    $next[$key] = $formula;
                    break;
                case Formula::EVENTUALLY:
                    $this->expand([...$new, $formula->parts[0]], $old, $literals, $next, $found);
                    $next[$key] = $formula;
                    break;
            }
        }
        // A `<>F` in $old and not in $next was met by F now.
        $accepts = '';
        foreach (array_keys($this->promises) as $promise) {
            $accepts .= isset($next[$promise]) ? "\x00" : "\x01";
        }
        ksort($next, SORT_STRING);
        ksort($literals);
        $key = json_encode([$literals, array_keys($next)], JSON_THROW_ON_ERROR);
        if (!isset($this->nodes[$key])) {
            $this->nodes[$key] = count($this->next);
            $this->next[] = $next;
            $this->literals[] = $literals;
            $this->accepts[] = $accepts;
            $this->isSettled[] = $next === [];
        }
        $found[$this->nodes[$key]] = true;
    }
}
