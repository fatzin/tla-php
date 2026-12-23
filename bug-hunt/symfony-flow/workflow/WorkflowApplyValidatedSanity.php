<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\{Constraint, Invariant, Range};


enum Place: string
{
    case A = 'a';
    case B = 'b';
    case C = 'c';
}


/**
 * Reduction of Symfony\Component\Workflow\Workflow::apply() (Workflow.php:207-270) for two transitions
 * that have the SAME NAME ("go"), one arc in and one arc out each, with weights (Arc.php), over the real
 * Marking semantics (Marking.php:41-85).
 *
 * Changes from the original, each listed with the original line:
 *  - Marking::$places (array place => count, key removed at 0, Marking.php:24,70-72) -> three ints
 *    (has($p) is `count > 0`, equivalent because a key is unset when it reaches 0).
 *  - Transition objects -> constructor arguments (Transition.php:171, Arc.php:126).
 *  - $this->markingStore->setMarking() (Workflow.php:258) -> `$persisted` copy of the marking, so a
 *    partially applied apply() is visible.
 *  - events are not modelled (dispatcher null).
 *  - exceptions thrown by Marking::unmark() (Marking.php:61, 67) set $unmarkFailed first (the tool keeps
 *    the changes made before an exception, as PHP does) so that an invariant can say "never happens".
 */
final class WorkflowApplyValidatedSanity
{
    private int $a = 0;
    private int $b = 0;
    private int $c = 0;
    private int $pa = 0;   // marking as last stored by the marking store
    private int $pb = 0;
    private int $pc = 0;
    private bool $unmarkFailed = false;
    private bool $both = false;

    public function __construct(
        private readonly Place $from1,
        #[Range(1, 2)] private readonly int $w1,
        private readonly Place $to1,
        private readonly Place $from2,
        #[Range(1, 2)] private readonly int $w2,
        private readonly Place $to2,
    ) {
        // WorkflowValidator.php:32-40: "All transitions for a place must have an unique name"
        if ($from1 === $from2) {
            throw new \LogicException('InvalidDefinitionException');
        }
    }

    /** @param int<1, 2> $n  the subject's marking is changed from outside (e.g. getMarking() initial place, a loaded entity) */
    public function external(Place $place, int $n): void
    {
        $this->add($place, $n);
        $this->persist();
    }

    // Workflow::apply(), Workflow.php:207
    public function go(): void
    {
        // Workflow.php:215-241: collect every enabled transition of that name, against the marking BEFORE any is applied
        $first = $this->enabled($this->from1, $this->w1);
        $second = $this->enabled($this->from2, $this->w2);

        if (!$first && !$second) {
            throw new \DomainException('NotEnabledTransitionException'); // Workflow.php:248
        }

        $this->both = $first && $second;
        // Workflow.php:251-265
        if ($first) {
            $this->leave($this->from1, $this->w1);
            $this->add($this->to1, $this->w1 > 0 ? $this->w1 : 1);
            $this->persist();
        }
        if ($second) {
            $this->leave($this->from2, $this->w2);
            $this->add($this->to2, $this->w2 > 0 ? $this->w2 : 1);
            $this->persist();
        }
    }

    // Workflow::isMarkingEnablingTransition(), Workflow.php:358-367
    private function enabled(Place $from, int $weight): bool
    {
        return $this->count($from) >= $weight;
    }

    // Workflow::leave() -> Marking::unmark(), Workflow.php:399-401, Marking.php:54-75
    private function leave(Place $place, int $weight): void
    {
        if ($this->count($place) === 0) {
            $this->unmarkFailed = true;
            throw new \InvalidArgumentException('The place is not marked.'); // Marking.php:60-62
        }
        if ($this->count($place) - $weight < 0) {
            $this->unmarkFailed = true;
            throw new \InvalidArgumentException('negative token number'); // Marking.php:66-68
        }
        $this->add($place, -$weight);
    }

    private function count(Place $p): int
    {
        return match ($p) {
            Place::A => $this->a,
            Place::B => $this->b,
            Place::C => $this->c,
        };
    }

    private function add(Place $p, int $n): void
    {
        if ($p === Place::A) {
            $this->a += $n;
        } elseif ($p === Place::B) {
            $this->b += $n;
        } else {
            $this->c += $n;
        }
    }

    private function persist(): void
    {
        $this->pa = $this->a;
        $this->pb = $this->b;
        $this->pc = $this->c;
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->a <= 3 && $this->b <= 3 && $this->c <= 3;
    }

    // Marking::unmark() must never throw after isMarkingEnablingTransition() said yes (the contract of apply()).
    #[Invariant]
    public function applyNeverFailsInsideUnmark(): bool
    {
        return !$this->unmarkFailed;
    }

    // Marking.php:22 docblock: array<string, int<0,max>>
    // SANITY: this must be VIOLATED, otherwise the two-transitions branch is never exercised
    #[Invariant]
    public function sanityBothNeverApplied(): bool
    {
        return !$this->both;
    }

    #[Invariant]
    public function tokensAreNonNegative(): bool
    {
        return $this->a >= 0 && $this->b >= 0 && $this->c >= 0;
    }

    // apply() is all-or-nothing: the stored marking is the live one between calls
    #[Invariant]
    public function storedMarkingIsTheLiveOne(): bool
    {
        return $this->pa === $this->a && $this->pb === $this->b && $this->pc === $this->c;
    }
}
