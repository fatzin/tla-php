<?php
namespace Scratch;

use Symfony\Component\Workflow\{Arc, Definition, Transition, Workflow};
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\MarkingStore\MarkingStoreInterface;
use TlaPhp\Php\Attribute\{Invariant, Range, Constraint};

final class DocStore implements MarkingStoreInterface
{
    public function getMarking(object $subject): Marking
    {
        return new Marking($subject->marking);
    }

    public function setMarking(object $subject, Marking $marking, array $context = []): void
    {
        $subject->marking = $marking->getPlaces();
    }
}

final class Doc
{
    public array $marking = [];
}

/** A Petri net with a join, a fork and a weighted arc, driven through the real Workflow and MethodMarkingStore. */
final class WorkflowCheck
{
    private const NAMES = ['t1', 't2', 't3', 't4', 't5'];
    private Workflow $wf;
    private Doc $doc;
    private int $steps = 0;
    private bool $enabledMismatch = false;
    private bool $conserved = true;
    private bool $threw = false;

    public function __construct()
    {
        $def = new Definition(
            ['a', 'b', 'c'],
            [
                new Transition('t1', 'a', 'b'),
                new Transition('t2', 'b', 'c'),
                new Transition('t3', ['a', 'b'], 'c'),
                new Transition('t4', 'c', ['a', 'b']),
                new Transition('t5', [new Arc('a', 2)], 'b'),
            ],
            'a',
        );
        $this->wf = new Workflow($def, new DocStore());
        $this->doc = new Doc();
    }

    public function fire(#[Range(0, 4)] int $i): void
    {
        $name = self::NAMES[$i];
        $before = $this->wf->getMarking($this->doc)->getPlaces();
        if (!$this->wf->can($this->doc, $name)) {
            return;
        }
        $this->steps++;
        try {
            $after = $this->wf->apply($this->doc, $name)->getPlaces();
        } catch (\Throwable $e) {
            $this->threw = true;
            return;
        }
        $expected = $before;
        foreach ($this->wf->getDefinition()->getTransitions() as $t) {
            if ($t->getName() !== $name) {
                continue;
            }
            foreach ($t->getFroms(true) as $arc) {
                $expected[$arc->place] = ($expected[$arc->place] ?? 0) - $arc->weight;
                if ($expected[$arc->place] === 0) {
                    unset($expected[$arc->place]);
                }
            }
            foreach ($t->getTos(true) as $arc) {
                $expected[$arc->place] = ($expected[$arc->place] ?? 0) + $arc->weight;
            }
        }
        ksort($expected);
        ksort($after);
        if ($expected !== $after) {
            $this->conserved = false;
        }
    }

    public function inspect(): void
    {
        $enabled = array_map(fn ($t) => $t->getName(), $this->wf->getEnabledTransitions($this->doc));
        foreach (self::NAMES as $n) {
            if (in_array($n, $enabled, true) !== $this->wf->can($this->doc, $n)) {
                $this->enabledMismatch = true;
            }
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->steps <= 6 && array_sum($this->doc->marking) <= 3;
    }

    #[Invariant]
    public function applyDoesTheArcArithmetic(): bool
    {
        return $this->conserved;
    }

    #[Invariant]
    public function canMeansApplyWorks(): bool
    {
        return !$this->threw;
    }

    #[Invariant]
    public function enabledTransitionsAgreeWithCan(): bool
    {
        return !$this->enabledMismatch;
    }

    #[Invariant]
    public function storedMarkingIsValid(): bool
    {
        foreach ($this->doc->marking as $place => $n) {
            if (!in_array($place, ['a', 'b', 'c'], true) || $n < 1) {
                return false;
            }
        }
        return true;
    }
}
