<?php
namespace Scratch;

use Symfony\Component\Stopwatch\Stopwatch;
use TlaPhp\Php\Attribute\{Invariant, Values, Constraint};

/** The real Stopwatch (sections nest like a stack), driven by open/stop/start/stop calls that may throw LogicException. */
final class SectionsCheck
{
    private Stopwatch $sw;
    private int $depth = 0;
    private int $ops = 0;
    /** ids of sections that were stopped: they may be re-opened */
    private array $closed = [];
    private bool $stateBroken = false;

    public function __construct()
    {
        $this->sw = new Stopwatch();
    }

    public function open(): void
    {
        $this->ops++;
        $this->sw->openSection();
        $this->depth++;
    }

    public function reopen(#[Values('a', 'b')] string $id): void
    {
        $this->ops++;
        try {
            $this->sw->openSection($id);
        } catch (\LogicException) {
            return;                       // documented: "has been started at an other level"
        }
        $this->depth++;
    }

    public function stopSection(#[Values('a', 'b')] string $id): void
    {
        $this->ops++;
        $depth = $this->depth;
        try {
            $this->sw->stopSection($id);
        } catch (\LogicException) {
            // a refused call must leave the stopwatch as it was
            if ($this->sw->isStarted('__section__') !== ($depth > 0)) {
                $this->stateBroken = true;
            }
            return;
        }
        $this->depth--;
        $this->closed[$id] = true;
    }

    public function startEvent(#[Values('e')] string $name): void
    {
        $this->ops++;
        $this->sw->start($name);
    }

    public function stopEvent(#[Values('e')] string $name): void
    {
        $this->ops++;
        try {
            $this->sw->stop($name);
        } catch (\LogicException) {
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->ops <= 5;
    }

    #[Invariant]
    public function sectionEventRunsWhileASectionIsOpen(): bool
    {
        return $this->sw->isStarted('__section__') === ($this->depth > 0);
    }

    #[Invariant]
    public function innermostSectionHasNoOpenChild(): bool
    {
        return !$this->sw->isStarted('__section__.child');
    }

    #[Invariant]
    public function aRefusedStopChangesNothing(): bool
    {
        return !$this->stateBroken;
    }

    #[Invariant]
    public function stoppedSectionsAreListed(): bool
    {
        foreach ($this->closed as $id => $_) {
            if (!isset($this->sw->getSections()[$id])) {
                return false;
            }
        }
        return true;
    }
}
