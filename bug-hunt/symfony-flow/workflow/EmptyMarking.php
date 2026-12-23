<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;

/**
 * Reduction of Workflow::getMarking() (Workflow.php:117-138) + apply() for a definition with a transition that
 * produces no token ("finish": a -> nothing, allowed by Transition.php:176-177 for a Workflow; the bundle's
 * configuration requires a "to", WorkflowBundle.php:400, but the component API does not).
 * Marking = tokens in place a and b (Marking.php), initial place = a (Definition.php:228-230).
 */
final class EmptyMarking
{
    private int $a = 0;          // the subject's stored marking, set by the marking store (MethodMarkingStore.php:78-87)
    private int $b = 0;
    private bool $started = false;
    private bool $finished = false;   // history: "finish" was applied
    private int $enteredInitial = 0;  // how many times getMarking() put the subject on the initial place

    // Workflow::getMarking(), Workflow.php:117-138
    private function getMarking(): void
    {
        if ($this->a + $this->b === 0) {        // `if (!$marking->getPlaces())`  Workflow.php:122
            $this->a = 1;                        // `$marking->mark($place)` for each initial place :126-128, setMarking :131
            $this->started = true;
            $this->enteredInitial = $this->enteredInitial + 1;
        }
    }

    public function can(): bool                  // Workflow::can(), :156 calls getMarking() first
    {
        $this->getMarking();
        return $this->a >= 1;
    }

    public function go(): void                   // transition "go": a -> b
    {
        $this->getMarking();
        if ($this->a < 1) {
            throw new \DomainException('not enabled');
        }
        $this->a -= 1;
        $this->b += 1;
    }

    public function finish(): void               // transition "finish": b -> (no output)
    {
        $this->getMarking();
        if ($this->b < 1) {
            throw new \DomainException('not enabled');
        }
        $this->b -= 1;
        $this->finished = true;
    }

    #[Invariant]
    public function aFinishedSubjectStaysFinished(): bool
    {
        // contract of a workflow: after the last transition the subject does not start again
        return !($this->finished && $this->enteredInitial > 1);
    }
}
