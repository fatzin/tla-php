<?php

declare(strict_types=1);

namespace TlaPhp\Check\Liveness;

use TlaPhp\Error\TlaUnsupportedError;

/**
 * One disjunct of a formula in disjunctive normal form, split by how its parts
 * are checked: conditions on the steps of a cycle, and the rest, which goes to
 * a tableau. As in TLC, actions may appear only in `<>[]A` and `[]<>A`.
 */
final readonly class Branch
{
    /**
     * @param list<Formula> $infinitelyOften propositional F of each `[]<>F`
     * @param list<Formula> $almostAlways propositional F of each `<>[]F`
     * @param list<Formula> $strong
     */
    private function __construct(
        public array $infinitelyOften,
        public array $almostAlways,
        public array $strong,
        /** The conjunction of the other parts, over states only. */
        public Formula $rest,
    ) {
    }

    /** Whether it says nothing of what happens infinitely often, so that a finite prefix of a behavior may be enough to satisfy it. */
    public function isFinitary(): bool
    {
        return $this->infinitelyOften === [] && $this->almostAlways === [] && $this->strong === [];
    }

    /** @return list<self> */
    public static function of(Formula $formula): array
    {
        $branches = [];
        foreach (self::disjuncts($formula) as $parts) {
            $infinitelyOften = $almostAlways = $strong = $rest = [];
            foreach ($parts as $part) {
                $inner = $part->parts[0] ?? null;
                if ($part->kind === Formula::STRONG) {
                    $strong[] = $part;
                } elseif ($part->kind === Formula::ALWAYS && $inner->kind === Formula::EVENTUALLY && $inner->parts[0]->isPropositional()) {
                    $infinitelyOften[] = $inner->parts[0];
                } elseif ($part->kind === Formula::EVENTUALLY && $inner->kind === Formula::ALWAYS && $inner->parts[0]->isPropositional()) {
                    $almostAlways[] = $inner->parts[0];
                } elseif ($part->mentionsAction()) {
                    throw new TlaUnsupportedError('Temporal formulas containing actions must be of forms <>[]A or []<>A.');
                } else {
                    $rest[] = $part;
                }
            }
            $branches[] = new self($infinitelyOften, $almostAlways, $strong, Formula::all($rest));
        }
        return $branches;
    }

    /** @return list<array<string, Formula>> conjunctions, each part by its key */
    private static function disjuncts(Formula $formula): array
    {
        switch ($formula->kind) {
            case Formula::TRUE:
                return [[]];
            case Formula::FALSE:
                return [];
            case Formula::OR:
                return array_merge(...array_map(self::disjuncts(...), $formula->parts));
            case Formula::AND:
                $all = [[]];
                foreach ($formula->parts as $part) {
                    $longer = [];
                    foreach (self::disjuncts($part) as $right) {
                        foreach ($all as $left) {
                            $longer[] = $left + $right;
                        }
                    }
                    $all = $longer;
                }
                return $all;
        }
        return [[$formula->getKey() => $formula]];
    }
}
